# Observatory API — API Reference

Single source of truth for the `/api/v1` REST contract: every endpoint, its request/response
shape, and its error codes. This document reflects the actual controller behavior — if it ever
disagrees with the code, the code wins and this file should be fixed.

For project setup and CLI commands see [`README.md`](../README.md).
For the database schema see [`DATABASE.md`](DATABASE.md).
For AI-assisted development context see [`CLAUDE.md`](../CLAUDE.md).

---

## Base URL

```
/api/v1
```

`GET /` (outside `/api/v1`, no auth) returns a small liveness payload:
```json
{ "name": "Observatory API", "version": "v1", "status": "ok", "base_url": "/api/v1" }
```
Any other unmatched route returns `404` with the standard error format below.

---

## Authentication

Every `/api/v1/*` request must include:

```
X-API-Key: <secret>
Content-Type: application/json
Accept: application/json
```

observatory-pipeline 1.4.0+ also sends `X-Pipeline-Version: <X.Y.Z>` (optional): its release,
stored in `pipelines.version` with the heartbeat and shown on the web UI's overview. A request
without it, or with a value that isn't a short version string, leaves the stored version as it was.

Every pipeline has its **own** key. Keys live in the `pipelines` table as SHA-256 hashes (the key
itself is never stored) and are managed on the API host with spark commands:

```bash
php spark pipeline:create <name>     # register a pipeline, print its key (shown once)
php spark pipeline:create <name> --reader   # a read-only client key (see Read-only clients)
php spark pipeline:list              # names, online status, last seen, frames, queue
php spark pipeline:rotate <name>     # new key, old one rejected at once; also un-revokes
php spark pipeline:revoke <name>     # reject its key (frames stay assigned to it)
php spark pipeline:rename <name> <new-name>
```

(In Docker: `docker compose exec <api-service> php spark pipeline:create <name>`.) The
migration that introduced `pipelines` registered the then-current `app.apiKey` from `.env` as
pipeline `default`, so an already deployed pipeline keeps working unchanged; `app.apiKey` is not
read after that. Missing, unknown or revoked key → **`401 Unauthorized`**:

```json
{ "error": "Unauthorized", "details": {} }
```

**Read-only clients.** A key created with `pipeline:create <name> --reader` (`pipelines.role =
reader`; the astronomy portal) may call only:

- `GET /frames`, `GET /frames/{id}`
- `GET /stats/objects`, `GET /stats/objects/{object}`, `GET /stats/object?name=`, `GET /stats/nights`

Any other endpoint, or another method on these paths, → **`403 Forbidden`** `{"error": "Forbidden", "details": {}}`.
A reader is not a pipeline: it owns no frames, claims no tasks, gets no `RESTART` on a settings
save, is not shown in the web UI's pipeline lists, and does not write the legacy
`pipeline_last_seen_at` heartbeat (its own `last_seen_at`/`last_ip` are kept; `pipeline:list`
shows it with role `reader`).

**Pipeline heartbeat.** After every successful (2xx) authenticated request from a pipeline (not a
reader), `ApiKeyFilter::after()` writes the current UTC timestamp into `settings.value` where `param = 'pipeline_last_seen_at'`
(an `internal`-type setting, invisible to `GET /settings` and any future UI). This lets the system
determine whether the pipeline service is online without a dedicated health-check endpoint.

**Multiple pipelines.** Several observatory-pipeline instances (one per observatory server, each
holding its own FITS files locally) share one API and database. The key identifies the caller,
which drives:

- **Heartbeat per pipeline** — every 2xx request updates that pipeline's `last_seen_at`/`last_ip`
  (and `version`, from `X-Pipeline-Version`),
  shown on the web UI's overview and sidebar (the legacy `pipeline_last_seen_at` setting is still
  written for pipelines; a reader updates only its own row).
- **Frame ownership** — `POST /frames` records the caller as `frames.pipeline_id` (see below).
- **Task routing** — a task's `pipeline_id` names the only pipeline allowed to claim it
  (`PATCH /tasks/{id}`); the worker polls `GET /tasks?claimable=1`. Tasks created through
  `POST /tasks` are targeted at their creator.

---

## Error Format

All other errors use:

```json
{
  "error": "Human-readable error description",
  "details": {}
}
```

`details` carries structured context when available (e.g. `{"field": "ra"}`,
`{"missing": ["ra", "dec"]}`) and is empty otherwise.

| Code | Meaning |
|------|---------|
| `400` | Missing/malformed required field or query parameter |
| `401` | Invalid or missing API key |
| `403` | A read-only (reader) key calling an endpoint outside its set |
| `404` | Referenced resource (frame/source/object) not found |
| `422` | Well-formed request that fails semantic validation (e.g. non-numeric field, all sources invalid) |
| `500` | Unexpected server-side failure (DB insert failed, etc.) |

---

## Endpoints

### Frames

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/frames` | Register a new FITS frame |
| `GET` | `/frames` | List frames, filtered by object, date range, light frames; paged with `total` |
| `GET` | `/frames/covering` | Frames covering a sky point |
| `POST` | `/frames/covering/batch` | Batch version for multiple positions |
| `GET` | `/frames/nearest-before` | Most recent frame of an object before a given time |
| `GET` | `/frames/{id}` | A single frame's full stored record |
| `GET` | `/frames/{id}/sources` | Sources currently linked to a frame, with per-frame values |
| `POST` | `/frames/{id}/sources` | Save detected sources for a frame |
| `POST` | `/frames/{id}/anomalies` | Save classified anomalies for a frame (replaces the frame's anomaly set) |

### Tasks

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/tasks` | Create a task (ANALYZE / DETECT_ANOMALIES / GENERATE_CHARTS / PREVIEW_CATALOG_MATCH / DELETE_FRAME / RESTART) with its item list |
| `GET` | `/tasks` | List tasks, filtered by status/type/object |
| `GET` | `/tasks/{id}` | Task detail, including its full item list |
| `PATCH` | `/tasks/{id}` | Update a task's status |
| `POST` | `/tasks/{id}/items/progress` | Report the outcome of one or more items |
| `POST` | `/tasks/{id}/items/{item_id}/chart` | Upload/replace a PREVIEW_CATALOG_MATCH item's diagnostic chart PNG |
| `GET` | `/tasks/{id}/items/{item_id}/chart.png` | Fetch a task item's stored diagnostic chart PNG |

### Sources

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/sources/near` | Cone search for sources |
| `POST` | `/sources/near/batch` | Batch cone search over historical observations |
| `GET` | `/sources/{id}/observations` | Observation history (light curve) for a source |
| `GET` | `/sources/{id}/frames` | Frames containing a source |
| `GET` | `/sources/{id}/track` | Per-epoch position track for a source |
| `POST` | `/sources/tracks/batch` | Batch version of `.../track` for multiple sources |
| `POST` | `/sources/{id}/chart` | Upload/replace a source's finder-chart PNG |
| `GET` | `/sources/{id}/chart.png` | Fetch a source's stored finder-chart PNG |

### Pipelines

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/pipelines/catalogs` | Report the calling pipeline's online catalog reachability |

### Settings

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/settings` | Fetch all pipeline configuration parameters |

### Statistics

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/stats/objects` | List all observed objects with aggregated stats |
| `GET` | `/stats/objects/{object}` | Detailed stats for one object: by filter, nights, optics, last position |
| `GET` | `/stats/object?name=` | The same, the name as a query parameter (any name) |
| `GET` | `/stats/nights` | Observing nights: frames, exposure and objects per night |

---

## Endpoint Reference

### POST /api/v1/frames

Register a processed FITS frame. Returns a `frame_id` used by subsequent calls. Statistics
(`GET /stats/*`) are aggregated from `frames` on request, so nothing else is updated.

**Idempotent by `filename`:** if a frame with this exact `filename` was already registered, this
call UPDATEs that existing row in place (as if freshly re-analyzed) and returns its
existing `id` instead of creating a duplicate — `filename` carries a `UNIQUE` constraint. This is
what makes a re-run ANALYZE task on an already-processed file (e.g. after improving the detection
algorithm) update the frame's record rather than minting a second one, and statistics still count
it once. See `POST /frames/{id}/sources`
below for how the sources side of the same re-analysis is reconciled.

**Ownership:** the calling pipeline (identified by its API key) is stored as the frame's
`pipeline_id` — the pipeline holding its file, which every later frame-scoped task is routed to.
Re-registering a `filename` already owned by a **different** pipeline is refused with **`409`** (it
would overwrite one observatory's frame with another's); a frame with no owner yet (registered
before multi-pipeline support) is claimed by the first pipeline that re-registers it.

