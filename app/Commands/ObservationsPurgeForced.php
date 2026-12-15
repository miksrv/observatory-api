<?php

namespace App\Commands;

use App\Models\SourceModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\BaseConnection;

/**
 * Delete forced Gaia photometry rows that carry no magnitude.
 *
 * observatory-pipeline before 1.8.2 forced photometry at every Gaia position even on a frame
 * without a zero point (narrowband, 8-bit, failed calibration). Such a row has no `mag`, only
 * repeats the catalog position, and adds nothing to a light curve: one Ha frame of NGC6992 had
 * about 16 000 of them out of 18 000. Before the `forced` column (API 1.9.0) the flag was not
 * stored, so an old forced row is recognised by the constant `elongation = 1` the pipeline
 * writes for it (a detection has a measured one).
 *
 * A row matches when its source is a `Gaia DR3` one, `mag IS NULL`, and `forced = 1` or
 * `elongation = 1` — unless the source has an anomaly, a review or a chart on any frame: those
 * keep every row (purging a source deletes its anomalies and charts, and its reviews cascade). Frame by frame, in transactions of CHUNK rows, so no statement runs long on
 * shared hosting: delete the rows, purge every source left with no observation anywhere
 * (with its anomalies and charts, SourceModel::purgeOrphaned()), recompute the rest's
 * observation counts. Safe to stop and run again: deleted rows no longer match. `--offset` and
 * `--limit` work through the archive in parts (frames in obs_time order; the [n/m] counter is
 * the position in that order).
 *
 * Run it with no pipeline task running: a source purged here while a worker saves or reads it
 * loses that worker's new observation, anomaly or chart.
 */
class ObservationsPurgeForced extends BaseCommand
{
    private const CHUNK = 500;

    protected $group       = 'Database';
    protected $name        = 'observations:purge-forced';
    protected $description = 'Delete forced Gaia photometry rows without a magnitude (pipeline < 1.8.2), frame by frame';
    protected $usage       = 'observations:purge-forced [--dry-run] [--frame <frame_id>] [--offset <frames>] [--limit <frames>]';
    protected $options     = [
        '--dry-run' => 'Only count the matching rows per frame, delete nothing',
        '--frame'   => 'Only this frame',
        '--offset'  => 'Skip this many frames first (in obs_time order), to work through the archive in parts',
        '--limit'   => 'Stop after this many frames (in obs_time order)',
    ];

    private const VALUE_OPTIONS = ['frame', 'offset', 'limit'];

    public function run(array $params): void
    {
        // Options arrive in $params under their names (spark merges CLI::getOptions() into it).
        $options = array_filter($params, 'is_string', ARRAY_FILTER_USE_KEY);

        // A bare word is a forgotten `--` (`dry-run` for `--dry-run`): ignoring it would run the
        // real delete over every frame.
        if (count($options) !== count($params)) {
            CLI::error('Unexpected argument "' . implode(' ', array_diff_key($params, $options)) . "\". Usage: php spark {$this->usage}");

            return;
        }

        // A mistyped option must not widen a delete to the whole database: `--frame=abc` is stored
        // by CodeIgniter as an option named "frame=abc", and `--frame` alone has no value.
        foreach (array_keys($options) as $name) {
            if (! in_array($name, ['dry-run', ...self::VALUE_OPTIONS], true)) {
                CLI::error("Unknown option --{$name}. Usage: php spark {$this->usage}");

                return;
            }
        }
        foreach (self::VALUE_OPTIONS as $name) {
            $value = $options[$name] ?? null;
            if (array_key_exists($name, $options) && (! is_string($value) || $value === ''
                || ($name !== 'frame' && ! ctype_digit($value)))) {
                CLI::error("--{$name} needs a value" . ($name === 'frame' ? '' : ' (a whole number)') . '.');

                return;
            }
        }

        $db     = db_connect();
        $dryRun = array_key_exists('dry-run', $options);
        $frame  = $options['frame'] ?? null;
        $offset = (int) ($options['offset'] ?? 0);
        $limit  = (int) ($options['limit'] ?? 0);

        $builder = $db->table('frames')->select('id, filename')->orderBy('obs_time', 'ASC')->orderBy('id', 'ASC');
        if ($frame !== null) {
            $builder->where('id', $frame);
        }
        if ($limit > 0 || $offset > 0) {
            // MariaDB has no OFFSET without LIMIT: an offset alone reads to the end.
            $builder->limit($limit > 0 ? $limit : PHP_INT_MAX, $offset);
        }
        $frames = $builder->get()->getResultArray();

        $sources = new SourceModel();
        $totals  = ['frames' => 0, 'matched_frames' => 0, 'rows' => 0, 'purged' => 0];

        foreach ($frames as $i => $row) {
            $matches = $this->forcedRowsWithoutMag($db, $row['id']);
            $totals['frames']++;

            if ($matches === []) {
                continue;
            }

            $totals['matched_frames']++;
            $totals['rows'] += count($matches);
            $purged = 0;

            if (! $dryRun) {
                foreach (array_chunk($matches, self::CHUNK) as $chunk) {
                    $purged += $this->deleteChunk($db, $sources, $chunk);
                }
                $totals['purged'] += $purged;
            }

            CLI::write(sprintf(
                '[%d/%d] %s: %d forced rows without mag%s',
                $offset + $i + 1, $offset + count($frames), $row['filename'], count($matches),
                $dryRun ? '' : ", deleted ({$purged} sources purged)",
            ));
        }

        CLI::newLine();
        CLI::write(sprintf(
            '%s: %d frames checked, %d with matches, %d rows%s.',
            $dryRun ? 'Dry run' : 'Done', $totals['frames'], $totals['matched_frames'], $totals['rows'],
            $dryRun ? ' would be deleted' : " deleted, {$totals['purged']} sources purged",
        ), 'green');
    }

    /**
     * The frame's forced Gaia rows without a magnitude (read on uk_srcobs_frame_source).
     *
     * @return list<array{id: string, source_id: string}>
     */
    private function forcedRowsWithoutMag(BaseConnection $db, string $frameId): array
    {
        return $db->query(
            'SELECT so.id, so.source_id FROM source_observations so'
            . ' JOIN sources s ON s.id = so.source_id'
            . " WHERE so.frame_id = ? AND so.mag IS NULL AND s.catalog_name = 'Gaia DR3'"
            . ' AND (so.forced = 1 OR so.elongation = 1)'
            // Never a source anything else refers to: purging a source deletes its anomalies and
            // charts, and its reviews cascade (the labels for a future classifier).
            . ' AND NOT EXISTS (SELECT 1 FROM anomalies a WHERE a.source_id = so.source_id)'
            . ' AND NOT EXISTS (SELECT 1 FROM anomaly_reviews r WHERE r.source_id = so.source_id)'
            . ' AND NOT EXISTS (SELECT 1 FROM source_charts c WHERE c.source_id = so.source_id)',
            [$frameId],
        )->getResultArray();
    }

    /**
     * Delete one chunk of rows in a transaction; returns how many sources it purged.
     *
     * @param list<array{id: string, source_id: string}> $chunk
     */
    private function deleteChunk(BaseConnection $db, SourceModel $sources, array $chunk): int
    {
        $sourceIds = array_values(array_unique(array_column($chunk, 'source_id')));

        $db->transException(true)->transStart();
        $db->table('source_observations')->whereIn('id', array_column($chunk, 'id'))->delete();
        $purged = $sources->purgeOrphaned($sourceIds);
        $sources->recomputeObservationStats(array_values(array_diff($sourceIds, $purged)));
        $db->transComplete();

        return count($purged);
    }
}
