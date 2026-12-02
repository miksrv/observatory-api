<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Observation statistics aggregated straight from `frames` (`GET /stats/*`), replacing the
 * incrementally kept `object_stats` table that drifted whenever a frame was deleted or re-registered
 * under another object or filter.
 *
 * Light frames only (LIGHT_CONDITION): a frame with an object whose `frame_type` is empty, `Light`
 * or `Light Frame` (any case, spaces around ignored — Ekos writes `Light Frame` when the pipeline's
 * normalisation is off); every quality flag counts. A frame belongs to an observing night named
 * after the local evening it started on — the night runs from local noon to the next local noon of
 * the `tz` offset the caller gives (the observatory's, not the server's), so frames shot after
 * midnight stay with their night.
 *
 * One object, one entry: `frames.object` is compared case-insensitively with trailing spaces ignored
 * by MariaDB (`utf8mb4_general_ci`), so `M51`, `m51` and `M51 ` are one object to SQL. Every query
 * here groups by the exact stored bytes (`BINARY object`) and PHP folds the spellings with
 * objectKey(); the entry is named after the spelling with the most frames (a tie: the first in byte
 * order) — one name for its totals, filters and nights alike.
 *
 * Every query reads the light frames of the whole table (objects(), nights() without bounds) or of
 * one object (object(), over the `(object, obs_time)` index): fine at the archive's size, with the
 * portal caching the answers for a day.
 */
class FrameStats
{
    /** SQL condition for a light frame of a named object. */
    public const LIGHT_CONDITION = "frames.object IS NOT NULL AND TRIM(frames.object) <> ''"
        . " AND (frames.frame_type IS NULL OR TRIM(frames.frame_type) = '' OR LOWER(TRIM(frames.frame_type)) IN ('light', 'light frame'))";

    private BaseConnection $db;

    /** Offset of the caller's local time from UTC, minutes. */
    private int $offsetMinutes;

    /**
     * @param int $offsetMinutes The local time's offset from UTC in minutes (`+05:00` → 300), see parseTz().
     */
    public function __construct(int $offsetMinutes = 0, ?BaseConnection $db = null)
    {
        $this->offsetMinutes = $offsetMinutes;
        $this->db            = $db ?? db_connect();
    }

    /**
     * `±HH:MM` → minutes east of UTC, or null when malformed. An empty value is UTC. A leading
     * space is read as `+`: an unencoded `+` in a query string arrives as a space.
     */
    public static function parseTz(?string $tz): ?int
    {
        if ($tz === null || $tz === '') {
            return 0;
        }

        if (preg_match('/^([+\- ])(\d{2}):(\d{2})$/', $tz, $m) !== 1) {
            return null;
        }

        $hours   = (int) $m[2];
        $minutes = (int) $m[3];

        if ($hours > 14 || $minutes > 59 || ($hours === 14 && $minutes > 0)) {
            return null;
        }

        $total = $hours * 60 + $minutes;

        return $m[1] === '-' ? -$total : $total;
    }

    /**
     * True for a real calendar date written `YYYY-MM-DD` in the years 1000–9998 (the day after the
     * last night must still be a DATETIME).
     */
    public static function isNightDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        $year = (int) $m[1];