**Exception — `pointing_error_arcsec`/`pointing_error_ra_arcsec`/`pointing_error_dec_arcsec` are
NOT part of "all fields" above.** They're only ever written on the genuinely-new-row path; a
re-analysis update leaves whatever was stored on first registration untouched, even though the
pipeline recomputes and submits a (near-identical) value on every call regardless — these three
fields characterize the mount's pointing behavior at the frame's *original* capture time, not
whichever run happens to be re-processing it.

**Required fields:** `filename`, `obs_time`, `ra_center`, `dec_center`, `fov_deg`, `quality_flag`.
Everything else — `observation`, `instrument`, `sensor`, `observer`, `software`, `qc`,
`processing`, `position_angle_deg`, `pointing_error_arcsec`, `pointing_error_ra_arcsec`,
`pointing_error_dec_arcsec` — is optional; any missing field is stored as `NULL`.

**`processing`** (observatory-pipeline 1.7.0+) — what the analysis came to beyond QC. A QC-OK
frame can still be analysed incompletely (astap found no solution, a catalog answered 503 so
nothing was calibrated, a step raised); the pipeline logs and goes on, and only this block says
so. Stored in the `processing_*`, `astrometry_solved`, `catalog_status`, `calibration`,
`zero_point*`, `subtraction_*` columns and echoed by `GET /frames` as `processing`; the web UI's
frames list shows and filters on it. Unlike `pointing_error_*` it **is** the current run's: a
re-registration replaces it, and one without the block (an older pipeline) clears it to `NULL`
("unknown") rather than leaving an earlier run's outcome standing.

| Field | Type | Notes |
|---|---|---|
| `status` | string, **required** in the block | `OK` · `DEGRADED` (solved, something failed — `issues`) · `FAILED` (QC passed, no plate solve) · `SKIPPED` (QC rejected; nothing past QC ran) |
| `issues` | string[] | Codes in step order: `astrometry_failed`, `no_sources`, `catalog_failed:<catalog>`, `catalog_error:<catalog>`, `calibration_failed`, `<step>_error` (`subtraction`, `catalog_matching`, `photometry`, `forced_photometry`). Unknown codes are stored as sent |
| `astrometry_solved` | bool \| null | |
| `catalogs` | object | catalog → `ok` / `failed` / `error` / `disabled` / `not_applicable` (stored as sent) |
| `calibration` | `calibrated` \| `skipped` \| `failed` \| null | `skipped` = narrowband or 8-bit, on purpose |
| `zero_point`, `zero_point_err` | number \| null | |
| `subtraction_performed` | bool \| null | |
| `subtraction_reference_count` | int \| null | |

A block this API cannot read (an unknown `status` or `calibration`, `issues` not a list of at
most 50 strings, a non-boolean flag, a non-finite number, …) does **not** fail the request: the
frame is registered with its processing outcome unknown (`NULL`) and a warning is logged — the
block is diagnostics, and refusing it would leave the frame with no record at all. Catalog
outcomes are stored as sent.

`quality_flag` is **not** guaranteed to be `"OK"` — observatory-pipeline registers a frame that
failed its own QC too (`BLUR`/`TRAIL`/`HIGH_BACKGROUND`/`LOW_STARS`/`BAD`), with the `qc` block
still populated so an operator can see why, but with `POST /frames/{id}/sources` called separately
with an empty `sources: []` (see that endpoint below) — a QC-failed frame never has sources,
astrometry, or photometry run against it.

<details>
<summary>Request example</summary>

```json
{
  "filename": "frame_20240315_220134.fits",
  "obs_time": "2024-03-15T22:01:34Z",
  "ra_center": 202.4696,
  "dec_center": 47.1952,
  "fov_deg": 1.25,
  "position_angle_deg": 0.0,
  "pointing_error_arcsec": 12.4,
  "pointing_error_ra_arcsec": -8.1,
  "pointing_error_dec_arcsec": -9.4,
  "quality_flag": "OK",

  "observation": {
    "object": "M51",
    "exptime": 120.0,
    "filter": "V",
    "frame_type": "Light",
    "airmass": 1.23
  },
  "instrument": {
    "telescope": "Celestron EdgeHD 11",
    "camera": "ZWO ASI2600MM Pro",
    "focal_length_mm": 2800,
    "aperture_mm": 280
  },
  "sensor": {
    "temp_celsius": -10.0,
    "temp_setpoint_celsius": -10.0,
    "binning_x": 1,
    "binning_y": 1,
    "gain": 100,
    "offset": 50,
    "width_px": 6248,
    "height_px": 4176
  },
  "observer": {
    "name": "John Smith",
    "site_name": "Backyard Observatory",
    "site_lat": 55.7558,
    "site_lon": 37.6173,
    "site_elev_m": 150
  },
  "software": {
    "capture": "N.I.N.A. 2.1"
  },
  "qc": {
    "fwhm_median": 3.2,
    "elongation": 1.1,
    "snr_median": 42.5,
    "sky_background": 850.3,
    "star_count": 287,
    "eccentricity": 0.4
  },
  "processing": {
    "status": "DEGRADED",
    "issues": ["catalog_failed:Gaia DR3", "calibration_failed"],
    "astrometry_solved": true,
    "catalogs": {"Simbad": "ok", "Gaia DR3": "failed", "2MASS": "ok", "Pan-STARRS": "disabled", "MPC": "ok"},
    "calibration": "failed",
    "zero_point": null,
    "zero_point_err": null,
    "subtraction_performed": true,
    "subtraction_reference_count": 10
  }
}
```
</details>

**Response `201 Created`** (new frame) **or `200 OK`** (existing `filename` updated in place):
```json
{ "id": "42", "message": "Frame registered successfully" }
```
```json
{ "id": "42", "message": "Frame updated successfully" }
```
The `id` is the same value in both cases when `filename` matches an existing row.

**Errors:** `400` missing required field · `422` a required numeric field (`ra_center`,
`dec_center`, `fov_deg`) isn't numeric, or `obs_time` isn't a parseable datetime · `409`
`filename` is already registered by another pipeline (`details.pipeline` names the owner,
`details.frame_id` the frame) · `500` insert/update failed

---

### GET /api/v1/frames/covering

