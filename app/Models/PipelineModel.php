<?php

namespace App\Models;

use App\Libraries\PipelineIdentity;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * Model for the `pipelines` table — one row per observatory-pipeline instance (API client).
 *
 * Each pipeline has its own API key; only its SHA-256 is stored (`key_hash`), so the key is shown
 * exactly once, by `php spark pipeline:create` / `pipeline:rotate`. A pipeline is revoked, never
 * deleted: frames and tasks keep pointing at it.
 *
 * `role = reader` marks a read-only client (the astronomy portal), not a pipeline: ApiKeyFilter
 * limits it to reading frames and statistics, and the lists the web UI and the RESTART fan-out use
 * (getActiveNames(), getAllNames(), getOverview(), pipelines()) leave it out. Rows are filtered in PHP,
 * not in SQL, so the UI keeps working on a host where the 1.7.0 migration has not been run yet.
 */
class PipelineModel extends BaseModel
{
    protected $table      = 'pipelines';
    protected $primaryKey = 'id';

    // created_at is handled by the DB DEFAULT — no CI timestamp management needed.
    protected $useTimestamps = false;

    protected $allowedFields = ['id', 'name', 'role', 'key_hash', 'last_seen_at', 'last_ip', 'version', 'catalog_status', 'catalog_checked_at', 'catalog_waiting', 'revoked_at'];

    public const ROLE_PIPELINE = 'pipeline';
    public const ROLE_READER   = 'reader';

    /**
     * Seen within this many seconds = online. The worker polls at least once a minute when idle
     * (observatory-pipeline's TASK_POLL_BACKOFF_MAX_SEC) and reports progress after every item
     * when busy; the margin covers one slow item between two requests.
     */
    public const ONLINE_WITHIN_SEC = 300;

    /** Seen within this many seconds (but not ONLINE_WITHIN_SEC) = stale; older = offline. */
    public const STALE_WITHIN_SEC = 1800;

    /**
     * A catalog check older than this is shown as out of date: the pipeline re-checks every
     * CATALOG_HEALTH_INTERVAL_SEC (600 s by default), so an hour means it stopped reporting.
     */
    public const CATALOG_STALE_SEC = 3600;

    /**
     * The active (not revoked) pipeline owning this API key, or null. The lookup is by the key's
     * SHA-256 on a unique index: the key carries 256 random bits, so comparing hashes in SQL leaks
     * nothing usable about it.
     */
    public function findByKey(string $key): ?array
    {
        if ($key === '') {
            return null;
        }

        return $this->where('key_hash', PipelineIdentity::hashKey($key))
            ->where('revoked_at', null)
            ->first();
    }

    public function findByName(string $name): ?array
    {
        return $this->where('name', $name)->first();
    }

    /**
     * Register a new pipeline. Returns its row and the plain API key — the only time the key is
     * available.
     *
     * @return array{pipeline: array, key: string}
     */
    public function createWithKey(string $name, string $role = self::ROLE_PIPELINE): array
    {
        $key  = PipelineIdentity::generateKey();
        $row  = ['name' => $name, 'key_hash' => PipelineIdentity::hashKey($key)];
        if ($role !== self::ROLE_PIPELINE) {
            $row['role'] = $role;
        }
        $id = $this->insert($row, true);

        if ($id === false) {
            throw new \RuntimeException('Failed to create pipeline: ' . implode(', ', $this->errors()));
        }

        return ['pipeline' => $this->find($id), 'key' => $key];
    }

    /**
     * Replace a pipeline's key (the old one stops working immediately) and un-revoke it. Its id —
     * and so everything it owns — stays the same.
     *
     * @return string The new plain API key.
     */
    public function rotateKey(string $id): string
    {
        $key = PipelineIdentity::generateKey();
        $this->update($id, ['key_hash' => PipelineIdentity::hashKey($key), 'revoked_at' => null]);

        return $key;
    }

