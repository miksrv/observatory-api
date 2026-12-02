<?php

namespace Tests\Feature;

use App\Database\Migrations\ReaderKeysAndStatsFromFrames;
use App\Models\PipelineModel;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\DatabaseTestCase;

/**
 * 2026-12-01-000001_ReaderKeysAndStatsFromFrames: down() revokes the reader keys, brings
 * `object_stats` back rebuilt from the frames and removes `pipelines.role` and the
 * `(object, obs_time)` index; up() reverses it and can run again over a partly migrated schema.
 * The test leaves the schema as up() made it.
 *
 * @internal
 */
final class ReaderKeysMigrationTest extends DatabaseTestCase
{
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['task_items', 'tasks', 'anomalies', 'frame_sources', 'source_observations', 'sources', 'frames'] as $table) {
            $this->db()->query("DELETE FROM {$table}");
        }
    }

    protected function tearDown(): void
    {
        // Whatever happened, end on the migrated schema the rest of the suite expects
        if ($this->db()->tableExists('object_stats', false)) {
            $this->migration()->up();
        }
        $this->db()->query('DELETE FROM frames');
        $this->db()->query("DELETE FROM pipelines WHERE name <> 'default'");
        parent::tearDown();
    }

    private function migration(): ReaderKeysAndStatsFromFrames
    {
        // Date-prefixed migration files aren't PSR-4 autoloadable.
        require_once APPPATH . 'Database/Migrations/2026-12-01-000001_ReaderKeysAndStatsFromFrames.php';

        return new ReaderKeysAndStatsFromFrames(\Config\Database::forge($this->db()));
    }

    private function insertFrame(string $object, ?string $filter, float $exptime): void
    {
        $this->db()->table('frames')->insert([
            'id'         => uniqid('', true),
            'filename'   => 'migration_' . uniqid('', true) . '.fits',
            'obs_time'   => '2024-03-15 20:00:00',
            'ra_center'  => 1.0,
            'dec_center' => 2.0,
            'fov_deg'    => 1.0,
            'object'     => $object,
            'filter'     => $filter,
            'exptime'    => $exptime,
        ]);
    }

    public function testDownRevokesReaderKeysBeforeDroppingTheRole(): void
    {
        $reader   = (new PipelineModel())->createWithKey('portal-rollback', PipelineModel::ROLE_READER);
        $pipeline = (new PipelineModel())->createWithKey('observatory-rollback');

        $this->migration()->down();
        $this->db()->resetDataCache();

        // The reader key would now authenticate as a pipeline: it must be switched off
        $this->assertNotNull($this->db()->table('pipelines')->where('id', $reader['pipeline']['id'])->get()->getRowArray()['revoked_at']);
        $this->assertNull($this->db()->table('pipelines')->where('id', $pipeline['pipeline']['id'])->get()->getRowArray()['revoked_at']);
        $this->withHeaders(['X-API-Key' => $reader['key']])->get('/api/v1/tasks')->assertStatus(401);

        $this->migration()->up();
    }

    public function testUpRunsAgainOverAPartlyMigratedSchema(): void
    {
        // Already migrated: the column and the index exist, object_stats is gone
        $this->migration()->up();
        $this->migration()->up();
        $this->db()->resetDataCache();

        $this->assertTrue($this->db()->fieldExists('role', 'pipelines'));
        $this->assertArrayHasKey('idx_frames_object_obs_time', $this->db()->getIndexData('frames'));
        $this->assertFalse($this->db()->tableExists('object_stats', false));
    }

    public function testDownRebuildsObjectStatsAndUpDropsIt(): void
    {
        $this->insertFrame('M51', 'L', 60.0);
        $this->insertFrame('M51', 'L', 90.0);
        $this->insertFrame('M51', null, 30.0);

        $this->migration()->down();

        $db = $this->db();
        $db->resetDataCache();
        $this->assertTrue($db->tableExists('object_stats', false));
        $this->assertFalse($db->fieldExists('role', 'pipelines'));

        $rows = $db->table('object_stats')->select('object, filter, frame_count, total_exposure_sec')->orderBy('filter', 'ASC')->get()->getResultArray();
        $this->assertSame([
            ['object' => 'M51', 'filter' => null, 'frame_count' => '1', 'total_exposure_sec' => '30'],
            ['object' => 'M51', 'filter' => 'L', 'frame_count' => '2', 'total_exposure_sec' => '150'],
        ], $rows);

        $this->migration()->up();
        $db->resetDataCache();

        $this->assertFalse($db->tableExists('object_stats', false));
        $this->assertTrue($db->fieldExists('role', 'pipelines'));
        $this->assertSame('pipeline', $db->table('pipelines')->where('name', 'default')->get()->getRowArray()['role']);
        $indexes = array_keys($db->getIndexData('frames'));
        $this->assertContains('idx_frames_object_obs_time', $indexes);
    }
}