Returns frames whose field of view covered a sky point, observed before a given time. A frame
covers a point if the angular distance from its center `(ra_center, dec_center)` to the point is
within the frame's **half-diagonal** — `fov_deg / 2 × sqrt(1 + (short/long)²)` from `width_px`/
`height_px`, or `fov_deg / 2 × sqrt(2)` when the pixel dimensions are unknown. `fov_deg` is the
frame's longest axis, so the earlier `fov_deg / 2` test was the inscribed circle and never reached
the frame's corners; the circumscribed circle errs toward "covered", the safe direction for this
check (see `SkyMath::coverageRadiusArcsec()`). See [Implementation Notes](#implementation-notes)
for how the search works.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `ra` | float | yes | Right ascension (degrees) |
| `dec` | float | yes | Declination (degrees) |
| `before_time` | ISO 8601 | yes | Strictly-before upper bound |

**Response `200 OK`:**
```json
{
  "data": [
    {
      "id": "38",
      "filename": "frame_20240314_215512.fits",
      "obs_time": "2024-03-14T21:55:12Z",
      "ra_center": 202.470,
      "dec_center": 47.195,
      "fov_deg": 1.25
    }
  ]
}
```
Returns `{"data": []}` when no prior coverage exists (also `frames` table empty).

**Errors:** `400` missing/non-numeric `ra`/`dec`, or unparseable `before_time`

---

### POST /api/v1/frames/covering/batch

Batch version of the above — one bounding-box query covers every position.

**Required fields:** `positions` (array of `{ra, dec}`), `before_time`.

<details>
<summary>Request example</summary>

```json
{
  "positions": [
    {"ra": 202.461, "dec": 47.182},
    {"ra": 202.478, "dec": 47.201}
  ],
  "before_time": "2024-03-15T22:01:34Z"
}
```
</details>

**Response `200 OK`** — object keyed by position index (as a string), same shape as `covering`'s
`data` entries:
```json
{
  "results": {
    "0": [
      {
        "id": "6612f7b2a1234.87654321",
        "filename": "frame_20240314_215512.fits",
        "obs_time": "2024-03-14T21:55:12Z",
        "ra_center": 202.470,
        "dec_center": 47.195,
        "fov_deg": 1.25
      }
    ],
    "1": []
  }
}
```
`{"positions": []}` → `{"results": {}}`.

**Errors:** `400` missing `positions`/`before_time`, non-numeric position, or unparseable `before_time`

---

### POST /api/v1/frames/{id}/sources

Save all detected sources for a previously registered frame.

**Required:** `filename`, `sources` (array; `[]` is valid). Each source requires `ra`, `dec`
(numeric); all other source fields are optional.

**Matching logic:** for each source, look up an existing catalog row first by stable catalog
identity (`catalog_name` + `catalog_id`) when both are present, then fall back to a 2 arcsec
position match (against `source_observations`) only when there's no catalog identity to match on.
Catalog-identity matching is required for anything that moves between frames (an MPC-matched
asteroid can shift tens of arcsec/hour) — position-only matching would otherwise mint a new
`sources` row for it on every frame. The position fallback never merges an entry onto a source
that an *earlier entry of the same batch* already confirmed: two uncatalogued sources within 2″
of each other in one batch are two distinct detections (the pipeline's own dedup deliberately
keeps such pairs), and each gets its own row — merging them made the second's photometry silently
overwrite the first's.

**Reconciling by `frame_id` (idempotent re-analysis):** this call is safe to repeat for the same
`frame_id` — e.g. an operator re-runs ANALYZE on an already-processed file after improving the
detection algorithm. Each source in the batch upserts its `source_observations` row (keyed by
`(frame_id, source_id)`) rather than always inserting. Then, any source that was observed on this
`frame_id` *before* this call but is **not** present in this batch is retracted: its
`source_observations` row for this frame is deleted. If that retraction leaves
the source with zero observations on *any* frame, the source itself is purged outright — its
entire `anomalies` history and finder charts are deleted too, since a source with no observations
left anywhere was itself a stale detection artifact from a superseded run, not a real object (see
`SourceModel::purgeOrphaned()`). A source still observed on some other frame is left
untouched — only this frame's own link is removed. An empty
`sources: []` is a valid "found nothing this time" statement and retracts everything previously
linked to this `frame_id`, mirroring `POST /frames/{id}/anomalies`'s replace semantics below.

**Concurrent calls for the same frame** (a client retrying a call that timed out on its side while
the first one is still running) are serialized by a per-frame named lock (`GET_LOCK`, waits up to
30 s, then goes ahead anyway): the second call runs after the first and behaves as an ordinary
repeat. Observations, frame↔source links and new catalogued sources are written with
`INSERT … ON DUPLICATE KEY UPDATE`, so even without the lock a concurrent call never fails on a
unique key — the last writer's photometry wins. `observation_count` is bumped only for a pairing the
frame did not have yet, read inside the same transaction; only two calls for one frame running at
once *without* the lock (it timed out) could both count the same pairing.

Sources are written in transactions of 500, set-wise (a handful of statements per transaction,
whatever its size), so a frame of ~10 000 sources takes a few hundred statements. A transaction
that loses a deadlock or lock wait timeout to another call (two pipelines saving overlapping
fields) is retried up to 3 times before the call fails with `500`; the transactions before it stay
saved. The reconciliation runs only once every source is saved, so a call that dies half-way
leaves its saved sources linked beside the old ones — the next call that completes retracts
whatever it does not confirm, leftovers included.

<details>
<summary>Request example</summary>

```json
{
  "filename": "frame_20240315_220134.fits",
  "sources": [
    {
      "ra": 202.461,
      "dec": 47.182,
      "mag": 14.23,
      "flux": 45230.5,
      "fwhm": 3.1,
      "catalog_name": "Gaia DR3",
      "catalog_id": "Gaia DR3 1234567890123456789",
      "catalog_mag": 14.15,
      "object_type": "STAR",
      "saturated": false,
      "near_edge": false,
      "from_subtraction": false,
      "forced": false
    }
  ]
}
```
</details>

`sources[].saturated`, `sources[].near_edge` and `sources[].from_subtraction` (optional, default `false`) mirror
observatory-pipeline's own transient per-source flags (`astrometry.py`'s `saturated`,
`subtraction.py`'s `_from_subtraction`) into `source_observations`, so a later, standalone
`DETECT_ANOMALIES` task can reconstruct `anomaly_detector.py`'s saturated-suppression and
subtraction-coverage-bypass rules for this observation from stored data alone — see
`GET /frames/{id}/sources` below.

`sources[].forced` (optional, default `false`): the row is forced photometry at a catalog
position (`forced_photometry.py`), not a detection. Stored in `source_observations.forced` since
API 1.9.0; older rows are `false` (`php spark observations:purge-forced` removes the old forced
Gaia rows that have no magnitude).

**Response `201 Created`:**
```json
{
  "message": "Sources saved successfully",
  "count": 287,
  "new_sources": 12,
  "matched_sources": 275,
  "source_ids": ["6612f8a5e3b9c9.12345678", "6612f8a5e3ba01.87654321", null],
  "retracted_sources": 3,
  "purged_sources": 1
}
```

`source_ids` is positionally parallel to the request's `sources[]` (same length, same order) —
each entry is the resolved `sources.id`, or `null` for a skipped entry (invalid `ra`/`dec`, or an
insert failure). Use this to populate `anomalies[].source_id` on a subsequent
`POST /frames/{id}/anomalies` call for the same frame.

`retracted_sources` is how many sources previously linked to this `frame_id` were NOT reconfirmed
by this call and had their observation/link for this frame removed (see "Reconciling by
`frame_id`" above) — `0` on a frame's first-ever `POST .../sources` call, since there's nothing yet
to retract. `purged_sources` (always `<= retracted_sources`) is how many of those retracted sources
had zero observations left on any frame afterwards and were deleted outright, along with their
anomaly history and finder charts.

**Errors:** `400` missing `filename`/`sources` · `404` frame not found · `422` every source was
invalid (missing numeric `ra`/`dec`)

---

### POST /api/v1/frames/{id}/anomalies

Save classified anomalies for a frame. **This call replaces the frame's entire anomaly set** —
any anomalies already stored for this `frame_id` are deleted before the new batch is inserted,
so re-running anomaly detection for an already-classified frame (e.g. after fixing the classifier,
or via a standalone `DETECT_ANOMALIES` task) never leaves stale anomalies from the previous run
sitting alongside the new ones. The delete only happens after `anomaly_type` validation passes for
every entry, so a malformed request never wipes existing data. An empty `anomalies` array is valid
(`count: 0, alerts: 0`) and correctly represents "re-ran, found nothing this time".

**Required:** `filename`, `anomalies` (array). Per anomaly: `anomaly_type` (must be one of the
allowed values below — an unrecognized value rejects the **whole batch** with `400`, nothing is
inserted). `ra`/`dec` default to `0.0` if omitted; all other fields are optional/nullable.

**Anomaly types** — the full set (`AnomalyModel::ALLOWED_TYPES`), enforced by an `ENUM` column
constraint. Must stay in sync with the `AnomalyType` enum in observatory-pipeline's
`modules/anomaly_detector.py`:

| `anomaly_type` | When assigned | Alert? |
|---|---|---|
| `FIRST_OBSERVATION` | Sky area never observed before | No |
| `KNOWN_CATALOG_NEW` | Not in history, but found in a catalog (Simbad/Gaia/2MASS/Pan-STARRS) — was simply below the detection threshold before | No |
| `VARIABLE_STAR` | Has history, Δmag > threshold, Simbad classifies it as a known variable | No (logged) |
| `BINARY_STAR` | Has history, Δmag > threshold, Simbad classifies it as a known binary | No (logged) |
| `ASTEROID` | Shifted source, matched in MPC/SkyBot as an asteroid | No (logged + ephemeris) |
| `COMET` | Shifted source, matched in MPC/SkyBot as a comet | No (logged + ephemeris) |
| `SUPERNOVA_CANDIDATE` | New point source with no history near a Simbad galaxy, or a known galaxy brightening beyond threshold | **YES** |
| `MOVING_UNKNOWN` | Shifted source, not in MPC, elongation ≤ 3.0 | **YES** |
| `SPACE_DEBRIS` | Unmatched trail-like source (elongation above the trail threshold) — a satellite/aircraft trail, or a fast mover's single-exposure track. Recorded so the track is never erased and so trails stay out of `UNKNOWN`; a satellite pass is nothing an operator has to act on | No |
| `UNKNOWN` | New point source, not in any catalog, area covered — or detected via image subtraction regardless of coverage | **YES** |

Types marked **YES** are the alert-worthy subset (`AnomalyModel::ALERT_TYPES`) and set
`is_alert = 1`. `source_id` (optional) links the anomaly to an existing `sources` row — typically
the id returned for that same source in `source_ids` from the preceding
`POST /frames/{id}/sources` call; omitted or `null` persists as `NULL`.

<details>
<summary>Request example</summary>

```json
{
  "filename": "frame_20240315_220134.fits",
  "anomalies": [
    {
      "anomaly_type": "ASTEROID",
      "source_id": "6612f8a5e3b9c9.12345678",
      "ra": 202.489,
      "dec": 47.201,
      "magnitude": 17.8,
      "delta_mag": null,
      "mpc_designation": "2019 XY3",
      "ephemeris": {
        "predicted_ra": 202.491,
        "predicted_dec": 47.200,
        "predicted_mag": 17.9,
        "distance_au": 1.23,
        "angular_velocity_arcsec_per_hour": 45.2
      },
      "notes": "Matched MPC object within 3.2 arcsec"
    }
  ]
}
```
</details>

**Response `201 Created`:**
```json
{ "message": "Anomalies saved successfully", "count": 4, "alerts": 2 }
```

**Errors:** `400` missing `filename`/`anomalies`, or an unrecognized `anomaly_type` (batch
rejected atomically) · `404` frame not found · `500` batch insert failed

---

### GET /api/v1/frames

List frames, oldest first by `obs_time`, optionally filtered by object and/or an `obs_time` range.
This is the scope-resolution query behind a standalone task:
turning `object=M51` into a concrete list of frame ids covers that object's **entire** observation
history, not just frames from a particular pipeline run — e.g. re-running anomaly detection across
frames taken a year apart, which the inline per-frame pipeline flow has no way to express. The
astronomy portal reads an object's observing log through it (`light=1&view=compact`).

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `object` | string | no | Exact match on `frames.object` |
| `date_from` | ISO 8601 | no | `obs_time >=` this |
| `date_to` | ISO 8601 | no | `obs_time <` this |
| `light` | `1` | no | Light frames only: an object set and `frame_type` NULL, blank, `Light` or `Light Frame` (any case) — the rule `GET /stats/*` counts by |
| `view` | `compact` | no | Each item only `id, filename, obs_time, object, filter, frame_type, exptime, gain, offset, sensor_temp` |
| `limit` | int | no | Max rows (default 100, capped at 1000) |
| `offset` | int | no | Pagination offset (default 0) |

**Response `200 OK`** — ordered oldest-first by `obs_time` (then `id`); each entry has the same
full shape as `GET /frames/{id}` below, or the compact one with `view=compact`. `total` is the
number of frames matching the filters, regardless of `limit`/`offset` — page with `offset` until
it is reached:
```json
{ "data": [ { "id": "42", "filename": "...", "object": "M51", "obs_time": "...", "...": "..." } ], "total": 1234 }
```

**Errors:** `400` unparseable `date_from`/`date_to`, `view` other than `compact`

---

### GET /api/v1/frames/{id}

A single previously registered frame's full stored record — every field `POST /frames` accepted,
echoed back flat (no nested `observation`/`instrument`/... groups). Lets a standalone task
reconstruct the `frame_meta` `anomaly_detector.py` needs without any local filesystem access to
the original FITS file.

**Response `200 OK`:**
```json
{
  "frame": {
    "id": "42",
    "filename": "frame_20240315_220134.fits",
    "obs_time": "2024-03-15T22:01:34Z",
    "ra_center": 202.4696,
    "dec_center": 47.1952,
    "fov_deg": 1.25,
    "quality_flag": "OK",
    "object": "M51",
    "exptime": 120.0,
    "filter": "V",
    "frame_type": "Light",
    "airmass": 1.23,
    "telescope": "Celestron EdgeHD 11",
    "camera": "ZWO ASI2600MM Pro",
    "qc_fwhm_median": 3.2,
    "processing": {"status": "OK", "issues": [], "astrometry_solved": true, "catalogs": {"Gaia DR3": "ok"}, "calibration": "calibrated", "zero_point": 21.4, "zero_point_err": 0.02, "subtraction_performed": true, "subtraction_reference_count": 10},
    "...": "... every other frames column, same field names as POST /frames' flattened form"
  }
}
```

**Errors:** `404` frame not found

---

### GET /api/v1/frames/{id}/sources

The sources currently linked to a frame, each with **this frame's own** measured values
(`source_observations` — not a static catalog position) plus that source's catalog identity. This
is the piece a standalone `DETECT_ANOMALIES` task needs to reconstruct `anomaly_detector.py`'s
per-source input for an already-processed frame entirely from stored data — no re-running
astrometry/photometry, no local FITS access required.

**Response `200 OK`:**
```json
{
  "frame_id": "42",
  "data": [
    {
      "source_id": "6612f8a5e3b9c9.12345678",
      "ra": 202.461,
      "dec": 47.182,
      "mag": 14.23,
      "mag_err": 0.02,
      "flux": 45230.5,
      "flux_err": 120.0,
      "fwhm": 3.1,
      "snr": 125.5,
      "elongation": 1.1,
      "saturated": false,
      "near_edge": false,
      "from_subtraction": false,
      "forced": false,
      "catalog_name": "Gaia DR3",
      "catalog_id": "Gaia DR3 1234567890123456789",
      "catalog_mag": 14.15,
      "object_type": "STAR"
    }
  ]
}
```
Returns `{"data": []}` if the frame has no linked sources.

**Errors:** `404` frame not found

---

### Tasks

The granular pipeline job queue. observatory-pipeline submits one task per stage (`ANALYZE` /
`DETECT_ANOMALIES` / `GENERATE_CHARTS`) instead of running all three inline per file, so any stage
can be re-run later for an explicit scope — an object, a date range, or exactly the frame/source
ids a prior stage produced — without re-running whatever came before it. `RESTART` is a signal
task (no items) that tells the pipeline worker to exit and let Docker restart it with fresh
remote settings.

**Routing.** `tasks.pipeline_id` targets a task at one pipeline (the one holding the files it
needs); `null` = any pipeline. The web UI targets frame-scoped tasks at each frame's owner
(`frames.pipeline_id`), `GENERATE_CHARTS` at the owner of the source's latest frame, and queues one
`RESTART` per active pipeline; a task created through `POST /tasks` is targeted at its creator.
`claimed_by` records which pipeline claimed it.

### POST /api/v1/tasks

Create a task with its full, fixed item list.

**Required:** `type` (one of `ANALYZE`, `DETECT_ANOMALIES`, `GENERATE_CHARTS`,
`PREVIEW_CATALOG_MATCH`, `DELETE_FRAME`, `RESTART`). For all types except `RESTART`: `items`
(array, at least one entry — each entry needs exactly one of `filename` / `frame_id` /
`source_id`, matching what the task's `type` operates over). `RESTART` is a signal task —
`items` may be omitted or empty; any items passed for this type are silently ignored.
**Optional:** `scope` (`object`, `date_from`, `date_to` — descriptive only, not queried against;
the `items` array is the authoritative scope), `parent_task_id` (links a re-run to the task it
re-runs — must refer to an existing task). The task is targeted at the calling pipeline.

`PREVIEW_CATALOG_MATCH` is observatory-pipeline's diagnostic tool (not part of the
ANALYZE/DETECT_ANOMALIES/GENERATE_CHARTS production chain) — its items use `filename` like
`ANALYZE`. It uploads its rendered chart via `POST /tasks/{id}/items/{item_id}/chart` below (there
is no `frame_id`/`source_id` to key a chart on for this task type — see `source_charts`' schema in
docs/DATABASE.md) and writes its summary back onto each item's own `payload`
(`{"matched", "total", "quality_flag", "chart_uploaded"}`) via `POST /tasks/{id}/items/progress`
below rather than just logging it, since the whole point is a result an operator goes and looks
at.

`DELETE_FRAME` is operator-initiated frame deletion — its items use `frame_id` like
`DETECT_ANOMALIES`. The pipeline never deletes the file: it relocates it from
`FITS_ARCHIVE/{object}/` to `FITS_REJECTED/{object}/` and reports the item `DONE` via
`POST /tasks/{id}/items/progress` below. That report is what actually triggers the DB-side
deletion — `TasksController::postItemsProgress()` calls `FrameModel::deleteWithDependents()` for
the item's `frame_id` the moment it sees `DONE` on a `DELETE_FRAME` item, cascading to that
frame's `source_observations`/`anomalies` (via existing `ON DELETE CASCADE` FKs)
and purging any source left with zero observations anywhere as a result (same
`SourceModel::purgeIfOrphaned()` used by `POST /frames/{id}/sources`'s own reconciliation, below).
A missing file (already relocated/deleted out-of-band) does not block this — the pipeline still
reports `DONE`, since the DB-side deletion is the actual goal.

<details>
<summary>Request example</summary>

```json
{
  "type": "DETECT_ANOMALIES",
  "scope": { "object": "M51" },
  "items": [
    { "frame_id": "42" },
    { "frame_id": "57" }
  ]
}
```
</details>

**Response `201 Created`:**
```json
{ "id": "6612f9...", "type": "DETECT_ANOMALIES", "status": "PENDING", "pipeline_id": null, "total_items": 2, "message": "Task created successfully" }
```

**Errors:** `400` invalid/missing `type`, missing/empty `items` (except `RESTART`), an item with
none of `filename`/`frame_id`/`source_id`, unparseable `scope.date_from`/`scope.date_to`,
or `parent_task_id` doesn't refer to an existing task

---

### GET /api/v1/tasks

List tasks, most recent first. Filters (all optional): `status`, `type`, `object` (matches
`scope_object` exactly). `limit` (default 50, capped at 500). `order=asc` sorts oldest first.

`claimable=1` narrows to the tasks the **calling** pipeline may claim — targeted at it, or
untargeted. The worker polls `?status=PENDING&claimable=1&order=asc&limit=1`, so a task waiting
for another (possibly offline) pipeline never sits at the head of its queue.

**Response `200 OK`:**
```json
{
  "data": [
    {
      "id": "6612f9...",
      "type": "DETECT_ANOMALIES",
      "status": "RUNNING",
      "pipeline_id": "6a1c0e5f2b9d41.20517033",
      "claimed_by": "6a1c0e5f2b9d41.20517033",
      "scope_object": "M51",
      "scope_date_from": null,
      "scope_date_to": null,
      "total_items": 2,
      "completed_items": 1,
      "failed_items": 0,
      "parent_task_id": null,
      "error": null,
      "created_at": "2024-03-15T22:01:34Z",
      "started_at": "2024-03-15T22:01:40Z",
      "finished_at": null
    }
  ]
}
```

---

### GET /api/v1/tasks/{id}

Task detail, including its full item list.

**Response `200 OK`:**
```json
{
  "task": { "...": "same shape as GET /tasks' data entries" },
  "items": [
    {
      "id": "6612fa...",
      "seq": 0,
      "filename": null,
      "frame_id": "42",
      "source_id": null,
      "status": "DONE",
      "error": null,
      "processed_at": "2024-03-15T22:01:45Z"
    }
  ]
}
```

**Errors:** `404` task not found

---

### PATCH /api/v1/tasks/{id}

Update a task's own status directly — e.g. the pipeline's worker flips `PENDING` → `RUNNING` when
it picks the task up, or an operator sets `CANCELLED`. Reaching `COMPLETED` is normally automatic
(driven by every item resolving via `POST /tasks/{id}/items/progress` below); this endpoint can
also set it directly (e.g. a zero-item task) or force a state.

**Required:** `status` (one of `PENDING`, `RUNNING`, `COMPLETED`, `FAILED`, `CANCELLED`).
**Optional:** `error` (message, typically set alongside `status: "FAILED"`).

`status: "RUNNING"` is a **claim** and is atomic: it succeeds only if the task is still `PENDING`
at the moment of the update (`UPDATE ... WHERE status = 'PENDING'`). A worker that receives `409`
lost the claim to another worker (or the task was cancelled/completed meanwhile) and must not
process the task. Every other transition is unconditional — an operator can still reset a stuck
`RUNNING` task to `PENDING`, and a worker can still mark its own task `FAILED`/`COMPLETED`.

A **targeted** task (`pipeline_id` set) can only be claimed by that pipeline (by its API key) —
any other pipeline gets `409`. A successful claim records the caller as `claimed_by`; resetting to
`PENDING` clears it.

**Response `200 OK`:** `{ "task": { "...": "same shape as GET /tasks/{id}'s task" } }`

**Errors:** `400` invalid/missing `status` · `404` task not found · `409` `status: "RUNNING"`
requested but the task is no longer `PENDING` (`details.status` carries its current status,
`details.task` the task), or it is targeted at another pipeline (`details.pipeline_id`)

---

### POST /api/v1/tasks/{id}/items/progress

Report the outcome of one or more items in a single call. The pipeline can call this after every
individual item for maximum progress granularity, or batch many at once to cut request count —
this endpoint doesn't enforce either; that trade-off lives entirely on the pipeline side. Updates
each item row and the parent task's aggregate counters, and auto-completes the task once every
item has resolved.

**Request body:**
```json
{
  "items": [
    { "item_id": "6612fa...", "status": "DONE", "frame_id": "42" },
    { "item_id": "6612fb...", "status": "FAILED", "error": "Astrometry solve raised an exception" },
    { "item_id": "6612fc...", "status": "DONE", "payload": { "matched": 82, "total": 98, "quality_flag": "OK", "chart_uploaded": true } },
    { "item_id": "6612fd...", "status": "RUNNING" }
  ]
}
```
An item's `status` is one of `PENDING` → `RUNNING` → `DONE`/`FAILED`; a report may send
`RUNNING`, `DONE` or `FAILED`. `RUNNING` only marks a `PENDING` item as started, so the web UI can
show which item is being processed — it never counts toward `completed_items`/`failed_items`,
never completes the task, and ignores `frame_id`/`error`/`payload`. Only `DONE`/`FAILED` resolve an
item, from either `PENDING` or `RUNNING`. A `RUNNING` report for an item that is already
`DONE`/`FAILED` (a late or duplicate delivery) leaves it as it is and answers `status: "ok"` with
`note: "Already resolved, status unchanged"`.

`frame_id` is only meaningful when reporting an `ANALYZE` item, once `POST /frames` has resolved
one for it — `DETECT_ANOMALIES`/`GENERATE_CHARTS` items already carry their `frame_id`/`source_id`
from task creation. `payload` here is a RESULT overwriting the item's stored payload (e.g. a
`PREVIEW_CATALOG_MATCH` item's summary, shown above) — the same column `GENERATE_CHARTS` reads as
*input* at task-creation time; which direction depends on the task type, not the field itself.

A QC rejection is no longer a `FAILED` `ANALYZE` item — the pipeline still registers the frame
(with its QC metrics) and reports the item `DONE` with a `frame_id`, same as any other frame; see
`POST /frames`'s `quality_flag` note above. `FAILED` on an `ANALYZE` item now means the pipeline
itself errored (astrometry crashed, the API call failed, etc.), not "QC didn't pass".

For a `DELETE_FRAME` item specifically, reporting `status: "DONE"` is what triggers the actual
DB-side cascade delete (see `POST /tasks` above) — `frame_id`/`payload` aren't meaningful for this
task type since the item already carries its `frame_id` from task creation.

**Response `200 OK`** — positionally parallel to the request's `items[]`:
```json
{
  "results": [
    { "item_id": "6612fa...", "status": "ok" },
    { "item_id": "6612fb...", "status": "ok" }
  ],
  "task": { "...": "same shape as GET /tasks/{id}'s task, reflecting the updated counters" }
}
```
An item already resolved (retry, duplicate delivery) reports back `status: "ok"` without
double-counting the task's counters — the resolution is a single conditional
`UPDATE ... WHERE status IN ('PENDING', 'RUNNING')`, so of two concurrent reports for the same item exactly one
counts (and, for `DELETE_FRAME`, exactly one runs the cascade). An unknown `item_id`, or one
belonging to a different task, fails only that entry (`status: "error"`) — it never blocks the
rest of the batch.

**Errors:** `400` missing `items` (must be an array) · `404` task not found

---

### POST /api/v1/tasks/{task_id}/items/{item_id}/chart

Store the diagnostic chart PNG for a `PREVIEW_CATALOG_MATCH` task item, fully replacing any
previous one for that item — the `task_item_id`-keyed counterpart of
`POST /sources/{id}/chart` (section below), for a chart with no source to key on at all (see
`source_charts`' schema in docs/DATABASE.md: `task_item_id` is nullable and used instead of
`source_id` for this one style). Same raw-PNG-body shape as that endpoint, for the same reason —
the request body is entirely consumed by the image.

| Parameter | Type | Required |
|-----------|------|----------|
| `style` | must be `catalog_preview` | yes |
| `frame_count` | int (positive) | yes |

**Request body:** raw PNG bytes, `Content-Type: image/png`. Validated by its 8-byte signature
(`\x89PNG\r\n\x1a\n`), same as `POST /sources/{id}/chart`.

**Response `200 OK`:**
```json
{
  "task_item_id": "6612fa...",
  "style": "catalog_preview",
  "frame_count": 1,
  "updated_at": "2024-03-15T22:05:00Z"
}
```

**Errors:** `400` invalid `{item_id}`, missing/invalid `style` or `frame_count`, or body is not a
valid PNG · `404` task item not found (on this task)

---

### GET /api/v1/tasks/{task_id}/items/{item_id}/chart.png

Serve the stored diagnostic chart PNG for a task item as raw image bytes (`Content-Type:
image/png`) — the `task_item_id`-keyed counterpart of `GET /sources/{id}/chart.png`. Not called by
the pipeline itself; served for a future consumer such as the observatory website/dashboard.

**Errors:** `400` malformed `{item_id}` · `404` no chart uploaded yet for this task item

---

### GET /api/v1/sources/near

Cone search for sources in the catalog near a sky position. Positions come from each source's
nearest matching row in `source_observations` (`sources` itself has no static `ra`/`dec`).

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `ra` | float | yes | Right ascension (degrees) |
| `dec` | float | yes | Declination (degrees) |
| `radius_arcsec` | float | yes | Search radius (arcseconds) |

**Response `200 OK`** — nearest first:
```json
{
  "data": [
    {
      "id": "6612f8a5e3b9c9.12345678",
      "ra": 202.4612,
      "dec": 47.1819,
      "catalog_name": "Gaia DR3",
      "catalog_id": "Gaia DR3 1234567890123456789",
      "object_type": "STAR",
      "observation_count": 15,
      "last_observed_at": "2024-03-14T21:55:12Z"
    }
  ]
}
```
Returns `{"data": []}` when no sources found.

**Errors:** `400` missing/non-numeric `ra`, `dec`, or `radius_arcsec`

---

### POST /api/v1/sources/near/batch

Batch cone search for multiple positions — reduces O(N) API calls to O(1). Unlike
`GET /sources/near`, this searches raw **historical observations** (not deduplicated by source),
so the pipeline can compare a newly-detected point against everything previously seen at that
position for anomaly detection.

**Required fields:** `positions`, `radius_arcsec`. **Optional:** `before_time` (restricts to
observations strictly before this time); `uncatalogued_only` (bool, default `false` — only
observations of sources whose `catalog_name` is `NULL` or `'MPC'`).

`uncatalogued_only` exists for the pipeline's wide-cone moving-object query: a catalogued star's
position is never evidence of motion, and on a field observed many times an unfiltered wide cone is
almost entirely stars — the 228-frame NGC 7331 run (2026-09-23) returned 870k rows for 62k stored
observations and OOM-killed the pipeline's worker. Within one position, results are ordered by
declination: the controller streams the candidate rows in dec order (unbuffered, never the whole
bounding box in memory) and tests each row only against the positions whose ±radius dec window
contains it, with an RA-window check before the haversine. Peak memory is the size of the response,
so a caller with very many positions on a heavily observed field should still split them into
dec-sorted chunks.

<details>
<summary>Request example</summary>

```json
{
  "positions": [
    {"ra": 202.461, "dec": 47.182},
    {"ra": 202.478, "dec": 47.201}
  ],
  "radius_arcsec": 5.0,
  "before_time": "2024-03-15T22:01:34Z"
}
```
</details>

**Response `200 OK`** — object keyed by position index (as a string); each match is a raw
observation, **not** a catalog/source record:
```json
{
  "results": {
    "0": [
      {
        "ra": 202.4612,
        "dec": 47.1819,
        "mag": 14.21,
        "flux": 44850.0,
        "frame_id": "6612f7b2a1234.87654321",
        "obs_time": "2024-03-14T21:55:12Z",
        "filter": "L"
      }
    ],
    "1": []
  }
}
```
`filter` is the normalized filter of the frame that produced that observation (`string|null`) —
`source_observations` has no filter column of its own, so `SourcesController::nearBatch()` resolves
it with a `LEFT JOIN frames` on `frame_id`. Added for the observatory-pipeline's
`modules/anomaly_detector.py`, which restricts its historical Δmag comparison to same-filter
detections only (comparing across filters is a color-term artifact, not real variability). Not
present on `GET /sources/near`'s response — that endpoint predates this field.

`{"positions": []}` → `{"results": {}}`.

**Errors:** `400` missing `positions`, missing/non-numeric `radius_arcsec`, non-numeric position, or unparseable `before_time`;
`503` the history query ran longer than 25 s (`SourcesController::$historyQueryMaxSec`, set per
query as MariaDB `max_statement_time` / MySQL `max_execution_time`; the rows are read unbuffered, so
the time to sweep them counts too) and was stopped — the database is overloaded, retry later. The cap is below the pipeline's 30 s client timeout, so a query the pipeline
has given up on no longer keeps running beside its retry; `500` the candidate rows could not be read.

---

### GET /api/v1/sources/{id}/observations

Observation history (light curve data) for a specific source.

| Parameter | Type | Description |
|-----------|------|-------------|
| `from_time` | ISO 8601 | Observations after this time |
| `to_time` | ISO 8601 | Observations before this time |
| `limit` | int | Max records to return (default 1000, capped at 10000) |

**Response `200 OK`:**
```json
{
  "source": {
    "id": "6612f8a5e3b9c9.12345678",
    "ra": 202.4612,
    "dec": 47.1819,
    "catalog_name": "Gaia DR3",
    "object_type": "STAR"
  },
  "observations": [
    {
      "frame_id": "6612f7b2a1234.87654321",
      "obs_time": "2024-03-14T21:55:12Z",
      "mag": 14.21,
      "mag_err": 0.02,
      "flux": 44850.0,
      "fwhm": 3.1,
      "snr": 125.5
    }
  ]
}
```
`source.ra`/`source.dec` are taken from the most recent observation (`sources` has no fixed
position of its own).

**Errors:** `404` source not found

---

### GET /api/v1/sources/{id}/frames

All frames that contain a specific source, oldest first.

**Response `200 OK`:**
```json
{
  "source_id": "6612f8a5e3b9c9.12345678",
  "data": [
    {
      "frame_id": "6612f7b2a1234.87654321",
      "filename": "frame_20240314_215512.fits",
      "obs_time": "2024-03-14T21:55:12Z",
      "ra_center": 202.470,
      "dec_center": 47.195
    }
  ]
}
```

**Errors:** `404` source not found

---

### GET /api/v1/sources/{id}/track

Full chronological position track for a source — one entry per frame it was detected on, each
with the (RA, Dec) it was *actually* detected at on that frame (`source_observations.ra/dec` — a
moving object's position differs epoch to epoch, unlike the fixed catalog position). Used by
observatory-pipeline's `modules/finder_chart.py` to build a source's finder/discovery chart. Kept
separate from `GET /sources/{id}/observations` so that endpoint's light-curve consumers are
unaffected.

**Response `200 OK`** — ordered chronologically, oldest first:
```json
{
  "source_id": "6612f8a5e3b9c9.12345678",
  "epochs": [
    {
      "frame_id": "6612f7b2a1234.87654321",
      "filename": "Vesta_A807_FA_Light_L_60_2021-03-14T16-54-55.fits",
      "object": "Vesta_A807_FA",
      "obs_time": "2021-03-14T16:54:55Z",
      "ra": 123.461,
      "dec": 45.682,
      "mag": 8.1
    }
  ]
}
```
Returns `{"epochs": []}` when the source has no observations.

**Errors:** `404` source not found

---

### POST /api/v1/sources/tracks/batch

Batch version of `GET /sources/{id}/track` for multiple sources in one round trip — lets
`modules/finder_chart.py` fetch every anomaly's source track for a frame at once instead of one
`GET` per `source_id`.

**Request body:**
```json
{ "source_ids": ["6612f8a5e3b9c9.12345678", "6612f8a5e3ba01.87654321"] }
```

**Response `200 OK`** — object keyed by the *requested* `source_id` (not index), each value the
same `epochs` array as the single-source endpoint:
```json
{
  "results": {
    "6612f8a5e3b9c9.12345678": [ { "frame_id": "...", "filename": "...", "object": "...", "obs_time": "...", "ra": 123.461, "dec": 45.682, "mag": 8.1 } ],
    "6612f8a5e3ba01.87654321": []
  }
}
```
An unknown or malformed `source_id` resolves to `[]` for that key rather than failing the whole
batch. `{"source_ids": []}` → `{"results": {}}`.

**Errors:** `400` missing `source_ids` (must be an array)

---

### POST /api/v1/sources/{id}/chart

Store the finder-chart image for a source, fully replacing any previous chart of the **same**
`style` for this source — a source can hold one chart per distinct style at once (see
`source_charts`'s schema in docs/DATABASE.md: unique on `(source_id, style)`, not on `source_id`
alone), since `modules/anomaly_detector.py` can classify a source with more than one anomaly_type
over its lifetime. The pipeline always regenerates the whole image from the source's current track
(`GET .../track`) rather than patching an existing file. The request body is the **raw image
bytes** — not JSON, not multipart — since the body is entirely consumed by the image; `style` and
`frame_count` travel as query parameters instead.

| Parameter | Type | Required |
|-----------|------|----------|
| `style` | `track` \| `stamp_strip` \| `before_after` \| `track_gif` \| `stamp_strip_gif` | yes |
| `frame_count` | int (positive) | yes |

`track_gif`/`stamp_strip_gif` are the animated GIF companions of `track`/`stamp_strip`
(`CHART_GIF_ENABLED` on the pipeline side, `modules/finder_chart.py`) — one more epoch's marker per
frame for `track_gif`, one epoch's own crop per frame ("blink") for `stamp_strip_gif`. There is no
GIF companion for `before_after` (at most two still images already, nothing worth animating).

**Request body:** raw image bytes. PNG (`Content-Type: image/png`, validated by its 8-byte
signature `\x89PNG\r\n\x1a\n`) for every style except `track_gif`/`stamp_strip_gif`, which are GIF
(`Content-Type: image/gif`, validated by a 6-byte `GIF87a`/`GIF89a` signature) — the signature
check is against what `style` implies, not against the request's own `Content-Type` header, which
the API never trusts either way. Neither format is otherwise decoded.

**Response `200 OK`:**
```json
{
  "source_id": "6612f8a5e3b9c9.12345678",
  "style": "track",
  "frame_count": 5,
  "updated_at": "2024-03-15T22:05:00Z"
}
```
Stored on disk at `writable/uploads/charts/{source_id}_{style}.{ext}` (`ext` is `gif` for
`track_gif`/`stamp_strip_gif`, `png` otherwise); tracked in the `source_charts` table (upserted by
`(source_id, style)` — one row per style per source).

**Errors:** `400` invalid `{id}`, missing/invalid `style` or `frame_count`, or body doesn't match
the signature `style` implies · `404` source not found

---


### GET /api/v1/sources/{id}/chart.png

Serve the stored finder-chart image for a source as raw image bytes, with `Content-Type` matching
what's actually on disk (`image/gif` for a `track_gif`/`stamp_strip_gif` chart, `image/png`
otherwise) rather than a Content-Type fixed by the URL's own `.png` suffix — that suffix is a
historical artifact of the endpoint predating GIF charts, not a promise about the response format.
Not called by the pipeline itself — served for a future consumer such as the observatory website.

`style` is an optional query parameter. Given, only that exact style is served (`404` if the
source has no chart of that style yet). Omitted, the most informative *static* style wins
(`track` over `stamp_strip` over `before_after`) — the animated styles are deliberately excluded
from this fallback, so a style-less request never surprises an existing caller with an animation;
fetch `track_gif`/`stamp_strip_gif` explicitly to get one.

**Errors:** `400` malformed `{id}` · `404` no chart uploaded yet for this source (or for the
requested `style`)

---

### POST /api/v1/pipelines/catalogs

The calling pipeline's latest check of the online catalogs it uses (observatory-pipeline 1.6.3+
probes them every `CATALOG_HEALTH_INTERVAL_SEC`). Replaces the previous report; stored in
`pipelines.catalog_status` with the API's receive time as `catalog_checked_at`, and shown on the
web UI dashboard (marked out of date after an hour without a report).

**Request:**
```json
{
  "catalogs": [
    {"name": "Simbad",   "ok": false, "latency_ms": null, "error": "ConnectTimeout"},
    {"name": "Gaia DR3", "ok": true,  "latency_ms": 412,  "error": null}
  ]
}
```

| Field | Rules |
|-------|-------|
| `catalogs` | Non-empty list, at most 20 entries |
| `name` | 1–40 characters, `A-Z a-z 0-9 space . _ / ( ) -`, starting with a letter or digit |
| `ok` | Boolean — the catalog answered |
| `latency_ms` | Non-negative integer or `null` (optional) |
| `error` | String or `null` (optional); trimmed, kept to 300 characters |
| `waiting` | Optional. **Absent** = keep the stored wait · `null` = the wait ended · object = see below |

`waiting` (observatory-pipeline 1.7.1+): the worker holds an ANALYZE item — the frame is not
registered — until these catalogs answer again. Stored in `pipelines.catalog_waiting` and shown on
the dashboard («Ждёт Gaia DR3 · с …»). The pipeline's periodic check leaves the key out, so it can
never erase a wait in progress; the wait itself sends the object on every re-check and `null` when it
ends (and the first check after a worker start sends `null`, clearing a stale one).

```json
"waiting": {
  "reason": "catalogs",
  "catalogs": ["Gaia DR3"],
  "since": "2026-11-16T03:13:41Z",
  "task_id": "6af0f7e69f9579.63231956",
  "filename": "IC 5070_Light_OIII_300_secs_2020-06-23T01-45-20_006.fits"
}
```

| Field | Rules |
|-------|-------|
| `reason` | `[a-z_]{1,20}` — `catalogs` today |
| `catalogs` | Non-empty list of at most 20 catalog names (same rules as `name`) |
| `since` | ISO 8601 date-time, not more than 5 minutes ahead of the API's clock; stored as UTC `Y-m-d H:i:s` |
| `task_id` | String of at most 64 characters, or `null` |
| `filename` | String of at most 255 characters, or `null` |

**Response 200:** `{"data": {"stored": 2, "checked_at": "2026-10-31 20:00:00"}}`

**Errors:** `400` malformed body · `503` the `AddPipelineCatalogStatus` migration has not been
run yet (the pipeline only logs it). Before `AddPipelineCatalogWaiting` has run, a report carrying
`waiting` is stored without it (logged as a warning).

The dashboard hides a stored wait once the latest check shows all of its catalogs answering (`MPC`
follows the `SkyBot` / `JPL SB Ident` lines) — the report clearing it is a single attempt and may be
lost.

---

### GET /api/v1/settings

Fetch all **user-configurable** pipeline parameters as a flat key-value map. The pipeline calls
this on startup (and optionally periodically) to pull its configuration from the central database
instead of relying on local `.env` overrides for every tunable — one place to update a threshold,
one place it takes effect from.

Only rows with `type = 'config'` are returned. Internal/system parameters (e.g.
`pipeline_last_seen_at` — the pipeline heartbeat, automatically updated by the API on every
successful authenticated request) are excluded from this response and from any future
configuration UI.

The response is a plain `{ param: value }` object — every configurable parameter stored in the
`settings` table, sorted alphabetically by name. Values are always strings (the pipeline casts to
the appropriate type on its side, same as it does with `os.getenv()` today). `API_BASE_URL` and
`API_KEY` are **not** stored — those remain local to the pipeline's own `.env`.

**Response `200 OK`:**
```json
{
  "data": {
    "ASTAP_BINARY": "/usr/local/bin/astap",
    "ASTAP_CATALOGS": "/astap/catalogs",
    "ASTAP_FOV_HINT": "0",
    "CACHE_TTL_HOURS": "1.0",
    "CHART_ENABLED": "true",
    "CHART_MAX_EPOCHS": "12",
    "CHART_STAMP_SIZE_ARCSEC": "60.0",
    "DELTA_MAG_ALERT": "0.5",
    "EDGE_MARGIN_FRAC": "0.05",
    "FITS_ARCHIVE": "/fits/archive",
    "FITS_INCOMING": "/fits/incoming",
    "FITS_REJECTED": "/fits/rejected",
    "LOG_LEVEL": "INFO",
    "MATCH_CONE_ARCSEC": "5.0",
    "...": "... all other parameters"
  }
}
```

This endpoint is read-only — there is no `PATCH`/`PUT` counterpart. Configuration updates go
directly into the `settings` table (via a future admin UI or manual SQL) and take effect on the
pipeline's next startup. To trigger a restart without manual SSH access to the observatory server,
submit a `RESTART` task (`POST /tasks {"type": "RESTART"}`) — the worker finishes its current task,
marks the `RESTART` task `COMPLETED`, and exits; Docker restarts the container and the fresh
process re-fetches settings.

---

### Statistics: common rules

Aggregated from `frames` on every request (`App\Libraries\FrameStats`); there is no stats table.

- **Light frames only:** `object` set (not blank) and `frame_type` NULL, blank, `Light` or
  `Light Frame` (any case, spaces around ignored — Ekos writes `Light Frame` when normalisation is
  off); `Dark`, `Flat`, `Bias` and anything else don't count. Every `quality_flag` counts. Deleting
  a frame or re-registering it under another object or filter changes the numbers at once.
- **One object per name, whatever the case:** `M51`, `m51` and `M51 ` (trailing space) are one
  object — the database compares them so. Every answer names it after its stored spelling with the
  most frames (a tie: the first in byte order), the same in the totals, the filters and the nights.
- **Cost:** the all-objects list and the nights read every light frame on each call (the
  `(object, obs_time)` index only helps the one-object queries) — fine at the archive's size;
  frequent callers cache (the portal keeps answers for a day).
- **Nights:** a frame belongs to the night named after the local evening it started on; the night
  runs from local noon to the next local noon. `tz` (query, optional) is the local offset
  `±HH:MM`, default `+00:00`; write `+` as `%2B` (a bare `+` arrives as a space, which is also
  accepted). Malformed → `400`.
- Times are UTC ISO 8601 (`2024-03-15T22:01:34Z`), nights `YYYY-MM-DD`, exposures seconds rounded
  to 0.1, `filter` the stored string or `null` (none).

### GET /api/v1/stats/objects

Every object with light frames: totals, nights and the per-filter breakdown.

| Parameter | Description |
|-----------|-------------|
| `object` | Optional partial-match filter on object name |
| `tz` | Local offset the nights are cut in, `±HH:MM` |

**Response `200 OK`** — sorted by object name; `filters` / `by_filter` alphabetical with the
unfiltered entry (`"(unfiltered)"` / `null`) last:
```json
{
  "data": [
    {
      "object": "M_51",
      "total_frames": 150,
      "total_exposure_sec": 18000.0,
      "total_exposure_hours": 5.0,
      "filters": ["L", "R", "(unfiltered)"],
      "nights": 12,
      "first_obs_time": "2024-01-15T20:30:00Z",
      "last_obs_time": "2024-03-15T22:01:34Z",
      "first_night": "2024-01-15",
      "last_night": "2024-03-15",
      "by_filter": [
        { "filter": "L", "frame_count": 50, "total_exposure_sec": 6000.0 },
        { "filter": null, "frame_count": 3, "total_exposure_sec": 90.0 }
      ]
    }
  ]
}
```
Returns `{"data": []}` when there are no light frames. `total_exposure_hours` is rounded to 2 decimals.

**Errors:** `400` bad `tz`

---

### GET /api/v1/stats/objects/{object}

One object — any stored spelling of `{object}` (case and spaces around ignored): summary, per-filter
breakdown and the optical train most of its frames share. `object` in the answer is the
representative stored spelling, not the requested one. Query: `tz` as above.

The path segment is URL-decoded by the framework (twice — a literal `%` doesn't survive) and its URI
rules refuse `/`, `+`, `(`, `)`, `,` in a path, so comet and minor-planet names (`C/2023 A3`,
`Haumea_(2003_EL61)`) can't be asked this way: use `GET /stats/object?name=` below, which takes any
name and answers the same.

**Response `200 OK`:**
```json
{
  "object": "M_51",
  "summary": {
    "total_frames": 150,
    "total_exposure_sec": 18000.0,
    "total_exposure_hours": 5.0,
    "nights": 12,
    "first_obs_time": "2024-01-15T20:30:00Z",
    "last_obs_time": "2024-03-15T22:01:34Z",
    "first_night": "2024-01-15",
    "last_night": "2024-03-15"
  },
  "by_filter": [
    {
      "filter": "L",
      "frame_count": 50,
      "total_exposure_sec": 6000.0,
      "avg_fwhm": 2.8,
      "avg_airmass": 1.15,
      "first_obs_time": "2024-01-15T20:30:00Z",
      "last_obs_time": "2024-03-15T22:01:34Z"
    }
  ],
  "optics": {
    "focal_length_mm": 1000, "aperture_mm": 250, "width_px": 4656, "height_px": 3520,
    "binning": 1, "scale_arcsec_px": 0.78, "pixel_size_um": 3.76, "frames": 140
  },
  "position": { "ra": 202.4696, "dec": 47.1952, "obs_time": "2024-03-15T22:01:34Z" }
}
```
`avg_fwhm`/`avg_airmass` are rounded to 2 decimals. `optics` is the (`focal_length_mm`,
`aperture_mm`, `width_px`, `height_px`, `binning_x`) group with the most light frames that have a
focal length (a tie goes to the setup used last); `scale_arcsec_px` = average `fov_deg` × 3600 /
the longer of `width_px`/`height_px`, `pixel_size_um` = scale × focal length / 206.265 (the binned
pixel), both rounded to 2 decimals, `null` when not derivable. `optics` is `null` when no frame has
a focal length.

`position` is the centre of the object's latest light frame, degrees (J2000), with that frame's
`obs_time` — where the telescope pointed last, the only position there is for a comet or a minor
planet (the portal's `objects:archive-sync` creates an object from it when SIMBAD has none).

**Errors:** `400` bad `tz`; `404` the object has no light frames

---

### GET /api/v1/stats/object

`GET /api/v1/stats/object?name=<name>[&tz=±HH:MM]` — exactly `GET /stats/objects/{object}`, with
the name as a query parameter (URL-encoded once, e.g. `name=C%2F2023%20A3`), so any name works.
Same body, same `404`. The astronomy portal uses this form.

**Errors:** `400` `name` missing or blank, bad `tz`; `404` the object has no light frames

---

### GET /api/v1/stats/nights

Observing nights with light frames, newest first, with the objects shot (by name; each object named
after its spelling with the most frames over the requested nights).

| Parameter | Description |
|-----------|-------------|
| `from` | First night, `YYYY-MM-DD` (years 1000–9998), inclusive (optional) |
| `to` | Last night, `YYYY-MM-DD` (years 1000–9998), inclusive (optional) |
| `tz` | Local offset the nights are cut in, `±HH:MM` |

**Response `200 OK`:**
```json
{
  "data": [
    {
      "night": "2024-03-15",
      "total_frames": 40,
      "total_exposure_sec": 4800.0,
      "objects": [ { "object": "M_51", "frame_count": 30, "total_exposure_sec": 3600.0 } ]
    }
  ]
}
```

**Errors:** `400` bad `tz`, `from` or `to`

---

## Implementation Notes

**Cone search / sky-coverage math** lives in `app/Libraries/SkyMath.php`, shared by every
endpoint above that searches by sky position (`sources/near*`, `frames/covering*`). Each does a
cheap bounding-box pre-filter on an indexed column (fast, uses the index), then an exact
`haversineArcsec()` filter in PHP. The bounding box itself accounts for two things a naive
`ra BETWEEN ra-Δ AND ra+Δ` gets wrong:
- **Declination-scaled RA margin** (`raMargin()`) — a fixed angular radius spans more RA degrees
  as `|dec|` grows (meridians converge toward the poles).
- **The RA=0°/360° seam** (`raRanges()` / `combinedRaRanges()`) — a query near RA=0 must also
  match sources near RA=360, which a plain `BETWEEN` silently misses.
- **Frame coverage radius** (`coverageRadiusArcsec()`) — a frame covers a point within its
  half-diagonal, derived from `fov_deg` (the longest axis) and the `width_px`/`height_px` aspect
  ratio. The bounding-box margin (`MAX(fov_deg)`) is wider than any frame's radius
  (`fov_deg × √2 / 2` at most), so the pre-filter never drops a frame the exact test would keep.

**Batch response key typing.** `.../near/batch`, `.../covering/batch`, and `.../tracks/batch`
return `results` as a JSON **object** keyed by position index or source id (e.g.
`{"0": [...], "1": [...]}` or `{"<source_id>": [...]}`), never a JSON array — even though PHP
internally re-canonicalizes purely-numeric string keys back to a sequential array. The controllers
explicitly cast to `(object)` before encoding to guarantee this. Client code should always index
`results` by key (`results["0"]`, `results[source_id]`), not assume array order.
