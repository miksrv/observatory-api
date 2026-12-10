<?php

namespace Tests\Feature;

use App\Libraries\FrameSourcesSaver;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\DatabaseTestCase;

/**
 * POST /frames/{id}/sources saved set-wise (App\Libraries\FrameSourcesSaver): the per-source
 * rules of the old one-at-a-time loop, now across chunk boundaries and for frames of thousands
 * of sources, plus the recovery from a run that was killed half-way.
 *
 * @internal
 */
final class SaveSourcesBulkTest extends DatabaseTestCase
{
    use FeatureTestTrait;

    private const API_KEY = 'your-secret-key-here';
    private const ARCSEC  = 1 / 3600;
    private const CHUNK   = FrameSourcesSaver::SOURCES_PER_TRANSACTION;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        foreach (['source_charts', 'anomalies', 'frame_sources', 'source_observations', 'sources', 'frames'] as $table) {
            $db->query("DELETE FROM {$table}");
        }
    }

    private function createFrame(string $obsTime = '2024-03-15 22:01:34'): string
    {
        $id = uniqid('', true);
        $this->db()->table('frames')->insert([
            'id'           => $id,
            'filename'     => 'bulk_' . uniqid() . '.fits',
            'obs_time'     => $obsTime,
            'ra_center'    => 150.0,
            'dec_center'   => 30.0,
            'fov_deg'      => 1.0,
            'quality_flag' => 'OK',
        ]);

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $sources
     *
     * @return array<string, mixed>
     */
    private function postSources(string $frameId, array $sources): array
    {
        $result = $this->withHeaders(['X-API-Key' => self::API_KEY])->withBodyFormat('json')
            ->post("/api/v1/frames/{$frameId}/sources", ['filename' => 'bulk.fits', 'sources' => $sources]);
        $result->assertStatus(201);

        return json_decode($result->getJSON(), true);
    }

    /**
     * A field of `$n` sources on a grid 10" apart: every 10th uncatalogued, the rest Gaia.
     *
     * @return list<array<string, mixed>>
     */
    private function field(int $n, float $mag = 15.0, string $idPrefix = 'Gaia DR3 '): array
    {
        $sources = [];
        for ($k = 0; $k < $n; $k++) {
            $source = [
                'ra'   => 150.0 + ($k % 100) * 10 * self::ARCSEC,
                'dec'  => 30.0 + intdiv($k, 100) * 10 * self::ARCSEC,
                'mag'  => $mag,
                'snr'  => 20.0,
            ];
            if ($k % 10 !== 0) {
                $source['catalog_name'] = 'Gaia DR3';
                $source['catalog_id']   = $idPrefix . $k;
            }
            $sources[] = $source;
        }

        return $sources;
    }

    private function observationCount(string $sourceId): int
    {
        return (int) $this->db()->table('sources')->where('id', $sourceId)->get()->getRowArray()['observation_count'];
    }

    public function testLargeBatchIsSavedInFewStatementsAndARepeatChangesNothing(): void
    {
        $previous = $this->createFrame('2024-03-14 22:00:00');
        $this->postSources($previous, $this->field(5000, 14.0));

        $frameId = $this->createFrame();
        $sources = $this->field(5000);

        $queries = 0;
        $count   = static function () use (&$queries): void {
            $queries++;
        };
        Events::on('DBQuery', $count);

        try {
            $first = $this->postSources($frameId, $sources);
        } finally {
            Events::removeListener('DBQuery', $count);
        }

        // One statement per source would be 5 000+; the old loop ran four or five per source.
        $this->assertLessThan(200, $queries, "{$queries} statements for 5 000 sources");
        $this->assertSame(0, $first['new_sources']);
        $this->assertSame(5000, $first['matched_sources']);
        $this->assertCount(5000, array_unique($first['source_ids']));

        $second = $this->postSources($frameId, $sources);
        $this->assertSame($first['source_ids'], $second['source_ids']);
        $this->assertSame(0, $second['retracted_sources']);

        $db = $this->db();
        $this->assertSame(5000, $db->table('source_observations')->where('frame_id', $frameId)->countAllResults());
        $this->assertSame(5000, $db->table('frame_sources')->where('frame_id', $frameId)->countAllResults());
        $this->assertSame(5000, $db->table('sources')->countAllResults());
        $this->assertSame(
            5000,
            $db->table('sources')->where('observation_count', 2)->where('last_observed_at', '2024-03-15 22:01:34')->countAllResults(),
            'Every source counted once for each of its two frames, never again on the repeat.',
        );
    }

    /**
     * An uncatalogued source matches the source of the NEAREST observation within 2", and a
     * catalogued one only its identity, even with an observation of another source right there.
     */
    public function testUncataloguedMatchesTheNearestObservationAndCataloguedOnlyItsIdentity(): void
    {
        $old = $this->postSources($this->createFrame('2024-03-14 22:00:00'), [
            ['ra' => 150.0, 'dec' => 30.0, 'mag' => 18.0],
            ['ra' => 150.0, 'dec' => 30.0 + 1.5 * self::ARCSEC, 'mag' => 18.5],
            ['ra' => 151.0, 'dec' => 30.0, 'mag' => 12.0, 'catalog_name' => 'Gaia DR3', 'catalog_id' => 'Gaia DR3 1'],
        ]);

        $new = $this->postSources($this->createFrame(), [
            ['ra' => 150.0, 'dec' => 30.0 + 1.2 * self::ARCSEC, 'mag' => 18.4],                                   // 0.3" from #1
            ['ra' => 151.0, 'dec' => 30.0, 'mag' => 17.0, 'catalog_name' => 'MPC', 'catalog_id' => '2014 RY1'],    // on the star
            ['ra' => 151.2, 'dec' => 30.1, 'mag' => 12.1, 'catalog_name' => 'Gaia DR3', 'catalog_id' => 'Gaia DR3 1'], // far from its old position
        ]);

        $this->assertSame($old['source_ids'][1], $new['source_ids'][0]);
        $this->assertNotContains($new['source_ids'][1], $old['source_ids']);
        $this->assertSame($old['source_ids'][2], $new['source_ids'][2]);
        $this->assertSame(1, $new['new_sources']);
    }

    /**
     * Two uncatalogued detections within 2" stay two sources when they land in different chunks
     * too — the first chunk's observation is already committed when the second is resolved.
     */
    public function testCloseUncataloguedPairAcrossAChunkBoundaryStaysDistinct(): void
    {
        $sources                  = $this->field(self::CHUNK + 10);
        $sources[self::CHUNK - 1] = ['ra' => 155.0, 'dec' => 31.0, 'mag' => 18.2];
        $sources[self::CHUNK + 5] = ['ra' => 155.0, 'dec' => 31.0 + self::ARCSEC, 'mag' => 19.5];

        $json = $this->postSources($this->createFrame(), $sources);

        $this->assertNotSame($json['source_ids'][self::CHUNK - 1], $json['source_ids'][self::CHUNK + 5]);
        $this->assertSame(self::CHUNK + 10, $json['new_sources']);
    }

    /**
     * The same catalogued source twice in one request — within a chunk and across chunks: one
     * row, counted as new once and found after that, and an existing source counted once for
     * this frame.
     */
    public function testRepeatedIdentityInOneRequestIsOneSourceCountedOnce(): void
    {
        $old      = $this->postSources($this->createFrame('2024-03-14 22:00:00'), [
            ['ra' => 149.0, 'dec' => 30.0, 'mag' => 12.0, 'catalog_name' => 'Gaia DR3', 'catalog_id' => 'Gaia DR3 known'],
        ]);
        $knownId  = $old['source_ids'][0];
        $sources  = $this->field(self::CHUNK + 20);
        $repeated = ['ra' => 152.0, 'dec' => 30.0, 'mag' => 17.0, 'catalog_name' => 'MPC', 'catalog_id' => 'Ceres'];
        $known    = ['ra' => 149.0, 'dec' => 30.0, 'mag' => 12.1, 'catalog_name' => 'Gaia DR3', 'catalog_id' => 'Gaia DR3 known'];

        $sources[3]               = $repeated;
        $sources[7]               = $repeated;
        $sources[self::CHUNK + 1] = $repeated;
        $sources[5]               = $known;
        $sources[self::CHUNK + 2] = $known;

        $frameId = $this->createFrame();
        $json    = $this->postSources($frameId, $sources);

        $ceres = $json['source_ids'][3];
        $this->assertSame($ceres, $json['source_ids'][7]);
        $this->assertSame($ceres, $json['source_ids'][self::CHUNK + 1]);
        $this->assertSame($knownId, $json['source_ids'][5]);
        $this->assertSame($knownId, $json['source_ids'][self::CHUNK + 2]);

        // field() gives CHUNK + 20 distinct sources; 5 slots were overwritten by 2 identities.
        $this->assertSame(self::CHUNK + 20 - 5 + 1, $json['new_sources']); // + Ceres
        $this->assertSame(4, $json['matched_sources']); // Ceres twice more, the known star twice
        $this->assertSame(1, $this->observationCount($ceres));
        $this->assertSame(2, $this->observationCount($knownId));
        $this->assertSame(1, $this->db()->table('source_observations')->where('frame_id', $frameId)->where('source_id', $ceres)->countAllResults());

        // The last occurrence's photometry is what stays (last writer wins).
        $row = $this->db()->table('source_observations')->where('frame_id', $frameId)->where('source_id', $knownId)->get()->getRowArray();
        $this->assertEqualsWithDelta(12.1, (float) $row['mag'], 1e-6);
    }

    /**
     * A re-analysis whose first detection lands next to where another of this frame's sources
     * used to be takes that source over; the source's own detection, coming later, then sees
     * the rewritten position, not the stale one, and becomes a distinct source — exactly what
     * the one-at-a-time loop did with each upsert visible to the next lookup.
     */
    public function testRewrittenObservationsOfThisFrameSupersedeTheirOldPositions(): void
    {
        $frameId = $this->createFrame();
        $a       = $this->postSources($frameId, [['ra' => 150.0, 'dec' => 30.0, 'mag' => 18.0]])['source_ids'][0];

        $json = $this->postSources($frameId, [
            ['ra' => 150.0, 'dec' => 30.0 + 1.5 * self::ARCSEC, 'mag' => 18.3],
            ['ra' => 150.0, 'dec' => 30.0, 'mag' => 18.0],
        ]);

        $this->assertSame($a, $json['source_ids'][0]);
        $this->assertNotSame($a, $json['source_ids'][1]);
        $this->assertSame(1, $json['new_sources']);
        $this->assertSame(1, $this->observationCount($a));
    }

    public function testUncataloguedSourceMatchesAcrossTheRaSeam(): void
    {
        $old = $this->postSources($this->createFrame('2024-03-14 22:00:00'), [['ra' => 359.99995, 'dec' => 10.0, 'mag' => 18.0]]);
        $new = $this->postSources($this->createFrame(), [['ra' => 0.0001, 'dec' => 10.0, 'mag' => 18.1]]); // ~0.54" away

        $this->assertSame($old['source_ids'], $new['source_ids']);
    }

    /**
     * A run killed half-way (the hosting's time limit) left its committed chunks linked beside
     * the previous run's set. The next run that completes retracts everything it does not
     * confirm — the old set and the partial one alike — and purges what is left with no
     * observation anywhere, chart files included.
     */
    public function testACompletedRunRemovesWhatAKilledRunLeftBehind(): void
    {
        $other   = $this->createFrame('2024-03-14 22:00:00');
        $frameId = $this->createFrame();

        // The previous complete run: 600 sources, the first 100 also seen on another frame.
        $oldSet = $this->field(600, 15.0, 'Gaia DR3 old ');
        $this->postSources($other, array_slice($oldSet, 0, 100));
        $oldIds = $this->postSources($frameId, $oldSet)['source_ids'];

        // The killed run: its first chunk committed (here: the same writes, done directly).
        $newSet  = $this->field(1200, 16.0, 'Gaia DR3 new ');
        $partial = array_slice($newSet, 0, self::CHUNK);
        (new FrameSourcesSaver($this->db(), $frameId, '2024-03-15 22:01:34'))->save($partial);
        $this->assertSame(600 + self::CHUNK - 50, $this->db()->table('frame_sources')->where('frame_id', $frameId)->countAllResults(),
            'Old set plus the partial new one (its 50 uncatalogued sources re-matched old ones by position).');

        $chartId = $oldIds[599];
        $this->db()->table('source_charts')->insert(['id' => uniqid('', true), 'source_id' => $chartId, 'style' => 'track', 'frame_count' => 1]);
        $chartFile = $this->chartsDir() . $chartId . '_track.png';
        file_put_contents($chartFile, 'png');

        $json = $this->postSources($frameId, $newSet);

        $db        = $this->db();
        $confirmed = array_values(array_unique($json['source_ids']));
        $linked    = array_column($db->table('frame_sources')->select('source_id')->where('frame_id', $frameId)->get()->getResultArray(), 'source_id');
        sort($confirmed);
        sort($linked);
        $this->assertSame($confirmed, $linked);
        $this->assertSame(count($confirmed), $db->table('source_observations')->where('frame_id', $frameId)->countAllResults());

        // Old catalogued sources not re-matched are retracted; those only on this frame purged.
        $this->assertGreaterThan(0, $json['retracted_sources']);
        $this->assertSame(100, $db->table('frame_sources')->where('frame_id', $other)->countAllResults(), 'The other frame keeps its links.');
        $this->assertNull($db->table('sources')->where('id', $chartId)->get()->getRowArray());
        $this->assertSame(0, $db->table('source_charts')->where('source_id', $chartId)->countAllResults());
        $this->assertFileDoesNotExist($chartFile);

        // Nothing is left without an observation, and nothing new was counted twice.
        $this->assertSame(0, (int) $db->query(
            'SELECT COUNT(*) AS n FROM sources s WHERE NOT EXISTS (SELECT 1 FROM source_observations o WHERE o.source_id = s.id)',
        )->getRow()->n);
        $this->assertSame(0, $db->table('sources')->where('observation_count >', 2)->countAllResults());
    }
}
