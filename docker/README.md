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
| `postgres` | `postgres:16-alpine` | Database (`core,public` search path) | - |
| `oss` | built from `erikwang2013/oss` (Dockerfile in upstream repo root) | S3 API + `/health/live` | `127.0.0.1:${OSS_PORT:-9000}` |
| `minio` (optional) | replace `oss` service with `minio/minio` when MinIO is preferred | S3 API | same port contract |

Named volumes: `postgres-data`, `attachments` (mounted at
`/var/www/html/storage/app/attachments` on app/worker/scheduler), `oss-data`, `oss-staging`,
`oss-secrets`. All services join the `app` bridge network. Healthchecks cover postgres, app,
oss and nginx (end-to-end `/healthz`).

## Quick start (local / dev)

Prerequisites: Docker Engine with Compose v2 (`docker compose config` validates the file) and
network access to build images. The `oss` service compiles a Rust workspace on first build
(~10 minutes); to build from a local oss checkout instead, set
`OSS_BUILD_CONTEXT=../oss` (or any path/git URL with the Dockerfile at its root) in `.env`.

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
- **OSS endpoint**: Compose sets `OSS_ENDPOINT=http://oss:9000` inside the app containers.
  Presigned URLs are signed for that host, so they are only reachable inside the Compose
  network (or via whatever public endpoint/reverse proxy terminates to `oss:9000`, whose
  `Host` must match the signed host). Configure a public oss endpoint when exposing signed
  downloads to browsers.
- **Code changes**: the app code is baked into the image and opcache does
  not revalidate timestamps; rebuild with `docker compose up -d --build` after edits.
- **Worker/scheduler** share the app image and `attachments` volume; they start after `app` is
  healthy (migrations done). Worker exits hourly by design and is restarted by
  `restart: unless-stopped`.
- **OSS config**: `docker/oss/oss.toml` is mounted read-only at `/app/oss.toml`. Data lives in
  named volumes; `docker compose down` keeps them, `docker compose down -v` deletes them.
- **Schema admin / archive role separation**: `SchemaManager` runs tenant/archive DDL on the
  `schema_admin` connection (`DB_SCHEMA_ADMIN_CONNECTION` defaults to it; `DB_SCHEMA_ADMIN_*`
  credentials fall back to `DB_*`). In production set `DB_USERNAME`/`DB_PASSWORD` to a non-owner
  runtime role, set `DB_SCHEMA_RUNTIME_ROLE` to that same role name, and set
  `DB_SCHEMA_ADMIN_USERNAME`/`DB_SCHEMA_ADMIN_PASSWORD` to a schema owner login with `CREATEROLE`
  and `CREATE` on the database. Leave `DB_SCHEMA_ADMIN_HOST` unset in Compose so it inherits
  `DB_HOST=postgres`. Production archive rename asserts the default connection user matches
  `DB_SCHEMA_RUNTIME_ROLE` (or `SET ROLE` to it) and otherwise refuses to archive.
- **Security**: host ports bind to `127.0.0.1` only. Terminate TLS (mandatory for H5 camera
  access) and access control at a reverse proxy in front of `nginx` for production. Rotate the
  generated OSS admin password / access keys and set strong DB credentials before exposing the
  host.
