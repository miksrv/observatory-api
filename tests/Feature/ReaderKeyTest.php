<?php

namespace Tests\Feature;

use App\Models\PipelineModel;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Tests\Support\DatabaseTestCase;
use Tests\Support\SignsInToUi;

/**
 * Read-only API keys (`pipelines.role = reader`, 1.7.0): what a reader may call, the 403 for
 * everything else, and that a reader is never treated as a pipeline — not in the web UI, not in the
 * RESTART fan-out, not in the legacy heartbeat.
 *
 * @internal
 */
final class ReaderKeyTest extends DatabaseTestCase
{
    use FeatureTestTrait;
    use SignsInToUi;
    use StreamFilterTrait;

    private string $readerId;
    private string $readerKey;

    /** @var array<string, ?string> settings rows changed by a test, restored in tearDown() */
    private array $settingsToRestore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToUi();

        $db = $this->db();
        $db->query('DELETE FROM task_items');
        $db->query('DELETE FROM tasks');
        $db->query('DELETE FROM anomalies');
        $db->query('DELETE FROM frame_sources');
        $db->query('DELETE FROM source_observations');
        $db->query('DELETE FROM sources');
        $db->query('DELETE FROM frames');
        $db->query("DELETE FROM pipelines WHERE name <> 'default'");

