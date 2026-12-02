<?php

namespace App\Controllers\Api\V1;

use App\Controllers\BaseApiController;
use App\Libraries\FrameStats;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Observation statistics, aggregated from `frames` on every request (FrameStats): light frames
 * only, observing nights cut at the local noon of the `tz` query parameter (`±HH:MM`, default UTC).
 * Callers that need them often (the astronomy portal) cache the answers on their side.
 */
class StatsController extends BaseApiController
{
    /**
     * GET /api/v1/stats/objects
     *
     * Every observed object with its totals, nights and per-filter breakdown.
     *
     * Query parameters:
     *   object — optional partial match on the object name
     *   tz     — `±HH:MM`, the local time the nights are cut in
     */
    public function objects(): ResponseInterface
    {
        $stats = $this->stats();
        if ($stats instanceof ResponseInterface) {
            return $stats;
        }

        $object = $this->request->getGet('object');

        return $this->respondOk(['data' => $stats->objects(is_string($object) ? $object : null)]);
    }

    /**
     * GET /api/v1/stats/objects/{object}
     *
     * One object: summary, per-filter breakdown and the optical train most frames share. The
     * framework has already URL-decoded the segment (more than once, in fact — a `%` in a name
     * doesn't survive), and its URI rules refuse `/`, `+`, `(`, `)`, `,` in a path (comets, minor
     * planets): clients should use objectByName() instead.
     *
     * @param string $object Object name
     */
    public function objectDetail(string $object): ResponseInterface
    {
        return $this->detail($object);
    }

    /**
     * GET /api/v1/stats/object?name=<name>
     *
     * The same as objectDetail(), with the name as a query parameter, so any name works
     * (`C/2023 A3`, `Haumea_(2003_EL61)`).
     */
    public function objectByName(): ResponseInterface
    {
        $name = $this->request->getGet('name');

        if (! is_string($name) || trim($name) === '') {
            return $this->respondError(400, 'Missing required parameter: name', ['field' => 'name']);
        }

        return $this->detail($name);
    }

    /** The body (or 404) both object detail routes answer with. */
    private function detail(string $object): ResponseInterface
    {
        $stats = $this->stats();
        if ($stats instanceof ResponseInterface) {
            return $stats;
        }

        $detail = $stats->object($object);

        if ($detail === null) {
            return $this->respondError(404, 'Object not found in statistics', ['object' => $object]);
        }

        return $this->respondOk($detail);
    }

    /**
     * GET /api/v1/stats/nights
     *
     * Observing nights with light frames, newest first.
     *
     * Query parameters:
     *   from, to — first / last night, `YYYY-MM-DD`, inclusive (optional)
     *   tz       — `±HH:MM`, the local time the nights are cut in
     */
    public function nights(): ResponseInterface
    {
        $stats = $this->stats();
        if ($stats instanceof ResponseInterface) {
            return $stats;
        }

        $bounds = [];
        foreach (['from', 'to'] as $param) {
            $value = $this->request->getGet($param);
            if ($value === null || $value === '') {
                $bounds[$param] = null;
                continue;
            }
            if (! is_string($value) || ! FrameStats::isNightDate($value)) {
                return $this->respondError(400, "Invalid parameter: {$param} must be a date YYYY-MM-DD", ['field' => $param]);
            }
            $bounds[$param] = $value;
        }

        return $this->respondOk(['data' => $stats->nights($bounds['from'], $bounds['to'])]);
    }

    /** FrameStats for the request's `tz`, or a 400 response when it is malformed. */
    private function stats(): FrameStats|ResponseInterface
    {
        $tz     = $this->request->getGet('tz');
        $offset = FrameStats::parseTz(is_string($tz) ? $tz : null);

        if ($offset === null || ($tz !== null && ! is_string($tz))) {
            return $this->respondError(400, 'Invalid parameter: tz must be an offset ±HH:MM', ['field' => 'tz']);
        }

        return new FrameStats($offset);
    }
}
