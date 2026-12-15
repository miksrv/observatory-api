# Changelog

## 1.9.0

### Minor Changes

- Database: the `frame_sources` table is dropped (it repeated every `(frame_id, source_id)` pair of `source_observations`: 18.8 M rows, about 7 GB), and so are three `source_observations` indexes the composite ones already cover (`idx_srcobs_source`, `idx_srcobs_frame`, `idx_srcobs_time`, about 3–4 GB). No data is lost: a frame's sources, a source's frames, frame deletion and source merging now read `source_observations`. Migration `DropFrameSourcesAndRedundantIndexes`: run `php spark migrate` right after the deploy, with no pipeline task running (both changes are near-instant)
- Sources: `source_observations.forced` stores whether a row is forced photometry at a catalog position rather than a detection; `POST /frames/{id}/sources` accepts `forced` and `GET /frames/{id}/sources` returns it (sent by observatory-pipeline 1.9.0). Migration `AddForcedToSourceObservations` (an instant column add): run `php spark migrate` right after the deploy — until then every `POST /frames/{id}/sources` fails and the pipeline re-queues its frames
- Sources: `php spark observations:purge-forced` deletes the forced Gaia rows without a magnitude that pipelines before 1.8.2 wrote on every narrowband frame (an old forced row is recognised by `elongation = 1`), frame by frame in small transactions, then purges sources left with no observation and recomputes the rest's counts. A source with an anomaly, a review or a chart keeps all its rows. Run `--dry-run` first, and only while no pipeline task is running (stop the workers or let the queue drain)
- API: `GET /sources/near`, `GET /frames/covering` and `GET /sources/{id}/track` are removed; the pipeline has used their batch versions for a long time and the website never called them

### Patch Changes

- /ui/charts: a chart's source position is looked up per listed chart instead of grouping every observation in the table on each page load and page count
- Tests: the near/batch time-cap test uses a 10 ms cap, so a warm cache no longer lets the query finish in time

## 1.8.0

### Minor Changes

- Reviews: marking an anomaly reviewed (/ui/anomalies, /ui/charts) now requires a label picked from a list of 39 («Горячий пиксель», «Астероид», «Остаток вычитания звезды», …) — the classes for a future real/bogus classifier; the text field stays as an optional comment. Both lists show the label, then the comment; the «Проверенные» tab filters by label (reviews made before this have none: «Без метки»). Migration `AddAnomalyReviewLabel` (`anomaly_reviews.label` + index): run `php spark migrate` after the deploy — until then marking anything reviewed fails

### Patch Changes

- Sources: `POST /frames/{id}/sources` saves a frame's sources set-wise, 500 per transaction, in a few statements each instead of four or five per source — a frame of 5 000–5 500 sources (about 20 000 statements) ran past the hosting's 30 s execution limit on every attempt; the same frame now takes under 100. Matching, counting, `source_ids` and the reconciliation are unchanged; the call also asks for a 120 s time limit where the hosting allows it
- Sources: frames left with two sets of sources by those failed calls (the old set plus part of a new one, status still `OK`) are cleaned up by the next successful save of the frame — re-ANALYZE them once this release is deployed
- Frames: retracting sources (re-analysis) and deleting a frame purge orphaned sources set-wise instead of one source at a time
- Logs: a request whose URI has disallowed characters (`/.env`, `*.sql`, `$(pwd)` — vulnerability scanners) still gets `400` but is no longer logged as `CRITICAL`
- Dependencies: CodeIgniter 4.7.6 → 4.7.7 (it pins laminas-escaper to 2.18, so that goes 2.19.0 → 2.18.0); dev: PHPUnit 13.4.7 → 13.5.2

## 1.7.0

### Minor Changes