        $created         = (new PipelineModel())->createWithKey('astronomy-portal', PipelineModel::ROLE_READER);
        $this->readerId  = $created['pipeline']['id'];
        $this->readerKey = $created['key'];
    }

    protected function tearDown(): void
    {
        foreach ($this->settingsToRestore as $param => $value) {
            $this->db()->table('settings')->where('param', $param)->update(['value' => $value]);
        }
        parent::tearDown();
    }

    private function asReader(): self
    {
        return $this->withHeaders(['X-API-Key' => $this->readerKey]);
    }

    private function createFrame(): string
    {
        $id = uniqid('', true);
        $this->db()->table('frames')->insert([
            'id'         => $id,
            'filename'   => 'reader_' . uniqid() . '.fits',
            'object'     => 'M31',
            'obs_time'   => '2026-10-01 20:00:00',
            'ra_center'  => 10.0,
            'dec_center' => 20.0,
            'fov_deg'    => 1.0,
            'exptime'    => 60.0,
        ]);

        return $id;
    }

    // -------------------------------------------------------------------------
    // What a reader may call
    // -------------------------------------------------------------------------

    public function testReaderReadsFramesAndStats(): void
    {
        $frameId = $this->createFrame();

        $this->asReader()->get('/api/v1/frames')->assertStatus(200);
        $this->asReader()->get('/api/v1/frames/' . $frameId)->assertStatus(200);
        $this->asReader()->get('/api/v1/stats/objects')->assertStatus(200);
        $this->asReader()->get('/api/v1/stats/objects/M31')->assertStatus(200);
        $this->asReader()->get('/api/v1/stats/nights')->assertStatus(200);
    }

    public function testReaderIsForbiddenEverythingElse(): void
    {
        $frameId = $this->createFrame();

        foreach (['/api/v1/tasks', '/api/v1/settings', '/api/v1/frames/covering?ra=10&dec=20', '/api/v1/frames/' . $frameId . '/sources', '/api/v1/sources/near?ra=10&dec=20&radius_arcsec=5'] as $path) {
            $result = $this->asReader()->get($path);
            $result->assertStatus(403);
            $this->assertSame(['error' => 'Forbidden', 'details' => []], json_decode($result->getJSON(), true), $path);
        }

        $this->asReader()->withBodyFormat('json')->post('/api/v1/frames', [
            'filename' => 'x.fits', 'obs_time' => '2026-10-01T20:00:00Z', 'ra_center' => 1.0, 'dec_center' => 2.0, 'fov_deg' => 1.0,
        ])->assertStatus(403);
        $this->asReader()->withBodyFormat('json')->post('/api/v1/tasks', ['type' => 'RESTART'])->assertStatus(403);

        $this->assertSame(0, $this->db()->table('frames')->where('filename', 'x.fits')->countAllResults());
        $this->assertSame(0, $this->db()->table('tasks')->countAllResults());
    }

    public function testReaderIsForbiddenOtherMethodsOnItsPaths(): void
    {
        $frameId = $this->createFrame();

        foreach (['/api/v1/frames', '/api/v1/frames/' . $frameId, '/api/v1/stats/objects', '/api/v1/stats/objects/M31', '/api/v1/stats/object?name=M31', '/api/v1/stats/nights'] as $path) {
            foreach (['post', 'put', 'patch', 'delete'] as $method) {
                $status = $this->asReader()->withBodyFormat('json')->{$method}($path, [])->response()->getStatusCode();
                $this->assertContains($status, [403, 404], strtoupper($method) . ' ' . $path);
            }
        }

        $this->assertSame(1, $this->db()->table('frames')->countAllResults());
    }

    public function testReaderReadsTheObjectByName(): void
    {
        $this->createFrame();

        $this->asReader()->get('/api/v1/stats/object?name=M31')->assertStatus(200);
    }

    public function testRevokedReaderIsUnauthorized(): void
    {
        (new PipelineModel())->revoke($this->readerId);

        $this->asReader()->get('/api/v1/stats/objects')->assertStatus(401);
    }

    // -------------------------------------------------------------------------
    // A reader is not a pipeline
    // -------------------------------------------------------------------------

    public function testReaderRequestKeepsItsOwnHeartbeatButNotThePipelines(): void
    {
        $this->settingsToRestore['pipeline_last_seen_at'] = $this->db()->table('settings')->where('param', 'pipeline_last_seen_at')->get()->getRowArray()['value'] ?? null;
        $this->db()->table('settings')->where('param', 'pipeline_last_seen_at')->update(['value' => null]);

        $this->asReader()->get('/api/v1/stats/objects')->assertStatus(200);

        $this->assertNotNull((new PipelineModel())->find($this->readerId)['last_seen_at']);
        $this->assertNull($this->db()->table('settings')->where('param', 'pipeline_last_seen_at')->get()->getRowArray()['value']);
    }

    public function testReaderIsLeftOutOfPipelineLists(): void
    {
        $model = new PipelineModel();

        $this->assertArrayNotHasKey($this->readerId, $model->getActiveNames());
        $this->assertArrayNotHasKey($this->readerId, $model->getAllNames());
        $this->assertNotContains($this->readerId, array_column($model->getOverview(), 'id'));

        $withReaders = array_column($model->getOverview(true), 'role', 'id');
        $this->assertSame('reader', $withReaders[$this->readerId]);
        $this->assertContains('pipeline', $withReaders);
    }

    public function testDashboardDoesNotShowTheReader(): void
    {
        $page = $this->get('/ui');
        $page->assertStatus(200);
        $page->assertDontSee('astronomy-portal');
    }

    public function testSavingSettingsDoesNotRestartTheReader(): void
    {
        $setting = $this->db()->table('settings')->where('type', 'config')->get()->getRowArray();
        $this->settingsToRestore[$setting['param']] = $setting['value'];

        $this->post('/ui/settings', $this->uiForm(['setting_' . $setting['id'] => ($setting['value'] ?? '') . '-changed']));

        $targets = array_column($this->db()->table('tasks')->where('type', 'RESTART')->get()->getResultArray(), 'pipeline_id');
        $this->assertNotEmpty($targets);
        $this->assertNotContains($this->readerId, $targets);
    }

    // -------------------------------------------------------------------------
    // spark pipeline:create --reader / pipeline:list
    // -------------------------------------------------------------------------

    public function testCreateCommandIssuesAReaderKey(): void
    {
        command('pipeline:create portal-two --reader');
        $output = $this->getStreamFilterBuffer();

        preg_match('/(?<![0-9a-f])([0-9a-f]{64})(?![0-9a-f])/', $output, $m);
        $this->assertNotEmpty($m);
        $this->assertSame('reader', (new PipelineModel())->findByName('portal-two')['role']);

        $this->withHeaders(['X-API-Key' => $m[1]])->get('/api/v1/stats/objects')->assertStatus(200);
        $this->withHeaders(['X-API-Key' => $m[1]])->get('/api/v1/tasks')->assertStatus(403);
    }

    public function testCreateCommandWithoutTheOptionIssuesAPipelineKey(): void
    {
        command('pipeline:create observatory-z');

        $this->assertSame('pipeline', (new PipelineModel())->findByName('observatory-z')['role']);
    }

    public function testListCommandShowsTheRole(): void
    {
        command('pipeline:list');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Role', $output);
        $this->assertMatchesRegularExpression('/astronomy-portal\s*\|\s*reader/', $output);
    }
}
