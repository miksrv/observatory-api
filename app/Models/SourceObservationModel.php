<?php

namespace App\Models;

use App\Libraries\SkyMath;

/**
 * Model for the `source_observations` table (Photometry History).
 *
 * Stores time-varying measurements of each source from individual frames.
 * This is the key table for analyzing variability, light curves, etc.
 *
 * Also the only table carrying per-epoch (ra, dec) for a source now that
 * `sources` no longer has its own ra/dec columns (see SourceModel docblock)
 * — so the positional-search methods below (used for dedup fallback and
 * the /sources/near endpoints) query this table directly.
 */
class SourceObservationModel extends BaseModel
{
    protected $table      = 'source_observations';
    protected $primaryKey = 'id';

    // created_at is handled by the DB DEFAULT — no CI timestamp management needed.
    protected $useTimestamps = false;

    /** Positions per statement in boxCandidatesNear() — one bounding-box SELECT each. */
    private const BOXES_PER_QUERY = 250;

    protected $allowedFields = [
        'id',
        'source_id',
        'frame_id',
        'ra',
        'dec',
        'mag',
        'mag_err',
        'flux',
        'flux_err',
        'fwhm',
        'snr',
        'elongation',
        'saturated',
        'near_edge',
        'from_subtraction',
        'forced',
        'obs_time',
    ];

    /**
     * Get all observations for a source, ordered by observation time.
     *
     * @param string      $sourceId  Source ID
     * @param string|null $fromTime  Optional: only observations after this time (MySQL datetime)
     * @param string|null $toTime    Optional: only observations before this time (MySQL datetime)
     * @param int         $limit     Max observations to return (default 1000)
     *
     * @return array Array of observation records
     */
    public function getObservationsForSource(
        string $sourceId,
        ?string $fromTime = null,
        ?string $toTime = null,
        int $limit = 1000
    ): array {
        $builder = $this->where('source_id', $sourceId);

        if ($fromTime !== null) {
            $builder->where('obs_time >=', $fromTime);
        }

        if ($toTime !== null) {
            $builder->where('obs_time <', $toTime);
        }

        return $builder->orderBy('obs_time', 'ASC')
            ->limit($limit)
            ->findAll();
    }

    /**
     * Insert or update the observation of one source on one frame, keyed by
     * uk_srcobs_frame_source (frame_id, source_id), in one atomic statement.
     *
     * POST /frames/{id}/sources used to look the row up and then insert it;
     * a second call for the same frame running at the same time (the
     * pipeline retrying a request that timed out client-side while the first
     * was still running) inserted the same pairing in between and the insert
     * failed on the unique key with a 500. Here the last writer's photometry
     * wins and the row keeps its original id.
     *
     * @param array<string, mixed> $data Every column but `id` (source_id and frame_id included)
     *
     * @return bool True if the row was inserted — this pairing's first
     *              appearance — false if an existing row was updated.
     */
    public function upsertForFrameSource(array $data): bool
    {
        unset($data['id']);
        $columns = array_keys($data);
        $escaped = array_map(fn (string $c): string => $this->db->escapeIdentifiers($c), $columns);
        $updates = [];

        foreach ($escaped as $i => $column) {
            if (! in_array($columns[$i], ['frame_id', 'source_id'], true)) {
                $updates[] = "{$column} = VALUES({$column})";
            }
        }

        $this->db->query(
            'INSERT INTO ' . $this->db->protectIdentifiers($this->table, true)
            . ' (id, ' . implode(', ', $escaped) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
            array_merge([$this->generateId()], array_values($data)),
        );

        // MySQL/MariaDB report 1 for an inserted row, 2 for an updated one and
        // 0 for a duplicate whose values didn't change (the MySQLi driver's
        // foundRows option is off).
        return $this->db->affectedRows() === 1;
    }

    /**
     * upsertForFrameSource() for many rows in multi-row statements, for
     * POST /frames/{id}/sources. A multi-row upsert only reports a total of
     * affected rows, so it can't tell which pairings were first appearances —
     * the caller asks existingSourceIdsForFrame() first. Rows for the same
     * pairing later in the list overwrite earlier ones (last writer wins, as
     * with one call per row).
     *
     * @param list<array<string, mixed>> $rows Every row with the same columns, every column but `id`
     */
    public function upsertManyForFrameSource(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);
        $escaped = array_map(fn (string $c): string => $this->db->escapeIdentifiers($c), $columns);
        $updates = [];