        return $year >= 1000 && $year <= 9998 && checkdate((int) $m[2], (int) $m[3], $year);
    }

    /** The key every spelling of one object shares: trimmed and lower-cased. */
    public static function objectKey(string $object): string
    {
        return mb_strtolower(trim($object));
    }

    /**
     * Every object with light frames: totals, nights and the per-filter breakdown — one query.
     *
     * @param string|null $objectLike Optional partial match on the object name.
     * @return list<array<string, mixed>> Sorted by object.
     */
    public function objects(?string $objectLike = null): array
    {
        $night   = $this->nightExpression();
        $builder = $this->light()
            ->select("MIN(object) AS object, filter, {$night} AS night, COUNT(*) AS frame_count, SUM(exptime) AS exposure, MIN(obs_time) AS first_obs, MAX(obs_time) AS last_obs", false)
            ->groupBy("BINARY object, filter, {$night}", false);
        if ($objectLike !== null && $objectLike !== '') {
            $builder->like('object', $objectLike);
        }

        $groups = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $groups[self::objectKey($row['object'])][] = $row;
        }

        $result = [];
        foreach ($groups as $rows) {
            $entry   = $this->aggregate($rows);
            $summary = $entry['summary'];

            $result[] = [
                'object'               => $entry['object'],
                'total_frames'         => $summary['total_frames'],
                'total_exposure_sec'   => $summary['total_exposure_sec'],
                'total_exposure_hours' => $summary['total_exposure_hours'],
                'filters'              => array_map(static fn (array $f) => $f['filter'] ?? '(unfiltered)', $entry['filters']),
                'nights'               => $summary['nights'],
                'first_obs_time'       => $summary['first_obs_time'],
                'last_obs_time'        => $summary['last_obs_time'],
                'first_night'          => $summary['first_night'],
                'last_night'           => $summary['last_night'],
                'by_filter'            => array_map(static fn (array $f) => [
                    'filter'             => $f['filter'],
                    'frame_count'        => $f['frame_count'],
                    'total_exposure_sec' => self::seconds($f['exposure']),
                ], $entry['filters']),
            ];
        }

        usort($result, static fn (array $a, array $b) => strcmp($a['object'], $b['object']));

        return $result;
    }

    /**
     * One object — every stored spelling of `$object`: any case, spaces around ignored — with its
     * summary, per-filter breakdown with FWHM/airmass, the optical train most of its frames share and
     * the centre of its latest frame.
     * `object` is the representative stored spelling, not the requested one. Null when it has no
     * light frames.
     *
     * @return array<string, mixed>|null
     */
    public function object(string $object): ?array
    {
        $key = self::objectKey($object);
        if ($key === '') {
            return null;
        }

        $night = $this->nightExpression();
        $rows  = $this->light()
            ->select(
                "MIN(object) AS object, filter, {$night} AS night, COUNT(*) AS frame_count, SUM(exptime) AS exposure,"
                . ' MIN(obs_time) AS first_obs, MAX(obs_time) AS last_obs,'
                . ' SUM(qc_fwhm_median) AS fwhm_sum, COUNT(qc_fwhm_median) AS fwhm_n, SUM(airmass) AS airmass_sum, COUNT(airmass) AS airmass_n',
                false
            )
            // The collation matches any case and trailing spaces, over the (object, obs_time) index
            ->where('object', trim($object))
            ->groupBy("BINARY object, filter, {$night}", false)
            ->get()->getResultArray();

        $rows = array_values(array_filter($rows, static fn (array $r) => self::objectKey($r['object']) === $key));
        if ($rows === []) {
            return null;
        }

        $entry     = $this->aggregate($rows);
        $spellings = array_values(array_unique(array_column($rows, 'object')));

        return [
            'object'    => $entry['object'],
            'summary'   => $entry['summary'],
            'by_filter' => array_map(static fn (array $f) => [
                'filter'             => $f['filter'],
                'frame_count'        => $f['frame_count'],
                'total_exposure_sec' => self::seconds($f['exposure']),
                'avg_fwhm'           => $f['fwhm_n'] > 0 ? round($f['fwhm_sum'] / $f['fwhm_n'], 2) : null,
                'avg_airmass'        => $f['airmass_n'] > 0 ? round($f['airmass_sum'] / $f['airmass_n'], 2) : null,
                'first_obs_time'     => self::iso($f['first_obs']),
                'last_obs_time'      => self::iso($f['last_obs']),
            ], $entry['filters']),
            'optics'    => $this->optics($spellings),
            'position'  => $this->position($spellings),
        ];
    }

    /**
     * Where the object was shot last: the centre of its latest light frame, degrees (J2000). For a
     * comet or a minor planet — which no catalogue has a fixed position of — this is the only one.
     *
     * @param list<string> $spellings The object's stored spellings.
     * @return array{ra: float, dec: float, obs_time: ?string}|null
     */
    private function position(array $spellings): ?array
    {
        $row = $this->light()
            ->select('ra_center, dec_center, obs_time')
            ->whereIn('object', $spellings)
            ->orderBy('obs_time', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()->getRowArray();

        if ($row === null || $row['ra_center'] === null || $row['dec_center'] === null) {
            return null;
        }

        return [
            'ra'       => round((float) $row['ra_center'], 6),
            'dec'      => round((float) $row['dec_center'], 6),
            'obs_time' => self::iso($row['obs_time']),
        ];
    }

    /**
     * The optical train most of an object's light frames were shot with — the (focal length,
     * aperture, size, binning) group with the most frames that have a focal length; ties go to the
     * setup used last. The plate scale comes from the solved field of view (`fov_deg` is the long
     * axis), the binned pixel size from the scale and the focal length.
     *
     * @param list<string> $spellings The object's stored spellings.
     * @return array{focal_length_mm: ?int, aperture_mm: ?int, width_px: ?int, height_px: ?int, binning: ?int, scale_arcsec_px: ?float, pixel_size_um: ?float, frames: int}|null
     */
    private function optics(array $spellings): ?array
    {
        $row = $this->light()
            ->select('focal_length_mm, aperture_mm, width_px, height_px, binning_x, COUNT(*) AS frame_count, AVG(fov_deg) AS fov, MAX(obs_time) AS last_obs')
            ->whereIn('object', $spellings)
            ->where('focal_length_mm IS NOT NULL')
            ->groupBy(['focal_length_mm', 'aperture_mm', 'width_px', 'height_px', 'binning_x'])
            ->orderBy('frame_count', 'DESC')
            ->orderBy('last_obs', 'DESC')
            ->limit(1)
            ->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        $focal  = (int) $row['focal_length_mm'];
        $width  = $row['width_px'] !== null ? (int) $row['width_px'] : null;
        $height = $row['height_px'] !== null ? (int) $row['height_px'] : null;
        $fov    = $row['fov'] !== null ? (float) $row['fov'] : null;
        $long   = max($width ?? 0, $height ?? 0);

        $scale = $fov !== null && $fov > 0 && $long > 0 ? $fov * 3600 / $long : null;
        $pixel = $scale !== null && $focal > 0 ? $scale * $focal / 206.265 : null;

        return [
            'focal_length_mm' => $focal,
            'aperture_mm'     => $row['aperture_mm'] !== null ? (int) $row['aperture_mm'] : null,
            'width_px'        => $width,
            'height_px'       => $height,
            'binning'         => $row['binning_x'] !== null ? (int) $row['binning_x'] : null,
            'scale_arcsec_px' => $scale !== null ? round($scale, 2) : null,
            'pixel_size_um'   => $pixel !== null ? round($pixel, 2) : null,
            'frames'          => (int) $row['frame_count'],
        ];
    }

    /**
     * Observing nights with light frames, newest first: totals and the objects shot, each object
     * named after its spelling with the most frames over the requested nights.
     *
     * @param string|null $from First night, `YYYY-MM-DD` (inclusive), checked by isNightDate().
     * @param string|null $to   Last night, `YYYY-MM-DD` (inclusive), checked by isNightDate().
     * @return list<array{night: string, total_frames: int, total_exposure_sec: float, objects: list<array{object: string, frame_count: int, total_exposure_sec: float}>}>
     */
    public function nights(?string $from = null, ?string $to = null): array
    {
        $night   = $this->nightExpression();
        $builder = $this->light()
            ->select("{$night} AS night, MIN(object) AS object, COUNT(*) AS frame_count, SUM(exptime) AS exposure", false)
            ->groupBy("{$night}, BINARY object", false);

        // A night's frames lie in [its local noon, the next local noon): bound obs_time itself so the
        // obs_time index does the work
        if ($from !== null) {
            $builder->where('obs_time >=', $this->nightStartUtc($from, 0));
        }
        if ($to !== null) {
            $builder->where('obs_time <', $this->nightStartUtc($to, 1));
        }

        $rows = $builder->get()->getResultArray();

        // One name per object over the whole answer
        $spellings = [];
        foreach ($rows as $row) {
            $key = self::objectKey($row['object']);
            $spellings[$key][$row['object']] = ($spellings[$key][$row['object']] ?? 0) + (int) $row['frame_count'];
        }
        $names = array_map([self::class, 'pickSpelling'], $spellings);

        $nights = [];
        foreach ($rows as $row) {
            $date = (string) $row['night'];
            $key  = self::objectKey($row['object']);
            $nights[$date] ??= ['night' => $date, 'total_frames' => 0, 'exposure' => 0.0, 'objects' => []];
            $nights[$date]['total_frames'] += (int) $row['frame_count'];
            $nights[$date]['exposure']     += (float) $row['exposure'];
            $nights[$date]['objects'][$key] ??= ['object' => $names[$key], 'frame_count' => 0, 'exposure' => 0.0];
            $nights[$date]['objects'][$key]['frame_count'] += (int) $row['frame_count'];
            $nights[$date]['objects'][$key]['exposure']    += (float) $row['exposure'];
        }

        krsort($nights, SORT_STRING);

        $result = [];
        foreach ($nights as $entry) {
            $objects = array_map(static fn (array $o) => [
                'object'             => $o['object'],
                'frame_count'        => $o['frame_count'],
                'total_exposure_sec' => self::seconds($o['exposure']),
            ], array_values($entry['objects']));
            usort($objects, static fn (array $a, array $b) => strcmp($a['object'], $b['object']));

            $result[] = [
                'night'              => $entry['night'],
                'total_frames'       => $entry['total_frames'],
                'total_exposure_sec' => self::seconds($entry['exposure']),
                'objects'            => $objects,
            ];
        }

        return $result;
    }

    /** A fresh builder on `frames` limited to light frames. */
    private function light(): BaseBuilder
    {
        return $this->db->table('frames')->where(self::LIGHT_CONDITION, null, false);
    }

    /** SQL date of the night a frame belongs to: local time moved back 12 h, so noon starts the day. */
    private function nightExpression(): string
    {
        $shift = $this->offsetMinutes - 12 * 60;

        return "DATE(DATE_ADD(frames.obs_time, INTERVAL {$shift} MINUTE))";
    }

    /** UTC `Y-m-d H:i:s` of the local noon that starts night `$night` + `$plusDays`. */
    private function nightStartUtc(string $night, int $plusDays): string
    {
        return (new DateTimeImmutable($night . ' 12:00:00', new DateTimeZone('UTC')))
            ->modify(sprintf('%+d days', $plusDays))
            ->modify(sprintf('%+d minutes', -$this->offsetMinutes))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Folds the rows of one object (grouped by exact spelling, filter and night) into its name,
     * summary and per-filter totals.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{object: string, summary: array<string, mixed>, filters: list<array<string, mixed>>}
     */
    private function aggregate(array $rows): array
    {
        $spellings = [];
        $filters   = [];
        $nights    = [];
        $frames    = 0;
        $exposure  = 0.0;
        $first     = null;
        $last      = null;

        foreach ($rows as $row) {
            $count = (int) $row['frame_count'];
            $spellings[$row['object']] = ($spellings[$row['object']] ?? 0) + $count;
            $nights[(string) $row['night']] = true;
            $frames   += $count;
            $exposure += (float) $row['exposure'];
            $first     = self::earlier($first, $row['first_obs']);
            $last      = self::later($last, $row['last_obs']);

            $fkey = $row['filter'] ?? "\0null";
            $filters[$fkey] ??= [
                'filter'      => $row['filter'],
                'frame_count' => 0,
                'exposure'    => 0.0,
                'first_obs'   => null,
                'last_obs'    => null,
                'fwhm_sum'    => 0.0,
                'fwhm_n'      => 0,
                'airmass_sum' => 0.0,
                'airmass_n'   => 0,
            ];
            $filters[$fkey]['frame_count'] += $count;
            $filters[$fkey]['exposure']    += (float) $row['exposure'];
            $filters[$fkey]['first_obs']    = self::earlier($filters[$fkey]['first_obs'], $row['first_obs']);
            $filters[$fkey]['last_obs']     = self::later($filters[$fkey]['last_obs'], $row['last_obs']);
            $filters[$fkey]['fwhm_sum']    += (float) ($row['fwhm_sum'] ?? 0);
            $filters[$fkey]['fwhm_n']      += (int) ($row['fwhm_n'] ?? 0);
            $filters[$fkey]['airmass_sum'] += (float) ($row['airmass_sum'] ?? 0);
            $filters[$fkey]['airmass_n']   += (int) ($row['airmass_n'] ?? 0);
        }

        $nightList = array_keys($nights);
        sort($nightList, SORT_STRING);

        return [
            'object'  => self::pickSpelling($spellings),
            'summary' => [
                'total_frames'         => $frames,
                'total_exposure_sec'   => self::seconds($exposure),
                'total_exposure_hours' => round($exposure / 3600, 2),
                'nights'               => count($nightList),
                'first_obs_time'       => self::iso($first),
                'last_obs_time'        => self::iso($last),
                'first_night'          => $nightList[0] ?? null,
                'last_night'           => $nightList === [] ? null : (string) end($nightList),
            ],
            'filters' => self::sortByFilter(array_values($filters)),
        ];
    }

    /**
     * The spelling with the most frames; a tie goes to the first in byte order.
     *
     * @param array<string, int> $counts spelling => frames
     */
    private static function pickSpelling(array $counts): string
    {
        $best = null;
        foreach ($counts as $spelling => $n) {
            $spelling = (string) $spelling;
            if ($best === null || $n > $counts[$best] || ($n === $counts[$best] && strcmp($spelling, $best) < 0)) {
                $best = $spelling;
            }
        }

        return (string) $best;
    }

    /**
     * Filters alphabetically, the unfiltered (null) one last.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function sortByFilter(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            if ($a['filter'] === null || $b['filter'] === null) {
                return ($a['filter'] === null) <=> ($b['filter'] === null);
            }

            return strcmp((string) $a['filter'], (string) $b['filter']);
        });

        return $rows;
    }

    private static function earlier(?string $a, ?string $b): ?string
    {
        return $a === null || ($b !== null && $b < $a) ? $b : $a;
    }

    private static function later(?string $a, ?string $b): ?string
    {
        return $a === null || ($b !== null && $b > $a) ? $b : $a;
    }

    private static function seconds(mixed $value): float
    {
        return round((float) $value, 1);
    }

    private static function iso(?string $datetime): ?string
    {
        return $datetime !== null ? gmdate('Y-m-d\TH:i:s\Z', strtotime($datetime . ' UTC')) : null;
    }
}
