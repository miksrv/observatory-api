<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Feature tests for:
 *   GET /api/v1/stats/objects
 *   GET /api/v1/stats/objects/{object}
 *   GET /api/v1/stats/nights
 *   GET /api/v1/frames (light, view=compact, total)
 *
 * @internal
 */
final class StatsTest extends DatabaseTestCase
{
    use FeatureTestTrait;

    private const API_KEY = 'your-secret-key-here';

    // -------------------------------------------------------------------------
    // Test lifecycle
    // -------------------------------------------------------------------------

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyAppTables();
    }

    private function emptyAppTables(): void
    {
        $db = \Config\Database::connect();
        $db->query('DELETE FROM anomalies');
        $db->query('DELETE FROM frame_sources');
        $db->query('DELETE FROM source_observations');
        $db->query('DELETE FROM sources');
        $db->query('DELETE FROM frames');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function authHeaders(): array
    {
        return ['X-API-Key' => self::API_KEY];
    }

    /**
     * Create a frame via API and return its ID.
     */
    private function createFrameViaApi(array $overrides = []): string
    {
        $payload = array_merge([
            'filename'     => 'test_frame_' . uniqid() . '.fits',
            'obs_time'     => '2024-03-15T22:01:34Z',
            'ra_center'    => 202.4696,
            'dec_center'   => 47.1952,
            'fov_deg'      => 1.25,
            'quality_flag' => 'OK',
            'observation'  => [
                'object'  => 'M51',
                'exptime' => 120.0,
                'filter'  => 'L',
                'airmass' => 1.23,
            ],
            'qc' => [
                'fwhm_median' => 3.2,
            ],
        ], $overrides);

        $result = $this->withHeaders($this->authHeaders())
            ->withBodyFormat('json')
            ->post('/api/v1/frames', $payload);

        $json = json_decode($result->getJSON(), true);
        return $json['id'];
    }

    // -------------------------------------------------------------------------
    // GET /api/v1/stats/objects — happy paths
    // -------------------------------------------------------------------------

    public function testStatsObjectsReturnsEmptyWhenNoData(): void
    {
        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects');

        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true);
        $this->assertArrayHasKey('data', $json);
        $this->assertSame([], $json['data']);
    }

    public function testStatsObjectsReturnsAggregatedData(): void
    {
        // Create 3 frames for M51 with different filters
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 120.0, 'filter' => 'L'],
        ]);
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 180.0, 'filter' => 'R'],
        ]);
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 180.0, 'filter' => 'L'],
        ]);

        // Create 1 frame for NGC 7000
        $this->createFrameViaApi([
            'observation' => ['object' => 'NGC 7000', 'exptime' => 300.0, 'filter' => 'Ha'],
        ]);

        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects');

        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true);
        
        $this->assertCount(2, $json['data']);

        // Find M51 stats
        $m51 = null;
        foreach ($json['data'] as $obj) {
            if ($obj['object'] === 'M51') {
                $m51 = $obj;
                break;
            }
        }

        $this->assertNotNull($m51);
        $this->assertSame(3, $m51['total_frames']);
        $this->assertEquals(480.0, $m51['total_exposure_sec']); // 120 + 180 + 180
        $this->assertContains('L', $m51['filters']);
        $this->assertContains('R', $m51['filters']);
    }

    public function testStatsObjectsFiltersByObjectName(): void
    {
        // Create frames for different objects
        $this->createFrameViaApi(['observation' => ['object' => 'M51', 'exptime' => 120.0, 'filter' => 'L']]);
        $this->createFrameViaApi(['observation' => ['object' => 'M31', 'exptime' => 120.0, 'filter' => 'L']]);
        $this->createFrameViaApi(['observation' => ['object' => 'NGC 7000', 'exptime' => 120.0, 'filter' => 'Ha']]);

        // Filter by "M" should return M51 and M31
        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects', ['object' => 'M']);

        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true);
        
        $this->assertCount(2, $json['data']);
        $objects = array_column($json['data'], 'object');
        $this->assertContains('M51', $objects);
        $this->assertContains('M31', $objects);
        $this->assertNotContains('NGC 7000', $objects);
    }

    // -------------------------------------------------------------------------
    // GET /api/v1/stats/objects/{object} — happy paths
    // -------------------------------------------------------------------------

    public function testStatsObjectDetailReturnsBreakdownByFilter(): void
    {
        // Create frames with different filters
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 120.0, 'filter' => 'L', 'airmass' => 1.2],
            'qc' => ['fwhm_median' => 2.8],
        ]);
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 180.0, 'filter' => 'L', 'airmass' => 1.3],
            'qc' => ['fwhm_median' => 3.0],
        ]);
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 300.0, 'filter' => 'Ha', 'airmass' => 1.5],
            'qc' => ['fwhm_median' => 3.5],
        ]);

        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects/M51');

        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true);

        $this->assertSame('M51', $json['object']);
        
        // Check summary
        $this->assertSame(3, $json['summary']['total_frames']);
        $this->assertEquals(600.0, $json['summary']['total_exposure_sec']); // 120 + 180 + 300

        // Check by_filter
        $this->assertCount(2, $json['by_filter']);

        // Find L filter stats
        $lFilter = null;
        foreach ($json['by_filter'] as $f) {
            if ($f['filter'] === 'L') {
                $lFilter = $f;
                break;
            }
        }

        $this->assertNotNull($lFilter);
        $this->assertSame(2, $lFilter['frame_count']);
        $this->assertEquals(300.0, $lFilter['total_exposure_sec']); // 120 + 180
        $this->assertEqualsWithDelta(2.9, $lFilter['avg_fwhm'], 0.01); // (2.8 + 3.0) / 2
        $this->assertEqualsWithDelta(1.25, $lFilter['avg_airmass'], 0.01); // (1.2 + 1.3) / 2
    }

    public function testStatsObjectDetailReturns404ForUnknownObject(): void
    {
        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects/UNKNOWN_OBJECT');

        $result->assertStatus(404);
        $json = json_decode($result->getJSON(), true);
        $this->assertArrayHasKey('error', $json);
    }

    public function testStatsObjectDetailHandlesUrlEncodedNames(): void
    {
        // Create frame with space in name
        $this->createFrameViaApi([
            'observation' => ['object' => 'NGC 7000', 'exptime' => 300.0, 'filter' => 'Ha'],
        ]);

        // URL encoded: "NGC 7000" -> "NGC%207000"
        $result = $this->withHeaders($this->authHeaders())
            ->get('/api/v1/stats/objects/NGC%207000');

        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true);
        $this->assertSame('NGC 7000', $json['object']);
    }

    // -------------------------------------------------------------------------
    // Error paths
    // -------------------------------------------------------------------------

    public function testStatsObjectsNoApiKeyReturns401(): void
    {
        $result = $this->get('/api/v1/stats/objects');
        $result->assertStatus(401);
    }

    public function testStatsObjectDetailNoApiKeyReturns401(): void
    {
        $result = $this->get('/api/v1/stats/objects/M51');
        $result->assertStatus(401);
    }

    // -------------------------------------------------------------------------
    // Aggregated from frames on request (no object_stats since 1.7.0)
    // -------------------------------------------------------------------------

    public function testRegisteredFramesShowUpInStats(): void
    {
        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 120.0, 'filter' => 'L'],
        ]);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->getJSON(), true);
        $this->assertSame(1, $json['summary']['total_frames']);

        $this->createFrameViaApi([
            'observation' => ['object' => 'M51', 'exptime' => 180.0, 'filter' => 'L'],
        ]);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->getJSON(), true);
        $this->assertSame(2, $json['summary']['total_frames']);
        $this->assertEquals(300.0, $json['summary']['total_exposure_sec']);
    }

    public function testFrameWithoutObjectDoesNotCreateStats(): void
    {
        $result = $this->withHeaders($this->authHeaders())
            ->withBodyFormat('json')
            ->post('/api/v1/frames', [
                'filename'     => 'test_frame.fits',
                'obs_time'     => '2024-03-15T22:01:34Z',
                'ra_center'    => 202.4696,
                'dec_center'   => 47.1952,
                'fov_deg'      => 1.25,
                'quality_flag' => 'OK',
            ]);

        $result->assertStatus(201);

        $statsJson = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects')->getJSON(), true);
        $this->assertSame([], $statsJson['data']);
    }

    public function testDeletedFrameLeavesTheStats(): void
    {
        $keep = $this->insertFrame(['object' => 'M51', 'exptime' => 60.0]);
        $gone = $this->insertFrame(['object' => 'M51', 'exptime' => 90.0]);

        \Config\Database::connect()->table('frames')->where('id', $gone)->delete();

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->getJSON(), true);
        $this->assertSame(1, $json['summary']['total_frames']);
        $this->assertEquals(60.0, $json['summary']['total_exposure_sec']);
        $this->assertNotSame('', $keep);
    }

    public function testFrameMovedToAnotherObjectMovesItsStats(): void
    {
        $id = $this->insertFrame(['object' => 'M51']);
        \Config\Database::connect()->table('frames')->where('id', $id)->update(['object' => 'M101']);

        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->assertStatus(404);
        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M101')->assertStatus(200);
    }

    public function testOnlyLightFramesCount(): void
    {
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Light', 'exptime' => 100.0]);
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'LIGHT', 'exptime' => 100.0]);
        $this->insertFrame(['object' => 'M51', 'frame_type' => null, 'exptime' => 100.0]);
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Dark', 'exptime' => 100.0]);
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Flat', 'exptime' => 1.0]);
        $this->insertFrame(['object' => '', 'frame_type' => 'Light', 'exptime' => 100.0]);
        $this->insertFrame(['object' => 'Darks', 'frame_type' => 'Dark', 'exptime' => 100.0]);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects')->getJSON(), true);

        $this->assertSame(['M51'], array_column($json['data'], 'object'));
        $this->assertSame(3, $json['data'][0]['total_frames']);
        $this->assertEquals(300.0, $json['data'][0]['total_exposure_sec']);

        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/Darks')->assertStatus(404);
    }

    public function testObjectsListCarriesNightsAndTheFilterBreakdown(): void
    {
        // Observatory at +05:00: a night runs from 07:00 UTC to 07:00 UTC next day.
        $this->insertFrame(['object' => 'M51', 'filter' => 'R', 'exptime' => 60.0, 'obs_time' => '2024-03-15 18:00:00']);
        // After local midnight (02:00 local on the 16th) — still the night of the 15th.
        $this->insertFrame(['object' => 'M51', 'filter' => 'L', 'exptime' => 120.0, 'obs_time' => '2024-03-15 21:00:00']);
        // 06:59 UTC = 11:59 local on the 16th — still the night of the 15th.
        $this->insertFrame(['object' => 'M51', 'filter' => null, 'exptime' => 30.0, 'obs_time' => '2024-03-16 06:59:00']);
        // 07:00 UTC = local noon on the 16th — the night of the 16th.
        $this->insertFrame(['object' => 'M51', 'filter' => 'L', 'exptime' => 120.0, 'obs_time' => '2024-03-16 19:00:00']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects?tz=%2B05:00')->getJSON(), true);
        $m51  = $json['data'][0];

        $this->assertSame('M51', $m51['object']);
        $this->assertSame(4, $m51['total_frames']);
        $this->assertEquals(330.0, $m51['total_exposure_sec']);
        $this->assertEquals(0.09, $m51['total_exposure_hours']);
        $this->assertSame(2, $m51['nights']);
        $this->assertSame('2024-03-15', $m51['first_night']);
        $this->assertSame('2024-03-16', $m51['last_night']);
        $this->assertSame('2024-03-15T18:00:00Z', $m51['first_obs_time']);
        $this->assertSame('2024-03-16T19:00:00Z', $m51['last_obs_time']);
        $this->assertSame(['L', 'R', '(unfiltered)'], $m51['filters']);
        $this->assertEquals([
            ['filter' => 'L', 'frame_count' => 2, 'total_exposure_sec' => 240.0],
            ['filter' => 'R', 'frame_count' => 1, 'total_exposure_sec' => 60.0],
            ['filter' => null, 'frame_count' => 1, 'total_exposure_sec' => 30.0],
        ], $m51['by_filter']);

        // UTC noon cuts too: 2024-03-15 18:00 / 21:00 and 2024-03-16 06:59 → the 15th, 19:00 → the 16th.
        $utc = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects')->getJSON(), true)['data'][0];
        $this->assertSame(2, $utc['nights']);

        // At -05:00 the 06:59 UTC frame (01:59 local on the 16th) still belongs to the 15th, and
        // 18:00 UTC (13:00 local on the 15th) too.
        $west = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects?tz=-05:00')->getJSON(), true)['data'][0];
        $this->assertSame('2024-03-15', $west['first_night']);
    }

    public function testUnencodedPlusInTzIsAccepted(): void
    {
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-16 06:59:00']);

        // A literal "+" in a query string arrives as a space
        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects?tz=+05:00')->getJSON(), true);
        $this->assertSame('2024-03-15', $json['data'][0]['first_night']);
    }

    public function testBadTzIs400(): void
    {
        foreach (['5', '+5:00', '+05:60', '+15:00', 'UTC'] as $tz) {
            $this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects', ['tz' => $tz])->assertStatus(400);
            $this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights', ['tz' => $tz])->assertStatus(400);
            $this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51', ['tz' => $tz])->assertStatus(400);
        }
    }

    public function testObjectDetailCarriesNightsAndOptics(): void
    {
        $setup = ['focal_length_mm' => 1000, 'aperture_mm' => 250, 'width_px' => 4656, 'height_px' => 3520, 'binning_x' => 1, 'fov_deg' => 1.0];
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 18:00:00'] + $setup);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 19:00:00'] + $setup);
        // A second, rarer setup and a frame without optics
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-20 19:00:00', 'focal_length_mm' => 500, 'aperture_mm' => 100, 'width_px' => 1000, 'height_px' => 800, 'binning_x' => 2, 'fov_deg' => 2.0]);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-21 19:00:00']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51?tz=%2B05:00')->getJSON(), true);

        $this->assertSame(4, $json['summary']['total_frames']);
        $this->assertSame(3, $json['summary']['nights']);
        $this->assertSame('2024-03-15', $json['summary']['first_night']);
        $this->assertSame('2024-03-21', $json['summary']['last_night']);

        // 1° × 3600 / 4656 px = 0.77"/px; × 1000 mm / 206.265 = 3.75 µm
        $this->assertSame([
            'focal_length_mm' => 1000,
            'aperture_mm'     => 250,
            'width_px'        => 4656,
            'height_px'       => 3520,
            'binning'         => 1,
            'scale_arcsec_px' => 0.77,
            'pixel_size_um'   => 3.75,
            'frames'          => 2,
        ], $json['optics']);
    }

    public function testObjectDetailCarriesThePositionOfTheLatestLightFrame(): void
    {
        $this->insertFrame(['object' => 'C/2023 A3', 'obs_time' => '2024-10-14 15:00:00', 'ra_center' => 220.123456789, 'dec_center' => -2.5]);
        $this->insertFrame(['object' => 'C/2023 A3', 'obs_time' => '2024-10-20 15:00:00', 'ra_center' => 255.5, 'dec_center' => 4.25]);
        // A later dark with the object's name is not where it was
        $this->insertFrame(['object' => 'C/2023 A3', 'obs_time' => '2024-10-21 15:00:00', 'ra_center' => 1.0, 'dec_center' => 1.0, 'frame_type' => 'Dark']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=' . rawurlencode('C/2023 A3'))->getJSON(), true);

        $this->assertSame(['ra' => 255.5, 'dec' => 4.25, 'obs_time' => '2024-10-20T15:00:00Z'], $json['position']);
    }

    public function testObjectDetailWithoutFocalLengthHasNoOptics(): void
    {
        $this->insertFrame(['object' => 'M51']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->getJSON(), true);
        $this->assertNull($json['optics']);
    }

    public function testObjectDetailUnfilteredLast(): void
    {
        $this->insertFrame(['object' => 'M51', 'filter' => null]);
        $this->insertFrame(['object' => 'M51', 'filter' => 'R']);
        $this->insertFrame(['object' => 'M51', 'filter' => 'B']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/M51')->getJSON(), true);
        $this->assertSame(['B', 'R', null], array_column($json['by_filter'], 'filter'));
    }

    // -------------------------------------------------------------------------
    // GET /api/v1/stats/nights
    // -------------------------------------------------------------------------

    public function testNightsGroupsObjectsPerNightNewestFirst(): void
    {
        $this->insertFrame(['object' => 'M51', 'exptime' => 60.0, 'obs_time' => '2024-03-15 18:00:00']);
        $this->insertFrame(['object' => 'M51', 'exptime' => 60.0, 'obs_time' => '2024-03-15 23:00:00']);
        $this->insertFrame(['object' => 'M101', 'exptime' => 120.0, 'obs_time' => '2024-03-16 02:00:00']);
        $this->insertFrame(['object' => 'M51', 'exptime' => 30.0, 'obs_time' => '2024-03-16 18:00:00']);
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Dark', 'exptime' => 300.0, 'obs_time' => '2024-03-16 18:00:00']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:00')->getJSON(), true);

        $this->assertEquals([
            [
                'night' => '2024-03-16', 'total_frames' => 1, 'total_exposure_sec' => 30.0,
                'objects' => [['object' => 'M51', 'frame_count' => 1, 'total_exposure_sec' => 30.0]],
            ],
            [
                'night' => '2024-03-15', 'total_frames' => 3, 'total_exposure_sec' => 240.0,
                'objects' => [
                    ['object' => 'M101', 'frame_count' => 1, 'total_exposure_sec' => 120.0],
                    ['object' => 'M51', 'frame_count' => 2, 'total_exposure_sec' => 120.0],
                ],
            ],
        ], $json['data']);
    }

    public function testNightsFromToAreInclusiveNights(): void
    {
        // Night of the 14th ends at 07:00 UTC on the 15th (+05:00)
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 06:59:59']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 07:00:00']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-16 06:59:59']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-16 07:00:00']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:00&from=2024-03-15&to=2024-03-15')->getJSON(), true);
        $this->assertSame(['2024-03-15'], array_column($json['data'], 'night'));
        $this->assertSame(2, $json['data'][0]['total_frames']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:00&from=2024-03-15')->getJSON(), true);
        $this->assertSame(['2024-03-16', '2024-03-15'], array_column($json['data'], 'night'));

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:00&to=2024-03-14')->getJSON(), true);
        $this->assertSame(['2024-03-14'], array_column($json['data'], 'night'));
    }

    public function testNightsBadDatesAre400(): void
    {
        foreach (['from=2024-13-01', 'to=2024-02-30', 'from=yesterday', 'to=2024-3-1'] as $query) {
            $this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?' . $query)->assertStatus(400);
        }
    }

    public function testNightsEmpty(): void
    {
        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights')->getJSON(), true);
        $this->assertSame(['data' => []], $json);
    }

    // -------------------------------------------------------------------------
    // GET /api/v1/frames — light, view=compact, total
    // -------------------------------------------------------------------------

    public function testFramesLightCompactAndTotal(): void
    {
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Light', 'obs_time' => '2024-03-15 18:00:00', 'gain' => 100, 'offset' => 50, 'sensor_temp' => -10.0, 'exptime' => 120.0, 'filter' => 'L']);
        $this->insertFrame(['object' => 'M51', 'frame_type' => null, 'obs_time' => '2024-03-15 19:00:00']);
        $this->insertFrame(['object' => 'M51', 'frame_type' => 'Dark', 'obs_time' => '2024-03-15 20:00:00']);
        $this->insertFrame(['object' => 'M101', 'obs_time' => '2024-03-15 21:00:00']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/frames?object=M51&light=1&view=compact&limit=1')->getJSON(), true);

        $this->assertSame(2, $json['total']);
        $this->assertCount(1, $json['data']);
        $frame = $json['data'][0];
        $this->assertSame(['id', 'filename', 'obs_time', 'object', 'filter', 'frame_type', 'exptime', 'gain', 'offset', 'sensor_temp'], array_keys($frame));
        $this->assertSame('2024-03-15T18:00:00Z', $frame['obs_time']);
        $this->assertSame('L', $frame['filter']);
        $this->assertEquals(120.0, $frame['exptime']);
        $this->assertSame(100, $frame['gain']);
        $this->assertSame(50, $frame['offset']);
        $this->assertEquals(-10.0, $frame['sensor_temp']);

        $page2 = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/frames?object=M51&light=1&view=compact&limit=1&offset=1')->getJSON(), true);
        $this->assertSame(2, $page2['total']);
        $this->assertSame('2024-03-15T19:00:00Z', $page2['data'][0]['obs_time']);

        // Without light=1 every frame counts, full shape
        $all = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/frames?object=M51')->getJSON(), true);
        $this->assertSame(3, $all['total']);
        $this->assertArrayHasKey('ra_center', $all['data'][0]);
    }

    public function testFramesBadViewIs400(): void
    {
        $this->withHeaders($this->authHeaders())->get('/api/v1/frames?view=full')->assertStatus(400);
    }

    // -------------------------------------------------------------------------
    // The light-frame rule
    // -------------------------------------------------------------------------

    public function testLightFrameRule(): void
    {
        foreach (['Light', 'LIGHT', 'light', ' Light ', '', '   ', null, 'Light Frame', 'LIGHT FRAME'] as $i => $type) {
            $this->insertFrame(['object' => 'M51', 'frame_type' => $type, 'obs_time' => sprintf('2024-03-15 20:%02d:00', $i)]);
        }
        foreach (['Dark', 'Flat', 'Bias', 'Dark Frame', 'Lights'] as $type) {
            $this->insertFrame(['object' => 'M51', 'frame_type' => $type]);
        }
        $this->insertFrame(['object' => '   ', 'frame_type' => 'Light']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects')->getJSON(), true);
        $this->assertSame(['M51'], array_column($json['data'], 'object'));
        $this->assertSame(9, $json['data'][0]['total_frames']);

        $frames = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/frames?light=1')->getJSON(), true);
        $this->assertSame(9, $frames['total']);
    }

    // -------------------------------------------------------------------------
    // Spellings of one object
    // -------------------------------------------------------------------------

    public function testCaseAndTrailingSpaceVariantsAreOneObject(): void
    {
        $this->insertFrame(['object' => 'M51', 'filter' => 'L', 'obs_time' => '2024-03-15 20:00:00']);
        $this->insertFrame(['object' => 'M51', 'filter' => 'R', 'obs_time' => '2024-03-15 21:00:00']);
        $this->insertFrame(['object' => 'm51 ', 'filter' => 'L', 'obs_time' => '2024-03-20 20:00:00']);
        $this->insertFrame(['object' => 'M51 ', 'filter' => null, 'obs_time' => '2024-03-21 20:00:00']);

        $list = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects?tz=%2B05:00')->getJSON(), true)['data'];
        $this->assertCount(1, $list);
        $this->assertSame('M51', $list[0]['object']);
        $this->assertSame(4, $list[0]['total_frames']);
        $this->assertSame(3, $list[0]['nights']);
        $this->assertSame('2024-03-21', $list[0]['last_night']);
        $this->assertSame(['L', 'R', '(unfiltered)'], $list[0]['filters']);
        $this->assertSame(2, $list[0]['by_filter'][0]['frame_count']);

        // Any spelling finds it; the answer names the stored spelling with the most frames
        foreach (['/api/v1/stats/objects/m51', '/api/v1/stats/object?name=m51', '/api/v1/stats/object?name=%20M51%20'] as $path) {
            $detail = json_decode($this->withHeaders($this->authHeaders())->get($path)->getJSON(), true);
            $this->assertSame('M51', $detail['object'], $path);
            $this->assertSame(4, $detail['summary']['total_frames'], $path);
            $this->assertSame(3, $detail['summary']['nights'], $path);
        }

        $nights = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:00')->getJSON(), true)['data'];
        $this->assertSame(['M51'], array_unique(array_merge(...array_map(static fn ($n) => array_column($n['objects'], 'object'), $nights))));
    }

    // -------------------------------------------------------------------------
    // GET /api/v1/stats/object?name=
    // -------------------------------------------------------------------------

    public function testObjectByNameTakesNamesAPathCannot(): void
    {
        foreach (['C/2023 A3', 'Haumea_(2003_EL61)', 'NGC 1+2,3', '100%'] as $name) {
            $this->insertFrame(['object' => $name]);

            $result = $this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=' . rawurlencode($name));
            $result->assertStatus(200);
            $this->assertSame($name, json_decode($result->getJSON(), true)['object'], $name);
        }
    }

    public function testObjectByNameMatchesThePathForm(): void
    {
        $this->insertFrame(['object' => 'NGC 7000', 'filter' => 'Ha', 'qc_fwhm_median' => 3.0, 'airmass' => 1.2, 'focal_length_mm' => 1000, 'width_px' => 100, 'height_px' => 80]);

        $path  = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/objects/NGC%207000?tz=%2B05:00')->getJSON(), true);
        $query = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=NGC%207000&tz=%2B05:00')->getJSON(), true);
        $this->assertSame($path, $query);
    }

    public function testObjectByNameErrors(): void
    {
        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/object')->assertStatus(400);
        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=%20')->assertStatus(400);
        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=NOPE')->assertStatus(404);
        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=M51&tz=5')->assertStatus(400);
    }

    public function testQueryFormDecodesTheNameOnce(): void
    {
        // "%2541" is "%41" once decoded — a second decode would turn it into "A". The path form can't
        // promise this: the framework itself decodes a path twice (SiteURIFactory, then Router).
        $this->insertFrame(['object' => 'X%41']);
        $this->insertFrame(['object' => 'XA']);

        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=X%2541')->getJSON(), true);
        $this->assertSame('X%41', $json['object']);
    }

    // -------------------------------------------------------------------------
    // Night boundaries
    // -------------------------------------------------------------------------

    public function testNegativeOffsetNightBoundary(): void
    {
        // -05:00: local noon of 2024-03-15 is 17:00:00 UTC
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 16:59:59']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 17:00:00']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-16 16:59:59']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-16 17:00:00']);

        $all = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=-05:00')->getJSON(), true)['data'];
        $this->assertSame(['2024-03-16' => 1, '2024-03-15' => 2, '2024-03-14' => 1], array_column($all, 'total_frames', 'night'));

        $one = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=-05:00&from=2024-03-15&to=2024-03-15')->getJSON(), true)['data'];
        $this->assertSame(['2024-03-15' => 2], array_column($one, 'total_frames', 'night'));

        $detail = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/object?name=M51&tz=-05:00')->getJSON(), true);
        $this->assertSame(['2024-03-14', '2024-03-16', 3], [$detail['summary']['first_night'], $detail['summary']['last_night'], $detail['summary']['nights']]);
    }

    public function testHalfHourOffsetNightBoundary(): void
    {
        // +05:30: local noon of 2024-03-15 is 06:30:00 UTC
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 06:29:59']);
        $this->insertFrame(['object' => 'M51', 'obs_time' => '2024-03-15 06:30:00']);

        $all = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:30')->getJSON(), true)['data'];
        $this->assertSame(['2024-03-15' => 1, '2024-03-14' => 1], array_column($all, 'total_frames', 'night'));

        $one = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?tz=%2B05:30&from=2024-03-15&to=2024-03-15')->getJSON(), true)['data'];
        $this->assertSame(['2024-03-15' => 1], array_column($one, 'total_frames', 'night'));
    }

    public function testFarFutureBounds(): void
    {
        $this->insertFrame(['object' => 'M51']);

        $this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?to=9999-12-31')->assertStatus(400);
        $json = json_decode($this->withHeaders($this->authHeaders())->get('/api/v1/stats/nights?to=9998-12-31')->getJSON(), true);
        $this->assertCount(1, $json['data']);
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /** Insert a frame row directly (exact obs_time / frame_type / optics control). */
    private function insertFrame(array $fields): string
    {
        $id = uniqid('', true);
        \Config\Database::connect()->table('frames')->insert(array_merge([
            'id'           => $id,
            'filename'     => 'stats_' . uniqid('', true) . '.fits',
            'obs_time'     => '2024-03-15 20:00:00',
            'ra_center'    => 202.47,
            'dec_center'   => 47.19,
            'fov_deg'      => 1.25,
            'quality_flag' => 'OK',
            'object'       => 'M51',
            'filter'       => 'L',
            'frame_type'   => 'Light',
            'exptime'      => 60.0,
        ], $fields));

        return $id;
    }
}
