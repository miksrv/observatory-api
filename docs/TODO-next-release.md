# TODO for the next release: database size

The database is about 19 GB. Almost all of it is two tables (phpMyAdmin, 2026-12-11):

| Table | Rows | Data | Indexes |
|---|---|---|---|
| `source_observations` | 18.8 M | 3.0 GB | 8.9 GB |
| `frame_sources` | 18.8 M | 2.1 GB | 5.1 GB |
| `sources` | 0.8 M | 0.1 GB | 0.1 GB |

`data_free` is ~5 MB per table, so `OPTIMIZE TABLE` gains nothing. Even small queries on
`source_observations` in phpMyAdmin end with `#2006 MySQL server has gone away`.

Changing the API contract is fine: the pipeline and the website will follow.

## 1. Drop `frame_sources` (about 7 GB, no data lost): done in 1.9.0

It holds only `(frame_id, source_id)` pairs, and `source_observations` has exactly the same pairs
(same row count, same unique key `uk_srcobs_frame_source`). Every read can use
`source_observations` instead:

- `FrameSourceModel::getSourceIdsForFrame()` (used by `FrameModel` frame delete,
  `Api/V1/FramesController.php` source re-POST) → `source_observations WHERE frame_id = ?`
  (served by `uk_srcobs_frame_source`).
- `FrameSourceModel::getFrameIdsForSource()` and the re-link step in `SourceModel` merge
  (Step 2a) → not needed: the merge already re-points `source_observations`.
- Writes to drop: `FrameSourcesSaver` (`linkSourcesToFrame()`, `unlinkSourcesFromFrame()`).

Then remove `FrameSourceModel`, its tests, and the table from `docs/DATABASE.md`.
Migration: `DROP TABLE frame_sources` (instant).

## 2. Drop redundant indexes on `source_observations` (about 3–4 GB, no data lost): done in 1.9.0

| Index | Why it can go |
|---|---|
| `idx_srcobs_source (source_id)` | prefix of `idx_srcobs_lightcurve (source_id, obs_time)` |
| `idx_srcobs_frame (frame_id)` | prefix of `uk_srcobs_frame_source (frame_id, source_id)` |
| `idx_srcobs_time (obs_time)` | no query filters on `obs_time` without `source_id` |

The foreign keys stay valid: each still has an index that starts with its column. Check with
`EXPLAIN` that the light-curve, track, history (`near/batch`), orphan purge and frame queries
still use an index after the drop.

Rewrite `Web/ChartsController.php:90` before dropping `idx_srcobs_source`: it takes the latest
observation with `MAX(id) ... GROUP BY source_id` over the whole table. Scope it to the
`source_id`s of the page, ordered by `obs_time`.

`DROP INDEX` is an in-place, near-instant change in MariaDB. Run the migration with no tasks running.

## 3. Delete forced Gaia rows without a magnitude (several GB): done in 1.9.0 (`php spark observations:purge-forced`, plus the `forced` column)

Pipeline before 1.8.2 forced photometry at every Gaia position even on frames without a zero
point (narrowband, 8-bit, failed calibration). Those rows have no `mag` and only repeat the
catalog position. One Ha frame of NGC6992 had about 16 000 of them out of 18 000.
Narrowband is 37% of the frames. Pipeline 1.8.2 (deployed 2026-12-11) no longer writes them.

How to recognise them: `sources.catalog_name = 'Gaia DR3'`, `mag IS NULL`, `elongation = 1`
(the pipeline writes a constant 1.0 for forced rows; detected sources have a measured value).
Check the rule on a few frames first.

How to delete: a `php spark` command that goes frame by frame (the delete by `frame_id` uses the
unique key), in small chunks, so no single query runs long. After each frame, purge orphaned
sources (`SourceModel::purgeOrphaned()`) and update `observation_count`,
`first_observed_at`, `last_observed_at` of the sources it touched.

Alternative without new code: re-ANALYZE the narrowband frames with pipeline 1.8.2 (about
2 800 frames at ~4 min each, so about 8 days of worker time).

## 4. Later, optional: `BIGINT` primary key on `source_observations`

Every secondary index stores a copy of the primary key: `id CHAR(24)` (`uniqid()`), 24 bytes
per entry. `BIGINT UNSIGNED AUTO_INCREMENT` is 8 bytes. That shrinks every index noticeably.
Observation ids are not part of any contract the pipeline reads. This rebuilds the whole table,
which may not finish on shared hosting: do it after steps 1–3, when the table is smaller.
