# Docker Compose deployment

Single-host skeleton for AI Industry: nginx + php-fpm Laravel app + queue worker + scheduler +
PostgreSQL 16 + [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (both S3-compatible object storage).
No Redis: sessions, cache and queues use PostgreSQL.

## Services

| Service | Image / build | Purpose | Host port |
|---------|---------------|---------|-----------|
| `nginx` | `nginx:1.30-alpine` | Serves `public/`, proxies PHP to `app:9000` | `127.0.0.1:${APP_PORT:-8000}` |
| `app` | `docker/Dockerfile` (php:8.5-fpm-alpine) | Laravel php-fpm; runs `php artisan migrate --force` on start | internal `:9000` |
| `worker` | same image | `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` | - |
| `scheduler` | same image | `php artisan schedule:work` | - |
| `postgres` | `postgres:16-alpine` | Database (`core,public` search path, WAL archive mode) | - |
| `backup` | `docker/backup/Dockerfile` (postgres:16-alpine + `scripts/ops`) | Encrypted backup loop (`backup.sh`), optional `pg_basebackup`; reads WAL archive read-only | - |
| `oss` | built from `erikwang2013/oss` (Dockerfile in upstream repo root) | S3 API + `/health/live` | `127.0.0.1:${OSS_PORT:-9000}` |
| `minio` (optional) | replace `oss` service with `minio/minio` when MinIO is preferred | S3 API | same port contract |

Named volumes: `postgres-data`, `postgres-wal-archive` (mounted at `/wal-archive` on postgres
and read-only on backup), `backup-data` (mounted at `/backups` on backup), `attachments`
(mounted at `/var/www/html/storage/app/attachments` on app/worker/scheduler), `oss-data`,
`oss-staging`, `oss-secrets`. All services join the `app` bridge network. Healthchecks cover
postgres, app, oss and nginx (end-to-end `/healthz`).

## One-click install

From a checkout, run `bash install.sh`; or from anywhere on a host with Docker Engine + Compose v2:

```bash
curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash
```

The installer generates `.env` secrets, starts Compose, waits for `/healthz`, bootstraps the oss access key and bucket, and runs `php artisan system:bootstrap` to create the platform admin and publish the built-in packs. See the repository README and `site/install.html` for all options (`--dir`, `--port`, `--skip-storage`, `--dry-run`, ...). The manual steps below remain available for custom setups.

## Quick start (local / dev)

Prerequisites: Docker Engine with Compose v2 (`docker compose config` validates the file) and
network access to build images. The `oss` service builds from the pinned oss release archive via
`docker/oss/Dockerfile` (including Cargo vendor patches; first build compiles a Rust workspace,
~10 minutes). Override the archive URL with `OSS_ARCHIVE_URL=<tar.gz-url>` when using a local
mirror.

1. Prepare environment (never commit `.env`):

   ```bash
   cp .env.example .env
   sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
   ```

   Set `OSS_ACCESS_KEY_ID` and `OSS_SECRET_ACCESS_KEY` in `.env` to the S3 key pair the app
   should use (any values you choose; they are created in oss in step 3).
   For production set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...` and strong
   `DB_PASSWORD`.

2. Start the stack:

   ```bash
   docker compose up -d --build
   curl -fsS http://127.0.0.1:8000/healthz
   ```

   The `app` entrypoint runs migrations before starting php-fpm. Tooling on the host is optional:
   `docker compose exec postgres psql -U ai_industry -d ai_industry`.

3. Bootstrap oss (one-time, after `oss` is healthy):

   oss generates its admin password and JWT secret into the `oss-secrets` volume on first start.
   Read the admin password, log in, create the S3 key pair configured in `.env`, and create the
   bucket (path-style, `us-east-1`):

   ```bash
   docker compose exec oss cat /secrets/generated.env   # shows ADMIN_PASSWORD=...
   ```

   ```bash
   # with ADMIN_PASSWORD, OSS_ACCESS_KEY_ID, OSS_SECRET_ACCESS_KEY, OSS_BUCKET from step 1
   TOKEN=$(curl -fsS -X POST http://127.0.0.1:9000/api/v1/login \
     -H 'content-type: application/json' \
     -d "{\"username\":\"admin\",\"password\":\"$ADMIN_PASSWORD\"}" \
     | docker compose exec -T app php -r 'echo json_decode(stream_get_contents(STDIN), true)["token"];')

   curl -fsS -X POST http://127.0.0.1:9000/api/v1/access-keys \
     -H "authorization: Bearer $TOKEN" -H 'content-type: application/json' \
     -d "{\"access_key\":\"$OSS_ACCESS_KEY_ID\",\"secret_key\":\"$OSS_SECRET_ACCESS_KEY\"}"

   AWS_ACCESS_KEY_ID=$OSS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY=$OSS_SECRET_ACCESS_KEY \
     AWS_DEFAULT_REGION=us-east-1 \
     aws --endpoint-url http://127.0.0.1:9000 s3 mb "s3://$OSS_BUCKET"
   ```

   The admin username defaults to `admin` (`OSS_ADMIN_USER`); setting `OSS_ADMIN_PASSWORD`
   in the environment before first start skips password generation.

## Configuration notes

- **Filesystem disks** (`config/filesystems.php`): `oss` (S3-compatible, endpoint/path-style,
  see `.env.example`), `local_attachments` (root `storage/app/attachments`, the `attachments`
  volume), `local`, `public`, `s3`. The app defaults to `FILESYSTEM_DISK=local`; set
  `FILESYSTEM_DISK=oss` to make `/healthz` verify oss configuration presence (config check only,
  no network call). Large design files use `App\Domain\Storage\ObjectStorage`
  (bound to `OssObjectStorage` on the `oss` disk) for upload and signed temporary URLs.
- **MinIO alternative**: both `erikwang2013/oss` and MinIO expose a S3-compatible API. To use MinIO instead of the bundled `oss` service, replace the `oss` service with `minio/minio` (port 9000), set `OBJECT_STORAGE_DISK=minio` (and `FILESYSTEM_DISK=minio` if `/healthz` should verify it), and configure `MINIO_ENDPOINT=http://minio:9000`, `MINIO_ACCESS_KEY_ID`, `MINIO_SECRET_ACCESS_KEY`, `MINIO_BUCKET`, `MINIO_REGION`, `MINIO_USE_PATH_STYLE=true`. `config/filesystems.php` has matching `oss` and `minio` S3 disks; no application code changes are required.
- **OSS endpoint**: Compose defaults `OSS_ENDPOINT` to `http://oss:9000` inside the app containers;
  override it in `.env` when browsers must reach presigned URLs directly. Presigned URLs are
  signed for that host, so the default value is only reachable inside the Compose network (or
  through a reverse proxy whose `Host` matches the signed host).
- **Code changes**: the app code is baked into the image and opcache does
  not revalidate timestamps; rebuild with `docker compose up -d --build` after edits.
- **Worker/scheduler** share the app image and `attachments` volume; they start after `app` is
  healthy (migrations done). Worker exits hourly by design and is restarted by
  `restart: unless-stopped`.
- **OSS config**: `docker/oss/oss.toml` is mounted read-only at `/app/oss.toml`. Data lives in
  named volumes; `docker compose down` keeps them, `docker compose down -v` deletes them.
- **Schema admin / archive role separation**: `SchemaManager` runs tenant/archive DDL on the
  `schema_admin` connection (`DB_SCHEMA_ADMIN_CONNECTION` defaults to it; `DB_SCHEMA_ADMIN_*`
  credentials fall back to `DB_*`). Fresh `install.sh` installs use separate roles: the schema
  owner (`DB_SCHEMA_ADMIN_*` / `POSTGRES_USER`) runs migrations and DDL, while the app connects as
  the non-superuser runtime role (`DB_USERNAME`/`DB_PASSWORD` = `DB_RUNTIME_*`, role name in
  `DB_SCHEMA_RUNTIME_ROLE`) created on first init by `docker/postgres/init-runtime-role.sh` with
  DML/default privileges on `core`/`public`. Existing installs can keep the owner fallback or
  switch manually; leave `DB_SCHEMA_ADMIN_HOST` unset in Compose so it inherits `DB_HOST=postgres`.
  Production archive rename asserts the default connection user matches `DB_SCHEMA_RUNTIME_ROLE`
  (or `SET ROLE` to it) and otherwise refuses to archive.
- **Security**: host ports bind to `127.0.0.1` only. Terminate TLS (mandatory for H5 camera
  access) and access control at a reverse proxy in front of `nginx` for production. Rotate the
  generated OSS admin password / access keys and set strong DB credentials before exposing the
  host.
- **Backups and PITR**: set `BACKUP_PASSPHRASE` in `.env` (required; keep it outside
  `backup-data`, e.g. a secret manager). The `backup` service runs `backup.sh` every
  `BACKUP_INTERVAL_SECONDS` (default 86400; `BACKUP_ON_START=1` by default runs immediately on
  start) and writes UTC-stamped encrypted batches (`full`, per-schema `core`/`tenant_*`/`archive_*`,
  `globals`, optional `pg_basebackup`, and extra directories such as `attachments.tar.gz` via
  `BACKUP_EXTRA_DIRS`) to the `backup-data` volume at `/backups`. `backup.sh` fully decrypt-verifies
  the new batch before publishing and pruning (`BACKUP_VERIFY_AFTER=1`); old local and offsite
  batches are pruned after a successful backup (retention `BACKUP_RETENTION_DAYS`, minimum
  `BACKUP_MIN_KEEP`). The container writes `/backups/.backup-state/last_success_epoch` /
  `last_failure_epoch` and runs `backup-healthcheck.sh` as its Compose healthcheck; after each
  successful backup it prunes WAL segments older than `WAL_RETENTION_DAYS` (default 30) and runs
  `scheduled-drill.sh --latest` at most once per `DRILL_INTERVAL_SECONDS` (default 604800), writing
  reports to `/backups/drills`. All Compose services use json-file logging with `max-size: 10m`
  and `max-file: 5`.
  `postgres` runs with `wal_level=replica`, `archive_mode=on`, `archive_timeout=60`, an
  idempotent `archive_command` writing WAL segments to the `postgres-wal-archive` volume
  (`/wal-archive`), and a mounted `pg_hba.conf` that permits SCRAM-SHA-256 `replication`
  connections so `BACKUP_BASEBACKUP=1` works inside the Compose network; `docker/postgres/entrypoint.sh`
  fixes the named-volume ownership before handing off to the official entrypoint. Useful commands:

  ```bash
  docker compose exec backup backup.sh                  # run a backup now
  docker compose exec backup backup-verify.sh --latest  # verify newest batch
  docker compose exec backup restore-drill.sh --latest  # restore into a temp DB and sanity check
  docker compose exec backup ls -la /backups
  ```

  The same-host WAL archive volume is only a baseline for single-host PITR: copy batches off the
  host (`BACKUP_OFFSITE_DIR` or `BACKUP_OFFSITE_COMMAND`, preferably to versioned/object-locked
  storage) and, for production, stream WAL to external object storage with pgBackRest or WAL-G
  (or `archive_command`/`archive_library` to S3). `BACKUP_BASEBACKUP=1` requires a PostgreSQL
  role allowed to open replication connections. Full backup, restore, single-schema recovery,
  PITR replay, retention and drill procedures are documented in
  [`docs/ops/backup-restore.md`](../docs/ops/backup-restore.md).