- API keys: read-only clients — `php spark pipeline:create <name> --reader` issues a key that may only call `GET /frames`, `GET /frames/{id}` and `GET /stats/*` (anything else is `403 Forbidden`); a reader owns no frames, claims no tasks, gets no `RESTART`, is hidden from the web UI's pipeline lists and doesn't write the legacy `pipeline_last_seen_at`. `pipeline:list` shows a Role column. Made for the astronomy portal (requires it to be configured with such a key: astronomy-portal 4.19.0)
- Statistics: aggregated from `frames` on every request instead of the `object_stats` table, which was only ever incremented and drifted when frames were deleted or re-registered under another object or filter; only light frames count (an object, `frame_type` NULL, blank, `Light` or `Light Frame`, any case) — calibration frames that carried an object name no longer inflate the numbers; spellings differing by case or trailing spaces (`M51`, `m51 `) are one object, named after its most-used spelling. `php spark recalculate:object-stats` is gone
- Statistics: `GET /stats/objects` adds `nights`, `first_night`, `last_night` and `by_filter` per object; `GET /stats/objects/{object}` adds nights to `summary`, `optics` (the optical train most frames share: focal length, aperture, size, binning, plate scale and pixel size from the solved field) and `position` (the centre of the latest light frame); new `GET /stats/nights?from=&to=` — frames, exposure and objects per observing night; new `GET /stats/object?name=` — the object detail for any name (comets like `C/2023 A3` can't go in a path), the form the portal uses; the path form no longer URL-decodes the name a second time. Nights are cut at the local noon of the new `tz` parameter (`±HH:MM`)
- Frames: `GET /frames` takes `light=1` (light frames only) and `view=compact` (only what an observing log needs) and returns `total`, the number of matching frames, for paging
- Migration `ReaderKeysAndStatsFromFrames` (adds `pipelines.role` and the `frames (object, obs_time)` index, drops `object_stats`; can be re-run after a partial failure): run `php spark migrate` after the deploy — until then `/stats/*` works but the reader role does not exist yet, so the portal's key can't be issued; deploy and migrate this release before astronomy-portal 4.19.0. Rolling it back revokes every reader key (without the role it would pass as a pipeline key); issue the portal a new one after migrating again

## 1.6.1

### Patch Changes

- Web UI: «Аномалии» in the sidebar carries a red badge with the alerts not yet reviewed — marking one «ничего интересного» takes it off the count
- Platform: requires PHP 8.4 or newer (`composer.json`, deploy build, Docker image); the hosting must run PHP 8.4+ before this release is deployed
- Dashboard: a server holding a frame until a catalog answers again shows «Ждёт Gaia DR3 · с …» on its card — `POST /pipelines/catalogs` takes `waiting` (absent = keep, `null` = clear; requires observatory-pipeline 1.7.1). Migration `AddPipelineCatalogWaiting`: run `php spark migrate` after the deploy — until then the catalog check is stored without the wait
- Sources: `POST /sources/near/batch` stops its history query after 25 s (reading the rows included) and answers `503` — a query the pipeline had timed out on kept running beside its retry; on 2026-10-28 and 2026-11-05 the piled-up queries were killed by the hosting and then exhausted its connections, failing every request for minutes
- Dependencies: CodeIgniter 4.7.4 → 4.7.6 (security fixes, among them SQL injection in named query bindings and mass assignment in `Model::replace()`); dev: PHPUnit 10 → 13
- Web UI: the frames page no longer scrolls sideways as a whole — the closed filters panel was widening it; only the table scrolls
- Web UI: the frames list hides its «Pipeline» column and filter while only one pipeline is registered
- Web UI: the dashboard opens straight on its cards — the «Обзор» heading and its buttons are gone
- Web UI: the dashboard's «Кадры» card shows either «зарегистрировано FITS» or, in red, how many frames have processing errors — one line, so it no longer stretches the row

## 1.6.0

### Minor Changes

- Frames: `POST /frames` takes the analysis outcome beyond QC as `processing` — `OK` / `DEGRADED` / `FAILED` / `SKIPPED`, the issues (a catalog that did not answer, no zero point, no plate solve, a step that raised), each catalog's outcome, the zero point and the subtraction reference count — stored on the frame (migration `AddFrameProcessing`: run `php spark migrate` right after the deploy — until then `POST /frames` fails and no frame can be registered) and echoed by `GET /frames` (requires observatory-pipeline 1.7.0 to be filled in; frames registered earlier show «нет данных» until re-analysed)
- Web UI: the frames list has an «Обработка» column and filter — «С проблемами» lists the frames to re-run `ANALYZE` on, and the dashboard counts them
- Web UI: the frames list keeps only the «Объект» filter in its bar; every other filter is in a side panel opened by «Фильтры» and applied with «Применить». Applied filters show as badges after «Объект» — a badge opens the panel, its × drops that filter
- Web UI: a catalog preview (PREVIEW_CATALOG_MATCH) card links to its frame, and «Удалить кадры» in the charts gallery queues DELETE_FRAME for the frames of the checked previews — a frame seen bad in its preview is deleted from there; «Удалить графики» deletes checked previews too
- Frames: a deleted frame takes its catalog previews with it (rows and images) — they used to stay in the gallery for good
- Web UI: the frames, sources, anomalies, charts and tasks pages give the whole content area to the list — no page heading, gutter or frame
- Web UI: task types are shown by name («Анализ кадра», «Поиск аномалий», «Превью каталога», …) in the task lists, the task page, the dashboard, the task type choice and the messages; the API value stays in tooltips and on the task page

### Patch Changes

- Web UI: the frames list can be searched by any part of the file name (also honoured by «select every frame matching the filter»)
- Web UI: the sources search by `catalog_id` matches `_` and `%` literally instead of as wildcards

## 1.5.0

### Minor Changes

- Web UI: the dashboard calls pipelines "processing servers"
- Web UI: a pipeline card shows its online catalogs as compact chips (response time inside, ≥ 5 s in amber, errors on hover)
- Web UI: the dashboard's all-time task bar is gone; the recent tasks panel shows live counters instead (in queue, running, failed)
- Web UI: the anomalies list shows when each group's anomalies reached the database (first and latest) and can be sorted by the latest, so sources with fresh detections come first
- Web UI: an anomaly group links to the frames its anomalies were found on (new `source_id` filter on the frames list), so they can be re-run or deleted from there

## 1.4.1

### Patch Changes

- Pipelines: a pipeline reports whether each online catalog it uses (Simbad, Gaia, VizieR, SkyBot, JPL, …) answers with `POST /pipelines/catalogs`; the dashboard shows the list in the pipeline's card with response times, the error of an unreachable one on hover, and marks a check older than an hour as out of date — stored in `pipelines.catalog_status` (migration: run `php spark migrate` on the hosting by hand after deploying; until then the endpoint answers 503 and nothing else is affected) (sent by observatory-pipeline 1.6.3)

## 1.4.0

### Minor Changes

- Web UI: anomalies can be marked «Проверено» with a note — from the charts gallery (checked charts: every current anomaly of those sources) or the anomalies list. A reviewed anomaly leaves the default anomalies list («Не проверенные»; «Проверенные» and «Все» tabs show the rest, «Снять отметку» undoes it) and the dashboard's anomaly and alert counts. The mark is kept in a new `anomaly_reviews` table keyed by frame, source and anomaly type, so it survives `DETECT_ANOMALIES` and `ANALYZE` re-runs; a later anomaly of the same source (another frame or type) comes in unreviewed — run `php spark migrate` on the hosting by hand after deploying
- Web UI: on the anomalies list a group's count is the selected tab's, while its actions (charts, delete, review) cover all of its anomalies; Enter in the review note presses «Проверено»; a page restored with the back button no longer sends the next action to the previous button's address
- Web UI: the charts gallery deletes the checked sources' charts in one go («Удалить графики»; their anomalies and review marks stay), shows on each source chart whether its anomalies are reviewed, and filters by that

## 1.3.1

### Patch Changes

- Sources: `POST /sources/near/batch` streams the matching observations instead of loading the whole search box into memory, so heavily observed fields (M51, ~300 frames) no longer exhaust PHP's 256 MB `memory_limit`; the response is unchanged (a read that fails midway is a 500, never a truncated 200)
- Sources: a retried `POST /frames/{id}/sources` running alongside the first call for the same frame (observatory-pipeline before 1.4.1 retried after a 30 s timeout) no longer fails with 500 "Duplicate entry … uk_srcobs_frame_source / uk_frame_source": calls for one frame are serialized, the observation and link writes are atomic upserts and `observation_count` is still bumped once; sources are written in transactions of 50 instead of one autocommit per statement, retried on a deadlock / lock wait timeout with another pipeline
- Settings: `STAR_FWHM_MIN_ARCSEC` becomes `STAR_FWHM_MIN_PX` (1.2 px) and `NARROWBAND_FILTERS` gains the multi-band OSC filters (`LeNhance,LeXtreme,LuLtimate,NBZ,QuadBand,TriBand,DuoBand`), matching observatory-pipeline; an operator-edited filter list or an existing `STAR_FWHM_MIN_PX` row is left alone — run `php spark migrate` on the hosting by hand after deploying
- Web UI: the frames list filters by QC — «OK», «Не OK» or one flag
- Web UI: with a whole page of frames checked, the selection bar offers «Выбрать все N кадров по фильтру» — the task then covers every frame matching the filter across pages (at most 5000), still split per owning pipeline; the delete confirmation states N
- Tasks: a task and its items are created in one transaction, so a worker can never claim a task whose items are still being inserted

## 1.3.0

### Minor Changes

- Pipelines: the version a pipeline reports in the `X-Pipeline-Version` header is stored with its heartbeat (`pipelines.version`, migration) and shown beside the pipeline's name on the dashboard and in `php spark pipeline:list` (sent by observatory-pipeline 1.4.0)

## 1.2.0

### Minor Changes

- Tasks: a task item can be reported `RUNNING` via `POST /tasks/{id}/items/progress` while the pipeline works on it; it never counts as done and a late `RUNNING` never reopens a `DONE`/`FAILED` item; migration adds the status (needed by observatory-pipeline 1.3.0)
- Web UI: the task page marks the item being processed as «обрабатывается»

## 1.1.0

### Minor Changes

- Web UI: sign-in with the account from `.env` (`ui.username`, `ui.password` — set both before deploying, or nobody can sign in); idle sign-out, a lock after repeated wrong passwords, CSRF on every form; `php spark ui:password` hashes the password
- Web UI: redesigned as a permanent console — overview of pipelines, tasks and alerts, selection bars for creating tasks, a chart gallery with a viewer, settings by group, day / night / red themes, phone layout; no Bootstrap
- Web UI: the sidebar shows the running version, read from `CHANGELOG.md`, which the deploy now uploads too
- Web UI: frames, sources, anomalies and charts sort by their columns and are paged, so every row is reachable — the row limit is gone, and anomalies are no longer cut off at the latest 500

### Patch Changes

- Deploy: GitHub Actions uploads the API to the shared hosting over FTP on every push to `main`; `.env` on the hosting is never overwritten
- Web UI: deleting anomalies also deletes their sources' GIF charts from disk

## 1.0.0

### Major Changes

- API: REST API for observatory-pipeline with API-key authentication
- Frames: registration with observation, instrument and quality metadata; re-analysis of a file updates its frame instead of duplicating it
- Sources: catalogue of detected objects with per-frame photometry history, matched by catalog identity or position
- Anomalies: stored per frame with an alert flag; a re-run replaces the frame's previous results
- Sky queries: historical sources near a position and frames covering a position, single and batch
- Charts: source tracks and finder chart storage (PNG and GIF), one chart per style
- Tasks: job queue for analysis, anomaly detection, charts, catalog preview, frame deletion and restart, with per-item progress
- Settings: pipeline configuration stored in the database and served to the pipeline
- Statistics: per-object frame count, total exposure and image quality
- Debug UI: frames, sources, tasks, charts, anomalies and settings pages; create tasks from a selection, merge sources