        foreach ($escaped as $i => $column) {
            if (! in_array($columns[$i], ['frame_id', 'source_id'], true)) {
                $updates[] = "{$column} = VALUES({$column})";
            }
        }

        $head = 'INSERT INTO ' . $this->db->protectIdentifiers($this->table, true)
            . ' (id, ' . implode(', ', $escaped) . ') VALUES ';
        $tail = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);

        foreach (array_chunk($rows, SourceModel::BULK_CHUNK) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $values[] = '(' . $this->db->escape($this->generateId()) . ', '
                    . implode(', ', array_map(fn ($c) => $this->db->escape($row[$c]), $columns)) . ')';
            }

            $this->db->query($head . implode(', ', $values) . $tail);
        }
    }

    /**
     * Which of these sources already have an observation on this frame.
     *
     * @param string[] $sourceIds
     *
     * @return array<string, true> source_id => true
     */
    public function existingSourceIdsForFrame(string $frameId, array $sourceIds): array
    {
        $existing = [];

        foreach (array_chunk(array_values(array_unique($sourceIds)), SourceModel::BULK_CHUNK) as $chunk) {
            $rows = $this->db->table($this->table)->select('source_id')
                ->where('frame_id', $frameId)->whereIn('source_id', $chunk)
                ->get()->getResultArray();

            foreach ($rows as $row) {
                $existing[$row['source_id']] = true;
            }
        }

        return $existing;
    }

    /**
     * Every source observed on this frame (served by uk_srcobs_frame_source).
     *
     * @return string[]
     */
    public function getSourceIdsForFrame(string $frameId): array
    {
        return array_column(
            $this->db->table($this->table)->select('source_id')->where('frame_id', $frameId)
                ->get()->getResultArray(),
            'source_id',
        );
    }

    /**
     * Every frame these sources were observed on (served by idx_srcobs_lightcurve).
     *
     * @param string[] $sourceIds
     *
     * @return string[]
     */
    public function getFrameIdsForSources(array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }

        return array_column(
            $this->db->table($this->table)->distinct()->select('frame_id')
                ->whereIn('source_id', array_values($sourceIds))
                ->get()->getResultArray(),
            'frame_id',
        );
    }

    /**
     * Every observation within `$radiusArcsec` of any of the given positions
     * — the bounding boxes findNearestSourceId() queries one at a time
     * (boundingBoxCandidates()), sent as one statement per BOXES_PER_QUERY
     * positions. A UNION ALL of one SELECT per box rather than one SELECT
     * with the boxes OR'd: MariaDB then range-scans idx_srcobs_coords once
     * per box, whereas with an OR it tests every box against every index
     * entry it reads (on 1.5 M observations of one field, 500 positions took
     * 3.8 s OR'd against 0.06 s as a UNION). The boxes are not filtered to
     * the exact radius here; the caller measures each row against its own
     * position (SkyMath::haversineArcsec()).
     *
     * @param list<array{0: float, 1: float}> $positions [ra, dec] pairs
     *
     * @return list<array{frame_id: string, source_id: string, ra: float, dec: float}>
     */
    public function boxCandidatesNear(array $positions, float $radiusArcsec): array
    {
        $marginDeg = $radiusArcsec / 3600.0;
        $table     = $this->db->protectIdentifiers($this->table, true);
        $raCol     = $this->db->escapeIdentifiers('ra');
        $decCol    = $this->db->escapeIdentifiers('dec');
        $seen      = [];
        $result    = [];

        foreach (array_chunk($positions, self::BOXES_PER_QUERY) as $chunk) {
            $selects = [];
            foreach ($chunk as [$ra, $dec]) {
                $raRanges = [];
                foreach (SkyMath::raRanges($ra, SkyMath::raMargin($dec, $marginDeg)) as [$min, $max]) {
                    $raRanges[] = "({$raCol} >= " . $this->db->escape((float) $min) . " AND {$raCol} <= " . $this->db->escape((float) $max) . ')';
                }

                $selects[] = "SELECT id, frame_id, source_id, {$raCol}, {$decCol} FROM {$table}"
                    . ' WHERE (' . implode(' OR ', $raRanges) . ')'
                    . " AND {$decCol} >= " . $this->db->escape($dec - $marginDeg)
                    . " AND {$decCol} <= " . $this->db->escape($dec + $marginDeg);
            }

            foreach ($this->db->query(implode(' UNION ALL ', $selects))->getResultArray() as $row) {
                if (isset($seen[$row['id']])) {
                    continue; // inside more than one box
                }
                $seen[$row['id']] = true;
                $result[]         = [
                    'frame_id'  => $row['frame_id'],
                    'source_id' => $row['source_id'],
                    'ra'        => (float) $row['ra'],
                    'dec'       => (float) $row['dec'],
                ];
            }
        }

        return $result;
    }

    /**
     * Delete this frame's observations of these sources (the reconciliation
     * of POST /frames/{id}/sources).
     *
     * @param string[] $sourceIds
     */
    public function deleteForFrame(string $frameId, array $sourceIds): void
    {
        foreach (array_chunk(array_values($sourceIds), SourceModel::BULK_CHUNK) as $chunk) {
            $this->db->table($this->table)->where('frame_id', $frameId)->whereIn('source_id', $chunk)->delete();
        }
    }

    /**
     * Get all observations for a frame.
     *
     * @param string $frameId Frame ID
     *
     * @return array Array of observation records
     */
    public function getObservationsForFrame(string $frameId): array
    {
        return $this->where('frame_id', $frameId)
            ->findAll();
    }

    /**
     * Count `source_observations` rows per frame, for a batch of frame ids — i.e. how many of
     * each frame's detected stars actually got recognized/persisted as a source measurement
     * (vs `frames.qc_star_count`, the pipeline's raw detection count before catalog matching).
     * Used by the /ui/frames "Stars" column (всего/распознано); one query for the whole page
     * instead of one per row.
     *
     * @param string[] $frameIds
     *
     * @return array<string, int> Keyed by frame_id; frames with zero observations are absent.
     */
    public function countByFrameIds(array $frameIds): array
    {
        if ($frameIds === []) {
            return [];
        }

        $rows = $this->select('frame_id, COUNT(*) AS cnt')
            ->whereIn('frame_id', $frameIds)
            ->groupBy('frame_id')
            ->findAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['frame_id']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Get the most recent observation for a source — used as its "current"
     * position, since `sources` itself no longer stores ra/dec (a static
     * first-detection snapshot would be actively misleading for anything
     * that moves, e.g. an MPC-matched asteroid).
     *
     * @param string $sourceId Source ID
     *
     * @return array|null Most recent observation record, or null if the
     *                     source has no observations (shouldn't normally
     *                     happen — a source is only ever created alongside
     *                     its first observation).
     */
    public function getLatestObservation(string $sourceId): ?array
    {
        return $this->where('source_id', $sourceId)
            ->orderBy('obs_time', 'DESC')
            ->first();
    }

    /**
     * Batch version of getLatestObservation() — one query for a whole page of sources instead of
     * N+1 per row. Used by the /ui/sources listing to show each source's current position (ra/dec)
     * without a per-source round trip.
     *
     * Fetches every observation row for the given source ids ordered so each source's rows are
     * grouped together with its most recent obs_time first, then keeps only the first row seen per
     * source_id in PHP — MariaDB has no simple "latest row per group" without window functions, and
     * nothing else in this codebase relies on those yet.
     *
     * @param string[] $sourceIds
     *
     * @return array<string, array> Keyed by source_id; sources with no observations are absent.
     */
    public function getLatestObservationsForSources(array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }

        $rows = $this->whereIn('source_id', $sourceIds)
            ->orderBy('source_id', 'ASC')
            ->orderBy('obs_time', 'DESC')
            ->findAll();

        $latest = [];
        foreach ($rows as $row) {
            if (! isset($latest[$row['source_id']])) {
                $latest[$row['source_id']] = $row;
            }
        }

        return $latest;
    }

    /**
     * Which pipeline should render each source's charts: the owner of the frame holding the
     * source's latest observation. A finder chart is built on the latest epoch's pixels (every
     * other epoch is only projected onto it or skipped when its file is not local — see
     * observatory-pipeline's modules/finder_chart), so the pipeline holding that frame is the
     * only one that can draw it at all.
     *
     * @param string[] $sourceIds
     *
     * @return array<string, ?string> source_id => pipeline_id (null = owner unknown); sources
     *                                with no observations are absent.
     */
    public function getChartPipelineForSources(array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }

        $rows = $this->db->table($this->table . ' so')
            ->select('so.source_id, f.pipeline_id')
            ->join('frames f', 'f.id = so.frame_id')
            ->whereIn('so.source_id', $sourceIds)
            ->orderBy('so.source_id', 'ASC')
            ->orderBy('so.obs_time', 'DESC')
            ->get()->getResultArray();

        $owners = [];
        foreach ($rows as $row) {
            if (! array_key_exists($row['source_id'], $owners)) {
                $owners[$row['source_id']] = $row['pipeline_id'];
            }
        }

        return $owners;
    }

    /**
     * Find every observation within radius of (ra, dec), nearest-first,
     * regardless of which source it belongs to.
     *
     * Uses a bounding-box pre-filter then Haversine for precise matching —
     * same approach as SourceModel used against `sources` before ra/dec
     * moved here.
     *
     * @param float $ra           RA in degrees
     * @param float $dec          Dec in degrees
     * @param float $radiusArcsec Search radius in arcseconds
     *
     * @return array List of ['source_id', 'ra', 'dec', 'obs_time', 'distance_arcsec'],
     *                sorted by distance ascending
     */
    private function matchesWithinRadius(float $ra, float $dec, float $radiusArcsec): array
    {
        $matches = [];

        foreach ($this->boundingBoxCandidates($ra, $dec, $radiusArcsec / 3600.0) as $obs) {
            $distance = SkyMath::haversineArcsec($ra, $dec, (float) $obs['ra'], (float) $obs['dec']);

            if ($distance <= $radiusArcsec) {
                $matches[] = [
                    'source_id'       => $obs['source_id'],
                    'ra'              => (float) $obs['ra'],
                    'dec'             => (float) $obs['dec'],
                    'obs_time'        => $obs['obs_time'],
                    'distance_arcsec' => $distance,
                ];
            }
        }

        usort($matches, static fn (array $a, array $b): int => $a['distance_arcsec'] <=> $b['distance_arcsec']);

        return $matches;
    }

    /**
     * Find the source_id of the nearest observation within radius of
     * (ra, dec) — the positional dedup fallback for sources with no
     * catalog identity to match on (see SourceModel::findByCoordinates()).
     *
     * @return string|null Nearest matching source_id, or null if none within radius
     */
    public function findNearestSourceId(float $ra, float $dec, float $radiusArcsec): ?string
    {
        $matches = $this->matchesWithinRadius($ra, $dec, $radiusArcsec);

        return $matches[0]['source_id'] ?? null;
    }

    /**
     * Cone search deduplicated to one (nearest) match per distinct source_id
     * — the "which known sources are near this position" query used by
     * SourceModel::coneSearch() / GET /sources/near. Unlike
     * findNearestSourceId(), returns every distinct source within radius,
     * not just the closest.
     *
     * @return array List of ['source_id', 'ra', 'dec', 'obs_time', 'distance_arcsec'],
     *               nearest-first, one entry per source_id
     */
    public function coneSearchDistinctSources(float $ra, float $dec, float $radiusArcsec): array
    {
        $seen    = [];
        $results = [];

        foreach ($this->matchesWithinRadius($ra, $dec, $radiusArcsec) as $match) {
            if (isset($seen[$match['source_id']])) {
                continue;
            }

            $seen[$match['source_id']] = true;
            $results[]                 = $match;
        }

        return $results;
    }

    /**
     * Bounding-box pre-filter on (ra, dec), corrected for two effects a naive
     * `ra BETWEEN ra-margin AND ra+margin` clause gets wrong:
     *
     *  - Declination scaling: the RA margin is widened by 1/cos(dec) so a
     *    fixed angular radius is still fully covered near the poles, where
     *    meridians converge and the same angular distance spans more RA
     *    degrees.
     *  - RA=0/360 seam: the RA window is split into two ranges (OR'd) when
     *    it straddles the seam, so e.g. a query at ra=0.001 still matches a
     *    source at ra=359.999.
     *
     * Callers apply the exact Haversine filter afterwards.
     *
     * @param float $ra        RA in degrees
     * @param float $dec       Dec in degrees
     * @param float $marginDeg Angular margin in degrees (radius, not diameter)
     *
     * @return array Candidate observation records
     */
    private function boundingBoxCandidates(float $ra, float $dec, float $marginDeg): array
    {
        $raMargin = SkyMath::raMargin($dec, $marginDeg);
        $raRanges = SkyMath::raRanges($ra, $raMargin);

        $builder = $this->groupStart();

        foreach ($raRanges as $i => [$min, $max]) {
            if ($i === 0) {
                $builder->where('ra >=', $min)->where('ra <=', $max);
            } else {
                $builder->orGroupStart()->where('ra >=', $min)->where('ra <=', $max)->groupEnd();
            }
        }

        return $builder->groupEnd()
            ->where('dec >=', $dec - $marginDeg)
            ->where('dec <=', $dec + $marginDeg)
            ->findAll();
    }
}

