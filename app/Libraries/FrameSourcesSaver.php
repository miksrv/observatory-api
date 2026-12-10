<?php

namespace App\Libraries;

use App\Models\FrameSourceModel;
use App\Models\SourceModel;
use App\Models\SourceObservationModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * The work behind POST /frames/{id}/sources (FramesController::saveSources(), whose docblock
 * describes the endpoint): resolve every submitted source to a `sources` row, save its
 * observation and link, then retract what the call no longer confirms.
 *
 * Set-wise, a chunk at a time. Doing it one source at a time took four or five statements per
 * source; a 5 000-source frame (about 20 000 statements) ran past the hosting's 30 s
 * max_execution_time, and every killed run left its committed chunks behind. Per chunk this does
 * a handful of statements whatever its size: the catalog identities in one lookup per catalog,
 * the uncatalogued positions in one bounding-box query, then multi-row inserts and upserts.
 *
 * The per-source rules are those of the one-at-a-time version and are decided in PHP, in request
 * order, before the chunk's writes:
 *
 *  - A source with a catalog identity matches only by that identity (never by position — an
 *    asteroid moves, and a first-seen identity near an unrelated star must not adopt the star's
 *    row; real incident 2026-08-06, asteroid 2014 RY1). An unknown identity gets its own row.
 *  - A source without one matches the source of the NEAREST observation within 2", on any frame
 *    — including the observations this same request has already saved, which this class keeps
 *    in memory (`$overlay`) since they are not in the database yet when the chunk is resolved.
 *  - If that nearest source was already confirmed earlier in this request, the source is a
 *    second, distinct detection the pipeline sent on purpose (a supernova candidate beside a
 *    faint star, a deblended pair) and gets its own row instead of overwriting the first one's
 *    photometry (API audit 2026-08-20, finding M1).
 *  - An existing source's observation_count/last_observed_at are bumped only the first time this
 *    frame observes it, so a re-run of the same frame counts nothing twice.
 */
final class FrameSourcesSaver
{
    /** Sources per transaction (one chunk). */
    public const SOURCES_PER_TRANSACTION = 500;

    /** Attempts per chunk when it loses a deadlock / lock wait timeout. */
    public const CHUNK_ATTEMPTS = 3;

    /** Position-matching radius for sources without a catalog identity. */
    public const MATCH_RADIUS_ARCSEC = 2.0;

    private SourceModel $sources;
    private SourceObservationModel $observations;
    private FrameSourceModel $links;

    // ---- State of this request, committed chunk by chunk ----

    /** @var list<string|null> Positionally parallel to the request's sources */
    private array $sourceIds = [];

    /** @var array<string, true> Every source_id this request confirmed so far */
    private array $confirmed = [];

    /**
     * This request's own observations (this frame): source_id => [ra, dec, bucket], plus the
     * bucket index over them (dec band => source_id => true). They supersede whatever the
     * database held for the same (frame, source) before this request.
     *
     * @var array<string, array{0: float, 1: float, 2: int}>
     */
    private array $overlay = [];

    /** @var array<int, array<string, true>> */
    private array $overlayBuckets = [];

