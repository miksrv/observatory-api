<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;

/**
 * `php spark observations:purge-forced`: deletes forced Gaia rows without a magnitude and
 * nothing else.
 *
 * @internal
 */
final class ObservationsPurgeForcedTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['anomaly_reviews', 'source_charts', 'anomalies', 'source_observations', 'sources', 'frames'] as $table) {
            $this->db()->query("DELETE FROM {$table}");
        }
    }

    private function frame(string $obsTime): string
    {
        $id = uniqid('', true);
        $this->db()->table('frames')->insert([
            'id' => $id, 'filename' => 'purge_' . uniqid() . '.fits', 'object' => 'NGC6992',
            'obs_time' => $obsTime, 'ra_center' => 314.0, 'dec_center' => 31.0, 'fov_deg' => 1.0,
        ]);

        return $id;
    }

    private function source(string $catalogName, int $count): string
    {
        $id = uniqid('', true);
        $this->db()->table('sources')->insert([
            'id' => $id, 'catalog_name' => $catalogName, 'catalog_id' => uniqid(),
            'observation_count' => $count,
        ]);

        return $id;
    }

    private function observe(string $frameId, string $sourceId, ?float $mag, float $elongation, int $forced = 0): void
    {
        $obsTime = $this->db()->table('frames')->select('obs_time')->where('id', $frameId)->get()->getRowArray()['obs_time'];
        $this->db()->table('source_observations')->insert([
            'id' => uniqid('', true), 'source_id' => $sourceId, 'frame_id' => $frameId,
            'ra' => 314.0, 'dec' => 31.0, 'mag' => $mag, 'elongation' => $elongation,
            'forced' => $forced, 'obs_time' => $obsTime,
        ]);
    }

    /** @return array<string, string> name => source id */
    private function scene(): array
    {
        $ha    = $this->frame('2026-12-01 20:00:00');
        $lum   = $this->frame('2026-12-02 20:00:00');
        $ids   = [
            'only_forced'  => $this->source('Gaia DR3', 1),
            'also_on_lum'  => $this->source('Gaia DR3', 2),
            'flagged'      => $this->source('Gaia DR3', 1),
            'detected'     => $this->source('Gaia DR3', 1),
            'with_mag'     => $this->source('Gaia DR3', 1),
            'twomass'      => $this->source('2MASS', 1),
        ];

        $this->observe($ha, $ids['only_forced'], null, 1.0);
        $this->observe($ha, $ids['also_on_lum'], null, 1.0);
        $this->observe($lum, $ids['also_on_lum'], 15.2, 1.0, 1);
        $this->observe($ha, $ids['flagged'], null, 1.3, 1);
        $this->observe($ha, $ids['detected'], null, 1.3);
        $this->observe($ha, $ids['with_mag'], 14.0, 1.0);
        $this->observe($ha, $ids['twomass'], null, 1.0);

        return $ids;
    }

    private function observationsOf(string $sourceId): int
    {
        return $this->db()->table('source_observations')->where('source_id', $sourceId)->countAllResults();
    }

    public function testDeletesOnlyForcedGaiaRowsWithoutMag(): void
    {
        $ids = $this->scene();

        command('observations:purge-forced');

        // Deleted: forced Gaia rows without mag, by the old elongation guess or the new flag.
        $this->assertSame(0, $this->observationsOf($ids['only_forced']));
        $this->assertSame(0, $this->observationsOf($ids['flagged']));
        $this->assertSame(1, $this->observationsOf($ids['also_on_lum']), 'Its calibrated forced row on L stays.');

        // Kept: a detection, a row with a magnitude, another catalog.
        $this->assertSame(1, $this->observationsOf($ids['detected']));
        $this->assertSame(1, $this->observationsOf($ids['with_mag']));
        $this->assertSame(1, $this->observationsOf($ids['twomass']));

        // A source left with no observation is purged; the rest have their counts recomputed.
        $sources = array_column($this->db()->table('sources')->get()->getResultArray(), null, 'id');
        $this->assertArrayNotHasKey($ids['only_forced'], $sources);
        $this->assertArrayNotHasKey($ids['flagged'], $sources);
        $this->assertSame(1, (int) $sources[$ids['also_on_lum']]['observation_count']);
        $this->assertSame('2026-12-02 20:00:00', $sources[$ids['also_on_lum']]['first_observed_at']);
    }

    /**
     * `--frame=x` (stored as an option named "frame=x"), `--frame` without a value or a bare
     * `dry-run` (a forgotten `--`) must stop the command, not widen the delete to every frame.
     */
    public function testAMistypedOptionDeletesNothing(): void
    {
        $this->scene();
        $before = $this->db()->table('source_observations')->countAllResults();

        foreach (['observations:purge-forced --frame=abc', 'observations:purge-forced --frame', 'observations:purge-forced --limit x', 'observations:purge-forced dry-run'] as $call) {
            command($call);
            $this->assertSame($before, $this->db()->table('source_observations')->countAllResults(), $call);
        }
    }

    public function testOffsetAndLimitSelectAPartOfTheArchive(): void
    {
        $ids = $this->scene();   // its Ha frame (2026-12-01) comes first, the L frame second

        command('observations:purge-forced --offset 1 --limit 1');

        $this->assertSame(1, $this->observationsOf($ids['only_forced']), 'The first frame was skipped.');

        command('observations:purge-forced --offset 0 --limit 1');

        $this->assertSame(0, $this->observationsOf($ids['only_forced']));
    }

    /**
     * Purging a source deletes its anomalies and charts, and its reviews cascade: a source
     * anything refers to keeps its rows.
     */
    public function testASourceWithAnAnomalyReviewOrChartKeepsItsRows(): void
    {
        $ids     = $this->scene();
        $frameId = $this->db()->table('source_observations')->where('source_id', $ids['only_forced'])
            ->get()->getRowArray()['frame_id'];

        $this->db()->table('anomalies')->insert([
            'id' => uniqid('', true), 'frame_id' => $frameId, 'source_id' => $ids['only_forced'],
            'anomaly_type' => 'UNKNOWN', 'ra' => 314.0, 'dec' => 31.0,
        ]);
        $this->db()->table('anomaly_reviews')->insert([
            'id' => uniqid('', true), 'frame_id' => $frameId, 'source_id' => $ids['flagged'],
            'anomaly_type' => 'UNKNOWN', 'label' => 'HOT_PIXEL',
        ]);
        $this->db()->table('source_charts')->insert([
            'id' => uniqid('', true), 'source_id' => $ids['also_on_lum'], 'style' => 'track', 'frame_count' => 2,
        ]);

        command('observations:purge-forced');

        $this->assertSame(1, $this->observationsOf($ids['only_forced']));
        $this->assertSame(1, $this->observationsOf($ids['flagged']));
        $this->assertSame(2, $this->observationsOf($ids['also_on_lum']));
        $this->assertSame(1, $this->db()->table('anomalies')->countAllResults());
        $this->assertSame(1, $this->db()->table('anomaly_reviews')->countAllResults());
        $this->assertSame(1, $this->db()->table('source_charts')->countAllResults());
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->scene();
        $before = $this->db()->table('source_observations')->countAllResults();

        command('observations:purge-forced --dry-run');

        $this->assertSame($before, $this->db()->table('source_observations')->countAllResults());
        $this->assertSame(6, $this->db()->table('sources')->countAllResults());
    }
}