    public function revoke(string $id): void
    {
        $this->update($id, ['revoked_at' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Record a successful request from pipeline `$id`. `$version` is its `X-Pipeline-Version`
     * header: kept only when it looks like a version string, and a request without one (an older
     * pipeline, or a hand-made curl call with the key) leaves the stored version as it was.
     *
     * The hosting runs migrations by hand after the code is uploaded, so the `version` column may
     * not exist yet: that write must not take the heartbeat — and, from ApiKeyFilter::after(),
     * the pipeline's request — down with it. It falls back to the heartbeat alone.
     */
    public function touch(string $id, ?string $ip, ?string $version = null): void
    {
        $fields = ['last_seen_at' => gmdate('Y-m-d H:i:s'), 'last_ip' => $ip];

        if ($version !== null && preg_match('/^[0-9A-Za-z][0-9A-Za-z.+-]{0,31}$/', $version) === 1) {
            try {
                $this->db->table($this->table)->where('id', $id)->update($fields + ['version' => $version]);

                return;
            } catch (DatabaseException $e) {
                log_message('warning', 'Pipeline version not recorded (migration not run?): {message}', ['message' => $e->getMessage()]);
            }
        }

        $this->db->table($this->table)->where('id', $id)->update($fields);
    }

    /**
     * Replace pipeline `$id`'s catalog check with `$catalogs` (validated by the caller: a list of
     * {name, ok, latency_ms, error}), checked at `$checkedAt` (UTC). False — or, with DBDebug on,
     * a DatabaseException — when the columns do not exist yet (migration not run).
     *
     * `$waiting` replaces the stored wait (an array, or null to clear it) only when `$setWaiting`:
     * a report without the `waiting` key leaves the stored one alone — the pipeline's periodic
     * check omits it, so it can never erase a wait its worker is in.
     *
     * @param list<array{name: string, ok: bool, latency_ms: ?int, error: ?string}> $catalogs
     * @param array<string, mixed>|null                                               $waiting
     */
    public function saveCatalogStatus(string $id, array $catalogs, string $checkedAt, ?array $waiting = null, bool $setWaiting = false): bool
    {
        $fields = [
            'catalog_status'     => json_encode($catalogs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'catalog_checked_at' => $checkedAt,
        ];
        if ($setWaiting) {
            $fields['catalog_waiting'] = $waiting === null ? null : json_encode($waiting, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (bool) $this->db->table($this->table)->where('id', $id)->update($fields);
    }

    /**
     * The wait stored in a `pipelines` row — `{reason, catalogs, since, task_id, filename}` — or
     * null when the pipeline is not waiting (or the column does not exist yet).
     *
     * @return array{reason: string, catalogs: list<string>, since: ?string, task_id: ?string, filename: ?string}|null
     */
    public static function waitingOf(array $pipeline): ?array
    {
        $raw = $pipeline['catalog_waiting'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) && isset($decoded['catalogs']) && is_array($decoded['catalogs']) ? $decoded : null;
    }

    /**
     * The catalog list stored in a `pipelines` row, or [] when none was reported (or the column
     * does not exist yet).
     *
     * @return list<array{name: string, ok: bool, latency_ms: ?int, error: ?string}>
     */
    public static function catalogsOf(array $pipeline): array
    {
        $raw = $pipeline['catalog_status'] ?? null;
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    /**
     * The catalog-check lines that serve each `waiting.catalogs` name: MPC is asked through
     * SkyBot / JPL SB Ident (the pipeline's MPC_SOURCES); every other catalog has its own line.
     */
    private const WAIT_REPORT_NAMES = ['MPC' => ['SkyBot', 'JPL SB Ident']];

    /**
     * True when the latest catalog check shows every catalog of `$waiting` answering — the wait is
     * over even if the pipeline's report clearing it never arrived (a single attempt, an API blip),
     * so the dashboard does not show it. A catalog the check has no line for keeps the wait shown.
     *
     * @param array{catalogs: list<string>}                 $waiting
     * @param list<array{name: string, ok: bool}>           $catalogs
     */
    public static function waitIsOver(array $waiting, array $catalogs): bool
    {
        foreach ($waiting['catalogs'] as $name) {
            $names = self::WAIT_REPORT_NAMES[$name] ?? [$name];
            $lines = array_filter($catalogs, static fn ($c) => in_array($c['name'] ?? null, $names, true));
            if ($lines === [] || array_filter($lines, static fn ($c) => (bool) ($c['ok'] ?? false)) === []) {
                return false;
            }
        }

        return true;
    }

    /** True when a catalog check exists but is older than CATALOG_STALE_SEC. */
    public static function catalogCheckIsStale(?string $checkedAt): bool
    {
        if ($checkedAt === null || $checkedAt === '') {
            return false;
        }

        return time() - strtotime($checkedAt . ' UTC') >= self::CATALOG_STALE_SEC;
    }

    /** True for a read-only client's row (`role = reader`); a row without the column is a pipeline. */
    public static function isReader(array $row): bool
    {
        return ($row['role'] ?? self::ROLE_PIPELINE) === self::ROLE_READER;
    }

    /**
     * Every pipeline row (readers left out), by name; revoked ones only when `$withRevoked`.
     *
     * @return list<array<string, mixed>>
     */
    public function pipelines(bool $withRevoked = true): array
    {
        $builder = $this->orderBy('name', 'ASC');
        if (! $withRevoked) {
            $builder->where('revoked_at', null);
        }

        return array_values(array_filter($builder->findAll(), static fn (array $row) => ! self::isReader($row)));
    }

    /** @return array<string, string> id => name of every active (not revoked) pipeline, by name. */
    public function getActiveNames(): array
    {
        return array_column($this->pipelines(false), 'name', 'id');
    }

    /** @return array<string, string> id => name of every pipeline, revoked ones included. */
    public function getAllNames(): array
    {
        return array_column($this->pipelines(), 'name', 'id');
    }

    /**
     * 'online' | 'stale' | 'offline' for a `last_seen_at` value (stored as UTC).
     */
    public static function statusFor(?string $lastSeenAt): string
    {
        if ($lastSeenAt === null || $lastSeenAt === '') {
            return 'offline';
        }

        $ago = time() - strtotime($lastSeenAt . ' UTC');

        if ($ago < self::ONLINE_WITHIN_SEC) {
            return 'online';
        }

        return $ago < self::STALE_WITHIN_SEC ? 'stale' : 'offline';
    }

    /**
     * Every pipeline with what the dashboard shows about it: heartbeat status, the task it is
     * running right now, how much is queued for it alone, and how many frames it holds. Readers
     * only with `$withReaders` (`pipeline:list`): they hold no frames and claim no tasks.
     *
     * @return list<array<string, mixed>>
     */
    public function getOverview(bool $withReaders = false): array
    {
        $pipelines = $this->orderBy('revoked_at IS NULL', 'DESC', false)->orderBy('name', 'ASC')->findAll();

        if (! $withReaders) {
            $pipelines = array_values(array_filter($pipelines, static fn (array $row) => ! self::isReader($row)));
        }

        if ($pipelines === []) {
            return [];
        }

        $ids = array_column($pipelines, 'id');

        $running = [];
        foreach ($this->db->table('tasks')
            ->select('id, type, claimed_by, completed_items, failed_items, total_items, started_at')
            ->where('status', 'RUNNING')
            ->whereIn('claimed_by', $ids)
            ->orderBy('started_at', 'DESC')
            ->get()->getResultArray() as $task) {
            $running[$task['claimed_by']] ??= $task;
        }

        $pending = [];
        foreach ($this->db->table('tasks')
            ->select('pipeline_id, COUNT(*) AS n')
            ->where('status', 'PENDING')
            ->whereIn('pipeline_id', $ids)
            ->groupBy('pipeline_id')
            ->get()->getResultArray() as $row) {
            $pending[$row['pipeline_id']] = (int) $row['n'];
        }

        $frames = [];
        foreach ($this->db->table('frames')
            ->select('pipeline_id, COUNT(*) AS n')
            ->whereIn('pipeline_id', $ids)
            ->groupBy('pipeline_id')
            ->get()->getResultArray() as $row) {
            $frames[$row['pipeline_id']] = (int) $row['n'];
        }

        foreach ($pipelines as &$pipeline) {
            $id                       = $pipeline['id'];
            $pipeline['role']         = $pipeline['role'] ?? self::ROLE_PIPELINE;
            $pipeline['status']       = $pipeline['revoked_at'] !== null
                ? 'revoked'
                : self::statusFor($pipeline['last_seen_at']);
            $pipeline['running_task'] = $running[$id] ?? null;
            $pipeline['pending_own']  = $pending[$id] ?? 0;
            $pipeline['frame_count']  = $frames[$id] ?? 0;
            $pipeline['catalogs']     = self::catalogsOf($pipeline);
            $pipeline['waiting']      = self::waitingOf($pipeline);
            if ($pipeline['waiting'] !== null && self::waitIsOver($pipeline['waiting'], $pipeline['catalogs'])) {
                $pipeline['waiting'] = null;
            }
            $pipeline['catalogs_stale'] = self::catalogCheckIsStale($pipeline['catalog_checked_at'] ?? null);
        }
        unset($pipeline);

        return $pipelines;
    }
}