    private int $newSources     = 0;
    private int $matchedSources = 0;
    private int $skipped        = 0;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly string $frameId,
        private readonly string $obsTime,
    ) {
        $this->sources      = new SourceModel();
        $this->observations = new SourceObservationModel();
        $this->links        = new FrameSourceModel();
    }

    /**
     * Save the request's sources and reconcile. Throws a DatabaseException if a chunk fails (a
     * chunk is one transaction: chunks before it stay saved, and a retry of the same call is
     * idempotent) — the reconciliation runs only after every chunk is saved.
     *
     * @param array<int, mixed> $sources The request's `sources`
     *
     * @return array{source_ids: list<string|null>, new_sources: int, matched_sources: int, skipped: int}
     */
    public function save(array $sources): array
    {
        $this->db->transException(true)->resetTransStatus();

        try {
            foreach (array_chunk($sources, self::SOURCES_PER_TRANSACTION) as $chunk) {
                $state = [$this->sourceIds, $this->confirmed, $this->overlay, $this->overlayBuckets, $this->newSources, $this->matchedSources, $this->skipped];

                DbRetry::onLockConflict(
                    function () use ($chunk): void {
                        // READ COMMITTED: every lookup sees what other calls have committed
                        // meanwhile, and MariaDB 11.6+ (innodb_snapshot_isolation) doesn't fail an
                        // upsert of a row committed after a REPEATABLE READ snapshot with "Record
                        // has changed since last read". Applies to the next transaction only.
                        $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                        $this->db->transStart();
                        $this->saveChunk($chunk);

                        if (! $this->db->transComplete()) {
                            throw new DatabaseException('transaction rolled back');
                        }
                    },
                    self::CHUNK_ATTEMPTS,
                    function (int $attempt, \Throwable $e) use ($state): void {
                        [$this->sourceIds, $this->confirmed, $this->overlay, $this->overlayBuckets, $this->newSources, $this->matchedSources, $this->skipped] = $state;
                        // The failed query rolled the chunk back but leaves the connection's
                        // transaction status failed (strict mode), which would roll back the retry too.
                        $this->db->resetTransStatus();
                        log_message('warning', sprintf(
                            'FramesController::saveSources — frame_id=%s: chunk attempt %d lost a lock conflict (%s); retrying',
                            $this->frameId, $attempt, $e->getMessage(),
                        ));
                    },
                );
            }
        } catch (\Throwable $e) {
            // A failed query has already rolled its chunk back; anything else thrown mid-chunk
            // has not.
            $this->rollBackOpenTransaction();

            throw $e;
        } finally {
            $this->db->transException(false);
        }

        return [
            'source_ids'      => $this->sourceIds,
            'new_sources'     => $this->newSources,
            'matched_sources' => $this->matchedSources,
            'skipped'         => $this->skipped,
        ];
    }

    /**
     * Retract every source linked to this frame before the request but not confirmed by it:
     * delete this frame's observation and link, and purge a source left with no observation
     * anywhere (SourceModel::purgeOrphaned()). `$previousSourceIds` is every source linked when
     * the request started — including what an earlier run killed half-way left behind, so a
     * completed run always leaves exactly what it confirmed.
     *
     * @param string[] $previousSourceIds
     *
     * @return array{retracted: int, purged: int}
     */
    public function reconcile(array $previousSourceIds): array
    {
        $vacated = [];
        foreach ($previousSourceIds as $sourceId) {
            if (! isset($this->confirmed[$sourceId])) {
                $vacated[] = $sourceId;
            }
        }

        if ($vacated === []) {
            return ['retracted' => 0, 'purged' => 0];
        }

        $this->db->transException(true)->resetTransStatus();

        try {
            $purged = DbRetry::onLockConflict(
                function () use ($vacated): int {
                    $this->db->transStart();
                    $this->observations->deleteForFrame($this->frameId, $vacated);
                    $this->links->unlinkSourcesFromFrame($this->frameId, $vacated);
                    $purged = count($this->sources->purgeOrphaned($vacated));

                    if (! $this->db->transComplete()) {
                        throw new DatabaseException('transaction rolled back');
                    }

                    return $purged;
                },
                self::CHUNK_ATTEMPTS,
                function (int $attempt, \Throwable $e): void {
                    $this->db->resetTransStatus();
                    log_message('warning', sprintf(
                        'FramesController::saveSources — frame_id=%s: reconciliation attempt %d lost a lock conflict (%s); retrying',
                        $this->frameId, $attempt, $e->getMessage(),
                    ));
                },
            );
        } catch (\Throwable $e) {
            $this->rollBackOpenTransaction();

            throw $e;
        } finally {
            $this->db->transException(false);
        }

        return ['retracted' => count($vacated), 'purged' => $purged];
    }

    private function rollBackOpenTransaction(): void
    {
        while ($this->db->transDepth > 0) {
            $depth = $this->db->transDepth;
            $this->db->transRollback();

            if ($this->db->transDepth === $depth) {
                break;
            }
        }
    }

    /**
     * Resolve one chunk in request order, then write it.
     *
     * @param array<int, mixed> $chunk
     */
    private function saveChunk(array $chunk): void
    {
        // ---- Validate, and gather what the lookups need ----
        $valid      = [];
        $identities = [];
        $positions  = [];

        foreach ($chunk as $i => $source) {
            if (
                ! is_array($source)
                || ! isset($source['ra'], $source['dec'])
                || ! is_numeric($source['ra'])
                || ! is_numeric($source['dec'])
            ) {
                continue;
            }

            $ra  = (float) $source['ra'];
            $dec = (float) $source['dec'];

            $catalogName = $source['catalog_name'] ?? null;
            $catalogId   = $source['catalog_id'] ?? null;
            $identity    = null;

            if ($catalogName !== null && $catalogName !== '' && $catalogId !== null && $catalogId !== '') {
                $identity              = (string) $catalogName . "\0" . (string) $catalogId;
                $identities[$identity] = [(string) $catalogName, (string) $catalogId];
            } else {
                $positions[] = [$ra, $dec];
            }

            $valid[$i] = [$source, $ra, $dec, $identity];
        }

        // ---- Catalog identities: existing rows, then the missing ones created ----
        $identityIds = $identities === [] ? [] : $this->sources->findIdsByCatalogIdentities($identities);
        $created     = $this->createMissingIdentities($identities, $identityIds, $valid);

        // ---- Observations near the uncatalogued positions (as of now, committed) ----
        $candidates = [];
        if ($positions !== []) {
            foreach ($this->observations->boxCandidatesNear($positions, self::MATCH_RADIUS_ARCSEC) as $row) {
                $candidates[self::bucket($row['dec'])][] = $row;
            }
        }

        // ---- Resolve each source, in request order ----
        $newRows      = [];
        $observations = [];
        $isExisting   = []; // parallel to $observations

        foreach ($chunk as $i => $_) {
            if (! isset($valid[$i])) {
                $this->sourceIds[] = null;
                $this->skipped++;

                continue;
            }

            [$source, $ra, $dec, $identity] = $valid[$i];

            if ($identity !== null) {
                $sourceId = $identityIds[$identity];
                $existing = ! isset($created[$sourceId]);
                // Only the first occurrence of a created identity is "new"; a repeat of it in the
                // same request found it, as findByCatalogIdentity() would have.
                unset($created[$sourceId]);
            } else {
                $sourceId = $this->nearestSourceId($ra, $dec, $candidates);

                if ($sourceId !== null && isset($this->confirmed[$sourceId])) {
                    log_message('info', sprintf(
                        'FramesController::saveSources — frame_id=%s: uncatalogued source at ra=%.5f dec=%.5f '
                        . 'lies within 2" of source_id=%s already confirmed earlier in this batch; '
                        . 'keeping it as a distinct source rather than merging',
                        $this->frameId, $ra, $dec, $sourceId,
                    ));
                    $sourceId = null;
                }

                $existing = $sourceId !== null;

                if ($sourceId === null) {
                    $sourceId  = uniqid('', true);
                    $newRows[] = $this->newSourceRow($sourceId, $source);
                }
            }

            if ($existing) {
                $this->matchedSources++;
            } else {
                $this->newSources++;
            }

            $this->sourceIds[]          = $sourceId;
            $this->confirmed[$sourceId] = true;
            $this->remember($sourceId, $ra, $dec);
            $observations[] = $this->observationRow($sourceId, $source, $ra, $dec);
            $isExisting[]   = $existing;
        }

        if ($observations === []) {
            return;
        }

        // ---- Write ----
        $this->sources->insertRows($newRows);

        $chunkSourceIds = array_column($observations, 'source_id');
        $alreadyHere    = $this->observations->existingSourceIdsForFrame($this->frameId, $chunkSourceIds);

        // First appearance of an existing source on this frame — the only time it is counted.
        // Decided per occurrence: a repeat later in the request is never a first appearance.
        $bump = [];
        foreach ($chunkSourceIds as $k => $sourceId) {
            if ($isExisting[$k] && ! isset($alreadyHere[$sourceId])) {
                $bump[] = $sourceId;
            }
            $alreadyHere[$sourceId] = true;
        }

        // Written in source_id order, so concurrent calls take their row locks in the same order
        // (fewer deadlocks). The sort is stable: repeats of one source keep their request order,
        // so the last one's photometry still wins. source_ids in the response are not affected.
        $byId = $observations;
        usort($byId, static fn (array $a, array $b): int => strcmp($a['source_id'], $b['source_id']));
        sort($bump, SORT_STRING);
        $linkIds = array_values(array_unique($chunkSourceIds));
        sort($linkIds, SORT_STRING);

        $this->observations->upsertManyForFrameSource($byId);
        $this->sources->bumpObservationCount($bump, $this->obsTime);
        $this->links->linkSourcesToFrame($this->frameId, $linkIds);
    }

    /**
     * Create the catalogued sources whose identity has no row yet, or find the row another call
     * created meanwhile — createOrFindByCatalogIdentity() for many: one multi-row
     * `INSERT ... ON DUPLICATE KEY UPDATE id = id`, then a locking read of the ids back (a row
     * whose id is not the one this call generated was created by someone else). An identity the
     * exact-string read can't see (equal to an existing one only under the column's collation)
     * is read back by itself, as findByCatalogIdentity() would match it.
     *
     * Fills `$identityIds` in place.
     *
     * @param array<string, array{0: string, 1: string}> $identities
     * @param array<string, string>                      $identityIds
     * @param array<int, array{0: array<string, mixed>, 1: float, 2: float, 3: string|null}> $valid
     *
     * @return array<string, true> The source ids this call created
     */
    private function createMissingIdentities(array $identities, array &$identityIds, array $valid): array
    {
        $missing = array_diff_key($identities, $identityIds);

        if ($missing === []) {
            return [];
        }

        // The row is created from the identity's first occurrence in the chunk.
        $generated = [];
        $rows      = [];
        foreach ($valid as [$source, , , $identity]) {
            if ($identity === null || ! isset($missing[$identity]) || isset($generated[$identity])) {
                continue;
            }

            $generated[$identity] = uniqid('', true);
            $rows[$identity]      = $this->newSourceRow($generated[$identity], $source);
        }

        // In identity order, not request order: two pipelines inserting overlapping identities
        // then take the unique-key locks in the same order instead of deadlocking.
        ksort($rows, SORT_STRING);
        $this->sources->insertRows(array_values($rows), true);

        $created = [];
        foreach ($this->sources->findIdsByCatalogIdentities($missing, true) as $identity => $sourceId) {
            $identityIds[$identity] = $sourceId;

            if ($sourceId === $generated[$identity]) {
                $created[$sourceId] = true;
            }
        }

        foreach (array_keys(array_diff_key($missing, $identityIds)) as $identity) {
            $data = $rows[$identity];
            unset($data['id']);
            [$row, $wasCreated] = $this->sources->createOrFindByCatalogIdentity($data);

            if ($row === null) {
                throw new DatabaseException('Could not create or find the source ' . strtr($identity, "\0", ' '));
            }

            $identityIds[$identity] = $row['id'];

            if ($wasCreated) {
                $created[$row['id']] = true;
            }
        }

        return $created;
    }

    /**
     * The source of the nearest observation within MATCH_RADIUS_ARCSEC: among the database's
     * (`$candidates`, minus this frame's rows this request has since rewritten) and this
     * request's own (`$overlay`).
     *
     * @param array<int, list<array{frame_id: string, source_id: string, ra: float, dec: float}>> $candidates
     */
    private function nearestSourceId(float $ra, float $dec, array $candidates): ?string
    {
        $best     = null;
        $bestDist = INF;
        $bucket   = self::bucket($dec);

        for ($b = $bucket - 1; $b <= $bucket + 1; $b++) {
            foreach ($candidates[$b] ?? [] as $row) {
                if ($row['frame_id'] === $this->frameId && isset($this->overlay[$row['source_id']])) {
                    continue;
                }

                $dist = SkyMath::haversineArcsec($ra, $dec, $row['ra'], $row['dec']);
                if ($dist <= self::MATCH_RADIUS_ARCSEC && $dist < $bestDist) {
                    $best     = $row['source_id'];
                    $bestDist = $dist;
                }
            }

            foreach ($this->overlayBuckets[$b] ?? [] as $sourceId => $_) {
                [$oRa, $oDec] = $this->overlay[$sourceId];

                $dist = SkyMath::haversineArcsec($ra, $dec, $oRa, $oDec);
                if ($dist <= self::MATCH_RADIUS_ARCSEC && $dist < $bestDist) {
                    $best     = $sourceId;
                    $bestDist = $dist;
                }
            }
        }

        return $best;
    }

    /** Record this request's observation of a source (its latest position wins). */
    private function remember(string $sourceId, float $ra, float $dec): void
    {
        // As stored: the value goes through the same float-to-SQL conversion as the upsert's.
        $ra  = (float) (string) $ra;
        $dec = (float) (string) $dec;

        if (isset($this->overlay[$sourceId])) {
            unset($this->overlayBuckets[$this->overlay[$sourceId][2]][$sourceId]);
        }

        $bucket                                    = self::bucket($dec);
        $this->overlay[$sourceId]                  = [$ra, $dec, $bucket];
        $this->overlayBuckets[$bucket][$sourceId] = true;
    }

    /**
     * Declination band of MATCH_RADIUS_ARCSEC: everything within the radius of a position lies
     * in its own band or a neighbouring one, whatever the RA (the exact distance decides).
     */
    private static function bucket(float $dec): int
    {
        return (int) floor($dec * 3600.0 / self::MATCH_RADIUS_ARCSEC);
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private function newSourceRow(string $sourceId, array $source): array
    {
        return [
            'id'                => $sourceId,
            'catalog_name'      => $source['catalog_name'] ?? null,
            'catalog_id'        => $source['catalog_id'] ?? null,
            'catalog_mag'       => isset($source['catalog_mag']) ? (float) $source['catalog_mag'] : null,
            'object_type'       => $source['object_type'] ?? null,
            'first_observed_at' => $this->obsTime,
            'last_observed_at'  => $this->obsTime,
            'observation_count' => 1,
        ];
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private function observationRow(string $sourceId, array $source, float $ra, float $dec): array
    {
        $mag = $source['mag'] ?? $source['mag_calibrated'] ?? null;

        return [
            'source_id'  => $sourceId,
            'frame_id'   => $this->frameId,
            'ra'         => $ra,
            'dec'        => $dec,
            'mag'        => $mag !== null ? (float) $mag : null,
            'mag_err'    => isset($source['mag_err']) ? (float) $source['mag_err'] : null,
            'flux'       => isset($source['flux']) ? (float) $source['flux'] : null,
            'flux_err'   => isset($source['flux_err']) ? (float) $source['flux_err'] : null,
            'fwhm'       => isset($source['fwhm']) ? (float) $source['fwhm'] : null,
            'snr'        => isset($source['snr']) ? (float) $source['snr'] : null,
            'elongation' => isset($source['elongation']) ? (float) $source['elongation'] : null,
            // Persisted so a later, decoupled DETECT_ANOMALIES task can reconstruct
            // anomaly_detector.py's saturated-suppression and subtraction-coverage-bypass rules
            // purely from stored data. Both default to false when the pipeline omits them.
            'saturated'        => ! empty($source['saturated']) ? 1 : 0,
            'near_edge'        => ! empty($source['near_edge']) ? 1 : 0,
            'from_subtraction' => ! empty($source['from_subtraction']) ? 1 : 0,
            'obs_time'         => $this->obsTime,
        ];
    }
}
