<?php

namespace App\Filters;

use App\Libraries\PipelineIdentity;
use App\Models\PipelineModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * ApiKeyFilter
 *
 * Validates the X-API-Key header on every request routed through it. Each observatory-pipeline
 * instance has its own key, stored as a SHA-256 in `pipelines` (issued with
 * `php spark pipeline:create`); the matching row becomes the request's identity
 * (PipelineIdentity). Returns 401 Unauthorized when the key is absent, unknown or revoked.
 *
 * A key with `role = reader` (a read-only client such as the astronomy portal, issued with
 * `php spark pipeline:create <name> --reader`) may only read frames and statistics — READER_ROUTES;
 * anything else is 403 Forbidden. A reader is not a pipeline: it records no legacy
 * `pipeline_last_seen_at` heartbeat (that would show a pipeline online that isn't).
 *
 * `app.apiKey` in .env is no longer read here — the migration that introduced `pipelines`
 * registered its value as pipeline `default`.
 */
class ApiKeyFilter implements FilterInterface
{
    /**
     * Controller methods a reader key may call, all over GET: `GET /frames`, `GET /frames/{id}`
     * and every `GET /stats/*`. `*` = any method of that controller.
     */
    public const READER_ROUTES = [
        'App\\Controllers\\Api\\V1\\FramesController' => ['index', 'show'],
        'App\\Controllers\\Api\\V1\\StatsController'  => ['*'],
    ];

    /**
     * Resolves the X-API-Key header to its pipeline.
     *
     * @param RequestInterface $request
     * @param list<string>|null $arguments
     * @return ResponseInterface|void  Returns a 401 (no valid key) or 403 (a reader outside READER_ROUTES) response on failure, null on success.
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        PipelineIdentity::set(null);

        $pipeline = (new PipelineModel())->findByKey($request->getHeaderLine('X-API-Key'));

        if ($pipeline === null) {
            return response()
                ->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)
                ->setJSON(['error' => 'Unauthorized', 'details' => (object) []]);
        }

        if (PipelineModel::isReader($pipeline) && ! self::readerMayCall($request)) {
            return response()
                ->setStatusCode(ResponseInterface::HTTP_FORBIDDEN)
                ->setJSON(['error' => 'Forbidden', 'details' => (object) []]);
        }

        PipelineIdentity::set($pipeline);
    }

    /**
     * Whether the matched route is one a reader key may call. A closure route (the JSON 404
     * catch-all) is let through: it reads nothing.
     */
    private static function readerMayCall(RequestInterface $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return false;
        }

        $router     = service('router');
        $controller = $router->controllerName();

        if ($controller instanceof \Closure) {
            return true;
        }

        $allowed = self::READER_ROUTES[ltrim((string) $controller, '\\')] ?? [];

        return in_array('*', $allowed, true) || in_array($router->methodName(), $allowed, true);
    }

    /**
     * After a successful API request, update the calling pipeline's heartbeat so the UI can tell
     * whether it is online — its own `pipelines` row (with the version it reports in
     * `X-Pipeline-Version`), plus the legacy single `pipeline_last_seen_at` setting.
     *
     * @param RequestInterface  $request
     * @param ResponseInterface $response
     * @param list<string>|null $arguments
     * @return void
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
        // Only record heartbeat for successful (2xx) responses.
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return;
        }

        $pipeline   = PipelineIdentity::current();
        $pipelineId = PipelineIdentity::currentId();

        if ($pipelineId !== null) {
            $version = trim($request->getHeaderLine('X-Pipeline-Version'));

            (new PipelineModel())->touch($pipelineId, $request->getIPAddress(), $version !== '' ? $version : null);
        }

        if ($pipeline !== null && PipelineModel::isReader($pipeline)) {
            return;
        }

        db_connect()
            ->table('settings')
            ->where('param', 'pipeline_last_seen_at')
            ->update(['value' => gmdate('Y-m-d H:i:s')]);
    }
}
