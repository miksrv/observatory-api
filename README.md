# Observatory API

REST API server — the central persistence layer for the [Observatory FITS Analysis Pipeline](https://github.com/miksrv/observatory-pipeline).

Built with **CodeIgniter 4 / PHP**, database — **MariaDB**.

---

## Architecture

```
[Observatory Server]                    [Cloud Hosting — this repo]
┌─────────────────────────┐            ┌──────────────────────────┐
│  observatory-pipeline   │            │  CodeIgniter 4 API       │
│  (Python)               │  HTTPS +   │  ┌────────────────────┐  │
│                         │──API Key──▶│  │  REST endpoints    │  │
└─────────────────────────┘            │  └────────────────────┘  │
                                       │             │            │
                                       │  ┌──────────▼─────────┐  │
                                       │  │  MariaDB           │  │
                                       │  └────────────────────┘  │
                                       └──────────────────────────┘
```

- The pipeline (`observatory-pipeline`) is the only client that writes, and has no direct database access
- The API owns the MariaDB schema and manages all data
- The astronomy portal reads frames and statistics through this same API with a read-only key (see Authentication)

---

## Requirements

- **PHP 8.4+** with extensions: `intl`, `mbstring`, `json`, `mysqlnd`
- **Composer**
- **Docker + Docker Compose** (for MariaDB)

---

## Installation & Setup

### 1. Clone the repository and install dependencies

```bash
git clone <repo-url>
cd observatory-api
composer install
```

### 2. Configure the environment

```bash
cp env .env
```

Edit `.env`:

```ini
CI_ENVIRONMENT = development

app.baseURL = 'http://localhost:8080'

database.default.hostname = localhost
database.default.database = db
database.default.username = user
database.default.password = password
database.default.DBDriver = MySQLi
database.default.port     = 3306

# Initial pipeline API key. `php spark migrate` registers it once as pipeline `default`;
# after that keys are managed with `php spark pipeline:*` (see Authentication) and this value
# is no longer read.
app.apiKey = your-secret-api-key-here

# Web UI account (see Web UI). Without both, /ui accepts no sign-in.
ui.username = operator
ui.password = 'a-long-password'
```

### 3. Start the database (Docker)

```bash
docker compose up -d
```

This starts a MariaDB 10.5.8 container with the following settings:

| Parameter | Value    |
|-----------|----------|
| Host port | 3306     |
| Database  | db       |
| User      | user     |
| Password  | password |
| Root pw   | password |

`docker-compose.yml` currently only defines the MariaDB service — the CodeIgniter app itself runs
via `spark serve` below rather than its own container. Add an app service to `docker-compose.yml`
when one is needed (e.g. for a production Apache/Nginx + PHP-FPM setup).

### 4. Run migrations

```bash
php spark migrate
```

### 5. Start the dev server

```bash
php spark serve
```

The API will be available at: `http://localhost:8080/api/v1`, the web UI at `http://localhost:8080/ui`.

---

## Web UI

`/ui` is the operator console for the pipelines: their status and current task, frames, sources,
anomalies, charts, the task queue and the pipeline settings. Tasks are created from a selection of
frames, sources or anomalies and go to the pipeline holding the files they need. It is
server-rendered (`app/Controllers/Web`, `app/Views/web`) with its own stylesheet and script in
`public/assets/ui` — no build step, no framework. Day, night and red (night-vision) themes.

**Sign-in.** One account, from `.env`:

```ini
ui.username = operator
ui.password = '$2y$12$…'   # a hash from `php spark ui:password`, or the password itself
```

| Setting | Default | |
|---|---|---|
| `ui.username`, `ui.password` | — | both required; without them nobody can sign in |
| `ui.idleMinutes` | `120` | sign the browser out after this long without a request (keep ≤ `session.expiration`, 7200 s) |
| `ui.maxFailures` | `5` | wrong passwords from one address within `ui.lockMinutes`… |
| `ui.lockMinutes` | `15` | …lock that address for this long |

Prefer a hash: `php spark ui:password` asks for the password twice and prints the `ui.password`
line (keep the single quotes — the hash contains `$`). Changing either value in `.env` signs every
browser out. Every form carries a CSRF token, sign-ins are logged (`writable/logs`), and UI pages
are sent `no-store` and never framed. Serve it over HTTPS only.

---

## Production Deployment

Production runs on shared hosting at **https://observatory.miksoft.pro**, deployed by GitHub
Actions (`.github/workflows/deploy.yml`) on every push to `main` that touches the app (docs,
tests and Docker files are ignored), or by hand from the Actions tab (*Run workflow*;
its *debug* option logs the full transfer dialog).

The workflow installs Composer dependencies without dev packages and uploads over FTP (TLS) into the
root of a dedicated hosting account (jino), which is the site's document root. The root `.htaccess` routes
every request into `public/`, so `app/`, `vendor/`, `writable/` and `.env` are never served.

| Path on the hosting | On each deploy |
|---|---|
| `app/`, `vendor/` | mirrored, stale files deleted |
| `public/`, `writable/` | uploaded, nothing deleted (`writable/uploads` holds the pipeline's charts) |
| `.htaccess`, `spark` | overwritten |
| `.env` | **never touched** — maintained by hand on the hosting |

Repository settings (*Settings → Secrets and variables → Actions*):

| Name | Kind | Value |
|---|---|---|
| `FTP_HOSTNAME` | secret | the bare FTP host — not `sftp://…:2222`: that port is unreachable from GitHub's runners |
| `FTP_USERNAME` | secret | the account whose root is the site's document root |
| `FTP_PASSWORD` | secret | its password |
| `APP_URL` | variable | `https://observatory.miksoft.pro` — enables the post-deploy smoke test of `GET /` |

**First deployment:** after the first run, create the database and `.env` on the hosting
(`CI_ENVIRONMENT = production`, `app.baseURL`, `database.default.*`, `app.apiKey` — the
migrations register that key as pipeline `default` — and `ui.username` / `ui.password` for the
web UI), then run the migrations. The workflow
does not run migrations: the hosting has no shell, so run them by hand after every release that
adds one (its `CHANGELOG.md` line says so).

## Authentication

Every request from the pipeline must include:

```
X-API-Key: <secret>
Content-Type: application/json
Accept: application/json
```

Invalid or missing key → `401 Unauthorized`.

Every pipeline (one per observatory server, each keeping its FITS files locally) has its **own**
key, which is also how the API knows who is calling: frames are recorded as owned by the pipeline
that registered them, and tasks for them are claimable only by that pipeline. Keys are stored only
as SHA-256 hashes and managed on the API host:

```bash
php spark pipeline:create observatory-b   # prints the key once → that server's API_KEY
php spark pipeline:list                   # status, last seen, frames, queue
php spark pipeline:rotate <name>          # replace a key (old one stops working)
php spark pipeline:revoke <name>          # disable a server
php spark pipeline:rename <name> <new>
```

In Docker, prefix with `docker compose exec <api-service>`. The web UI's overview (`/ui`) lists
every pipeline with its online status, current task and queue. See
[`docs/API.md`](docs/API.md) → Authentication.

**Read-only clients.** A website that only shows the archive (the astronomy portal) gets a reader
key instead — it may read frames and statistics (`GET /frames`, `GET /frames/{id}`,
`GET /stats/*`), anything else is `403`, and it is not shown or treated as a pipeline:

```bash
php spark pipeline:create astronomy-portal --reader   # prints the key once → the portal's observatoryApi.key
```

`pipeline:list` shows it with role `reader`; `pipeline:rotate` / `pipeline:revoke` work as for a
pipeline. Keep the key on the client's server: never send it to a browser.

---

## Endpoints

Base URL: `/api/v1`

### Frames

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/frames` | Register a new FITS frame |
| `POST` | `/frames/{id}/sources` | Save sources for a frame |
| `POST` | `/frames/{id}/anomalies` | Save anomalies for a frame |
| `GET` | `/frames/covering` | Frames covering a sky point |
| `POST` | `/frames/covering/batch` | Batch version for multiple positions |
| `GET` | `/frames` | List frames (object, dates, `light=1`, `view=compact`, paged with `total`) |
| `GET` | `/frames/{id}` | A single frame's full record |

### Sources

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/sources/near` | Cone search for sources |
| `POST` | `/sources/near/batch` | Batch cone search over historical observations |
| `GET` | `/sources/{id}/observations` | Observation history for a source |
| `GET` | `/sources/{id}/frames` | Frames containing a source |
| `GET` | `/sources/{id}/track` | Per-epoch position track for a source's finder chart |
| `POST` | `/sources/tracks/batch` | Batch version of `.../track` for multiple sources |
| `POST` | `/sources/{id}/chart` | Upload/replace a source's finder-chart PNG |
| `GET` | `/sources/{id}/chart.png` | Fetch a source's stored finder-chart PNG |

### Settings

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/settings` | Fetch all pipeline configuration parameters |

### Statistics

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/stats/objects` | Every object: frames, exposure, nights, per filter |
| `GET` | `/stats/objects/{object}` | One object: by filter, nights, optical train |
| `GET` | `/stats/object?name=` | The same, for any name (`C/2023 A3`) |
| `GET` | `/stats/nights` | Observing nights: frames, exposure and objects per night |

Statistics count light frames only and are aggregated from `frames` on request; nights are cut at
the local noon of the `tz` parameter (`±HH:MM`).

Full request/response reference (with examples) for every endpoint above, plus error codes and
the anomaly-type table, lives in **[`docs/API.md`](docs/API.md)** — that file is the single
source of truth for the API contract.

---

## Database Schema

All tables use `CHAR(24)` primary keys generated via `uniqid('', true)` (no auto-increment),
except `settings` which uses a plain auto-increment `INT` PK.

| Table | Purpose |
|-------|---------|
| `frames` | Metadata for each FITS frame |
| `sources` | Catalog of unique celestial objects (matched by catalog identity, not position) |
| `source_observations` | Photometric measurements per epoch (light curves + per-epoch positions) |
| `anomalies` | Classified anomalies per frame |
| `source_charts` | Current finder-chart PNG metadata per source (image bytes live on disk) |
| `settings` | Pipeline configuration parameters (key-value pairs, seeded with defaults) |

Full column-by-column reference, indexes, foreign keys, and the ER diagram live in
**[`docs/DATABASE.md`](docs/DATABASE.md)** — the single source of truth for the schema.

---

## CLI Commands

```bash
# Apply database migrations
php spark migrate

# Register a pipeline / a read-only client (prints its key once)
php spark pipeline:create <name> [--reader]

# Hash a password for the web UI's ui.password
php spark ui:password

# Delete old forced Gaia photometry rows without a magnitude, frame by frame (count first)
php spark observations:purge-forced --dry-run
php spark observations:purge-forced [--frame <frame_id>] [--offset <frames>] [--limit <frames>]

# Start the dev server
php spark serve
php spark serve --host 0.0.0.0

# Run tests
vendor/bin/phpunit
```

---

## Tests

Feature tests are located in `tests/Feature/`. Every endpoint has test coverage.

The suite runs against a **separate, throwaway database** — the feature tests empty every
application table in `setUp()`, so they must never point at the working `db`. The test
connection is the `tests` group (`database.tests.*` in `.env`, `db_test` by default), and
`Tests\Support\DatabaseTestCase` refuses to run unless that database's name ends in `_test`.
Create and migrate it once (the MariaDB container only creates `db`):

```bash
docker compose exec observatory-api sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" \
  -e "CREATE DATABASE db_test CHARACTER SET utf8mb4; GRANT ALL PRIVILEGES ON db_test.* TO \"user\"@\"%\";"'
php spark migrate -g tests
vendor/bin/phpunit
```

After adding a migration, run `php spark migrate -g tests` again so `db_test` keeps up.

⚠ Check where it went: on a development setup (`CI_ENVIRONMENT = development` in `.env`)
`migrate -g tests` was seen writing to the `default` database (`db`) — its `migrations` rows and
the settings seed — and stopping on a duplicate key. If that happens, bring `db_test` up by
copying the migrated working schema into it instead:
`mysqldump --no-data db | mysql db_test` plus the `settings` and `migrations` rows
(`mysqldump --no-create-info db settings migrations | mysql db_test`).

---

## Related Repositories

- [`observatory-pipeline`](../observatory-pipeline) — Python pipeline, the primary API client
