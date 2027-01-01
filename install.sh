#!/usr/bin/env bash
set -Eeuo pipefail

# AI Industry one-click installer.
# Supports local checkout usage and curl | bash remote usage; automates .env
# generation, Docker Compose startup, OSS access key/bucket bootstrap and the
# first platform admin + built-in industry pack initialization.

DEFAULT_REPO="https://github.com/erikwang2013/ai-industry.git"
DEFAULT_BRANCH="main"
DEFAULT_ADMIN_USERNAME="admin"
DEFAULT_ADMIN_NAME="System Administrator"
DEFAULT_PLATFORM_TENANT="platform"

TARGET_DIR=""
APP_PORT=""
OSS_PORT=""
OSS_ENDPOINT_ARG=""
REPO_URL="$DEFAULT_REPO"
BRANCH="$DEFAULT_BRANCH"
ADMIN_USERNAME="$DEFAULT_ADMIN_USERNAME"
ADMIN_NAME="$DEFAULT_ADMIN_NAME"
ADMIN_PASSWORD=""
PLATFORM_TENANT="$DEFAULT_PLATFORM_TENANT"
DRY_RUN=0
NO_BUILD=0
SKIP_STORAGE=0

log() { printf '[install] %s\n' "$*"; }
warn() { printf '[install] WARNING: %s\n' "$*" >&2; }
die() { printf '[install] ERROR: %s\n' "$*" >&2; exit 1; }

usage() {
    cat <<'EOF'
AI Industry one-click installer

Usage:
  bash install.sh [options]
  curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash

Options:
  --dir DIR                Install/clone directory (default: current repo or ./ai-industry)
  --port PORT              Host HTTP port (default: 8000)
  --oss-port PORT          Host OSS/S3 port (default: 9000)
  --oss-endpoint URL       Browser-reachable OSS endpoint for presigned URLs (default: http://127.0.0.1:OSS_PORT)
  --repo URL               Git repository URL (default: https://github.com/erikwang2013/ai-industry.git)
  --branch BRANCH          Git branch (default: main)
  --admin-username NAME    Initial platform admin username (default: admin)
  --admin-name NAME        Initial platform admin display name (default: System Administrator)
  --admin-password PASS    Initial platform admin password (generated and printed once if omitted)
  --platform-tenant CODE   Platform tenant code (default: platform)
  --skip-storage           Skip automatic OSS access-key and bucket bootstrap
  --no-build               Start containers without rebuilding images
  --dry-run                Print the planned actions without changing anything
  -h, --help               Show this help

Automation:
  Generates .env secrets, starts Docker Compose, waits for /healthz, bootstraps
  OSS and runs `php artisan system:bootstrap` (platform admin + built-in packs).

Examples:
  curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash
  curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash -s -- --port 8080
  bash install.sh --dir /opt/ai-industry --port 8080
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dir) [[ $# -ge 2 ]] || die "--dir requires a value"; TARGET_DIR="$2"; shift 2 ;;
        --dir=*) TARGET_DIR="${1#*=}"; shift ;;
        --port) [[ $# -ge 2 ]] || die "--port requires a value"; APP_PORT="$2"; shift 2 ;;
        --port=*) APP_PORT="${1#*=}"; shift ;;
        --oss-port) [[ $# -ge 2 ]] || die "--oss-port requires a value"; OSS_PORT="$2"; shift 2 ;;
        --oss-port=*) OSS_PORT="${1#*=}"; shift ;;
        --oss-endpoint) [[ $# -ge 2 ]] || die "--oss-endpoint requires a value"; OSS_ENDPOINT_ARG="$2"; shift 2 ;;
        --oss-endpoint=*) OSS_ENDPOINT_ARG="${1#*=}"; shift ;;
        --repo) [[ $# -ge 2 ]] || die "--repo requires a value"; REPO_URL="$2"; shift 2 ;;
        --repo=*) REPO_URL="${1#*=}"; shift ;;
        --branch) [[ $# -ge 2 ]] || die "--branch requires a value"; BRANCH="$2"; shift 2 ;;
        --branch=*) BRANCH="${1#*=}"; shift ;;
        --admin-username) [[ $# -ge 2 ]] || die "--admin-username requires a value"; ADMIN_USERNAME="$2"; shift 2 ;;
        --admin-username=*) ADMIN_USERNAME="${1#*=}"; shift ;;
        --admin-name) [[ $# -ge 2 ]] || die "--admin-name requires a value"; ADMIN_NAME="$2"; shift 2 ;;
        --admin-name=*) ADMIN_NAME="${1#*=}"; shift ;;
        --admin-password) [[ $# -ge 2 ]] || die "--admin-password requires a value"; ADMIN_PASSWORD="$2"; shift 2 ;;
        --admin-password=*) ADMIN_PASSWORD="${1#*=}"; shift ;;
        --platform-tenant) [[ $# -ge 2 ]] || die "--platform-tenant requires a value"; PLATFORM_TENANT="$2"; shift 2 ;;
        --platform-tenant=*) PLATFORM_TENANT="${1#*=}"; shift ;;
        --skip-storage) SKIP_STORAGE=1; shift ;;
        --no-build) NO_BUILD=1; shift ;;
        --dry-run) DRY_RUN=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) die "Unknown option: $1 (use --help)" ;;
    esac
done

if [[ -n "$APP_PORT" ]] && ! [[ "$APP_PORT" =~ ^[0-9]+$ && "$APP_PORT" -ge 1 && "$APP_PORT" -le 65535 ]]; then
    die "--port must be an integer between 1 and 65535"
fi
if [[ -n "$OSS_PORT" ]] && ! [[ "$OSS_PORT" =~ ^[0-9]+$ && "$OSS_PORT" -ge 1 && "$OSS_PORT" -le 65535 ]]; then
    die "--oss-port must be an integer between 1 and 65535"
fi

SCRIPT_PATH="${BASH_SOURCE[0]:-}"
if [[ -n "$SCRIPT_PATH" && -f "$SCRIPT_PATH" ]]; then
    SCRIPT_DIR="$(cd "$(dirname "$SCRIPT_PATH")" && pwd)"
else
    SCRIPT_DIR=""
fi

if [[ -n "$SCRIPT_DIR" && -f "$SCRIPT_DIR/docker-compose.yml" && -f "$SCRIPT_DIR/artisan" ]]; then
    DEFAULT_DIR="$SCRIPT_DIR"
else
    DEFAULT_DIR="$PWD/ai-industry"
fi
TARGET_DIR="${TARGET_DIR:-$DEFAULT_DIR}"
TARGET_DIR="${TARGET_DIR%/}"

if [[ "$DRY_RUN" == "1" ]]; then
    PORT_PREVIEW="${APP_PORT:-8000}"
    if [[ -f "$TARGET_DIR/docker-compose.yml" && -f "$TARGET_DIR/artisan" ]]; then
        echo "[dry-run] target directory is already an AI Industry checkout: $TARGET_DIR"
    else
        echo "[dry-run] git clone --depth 1 --branch $BRANCH $REPO_URL $TARGET_DIR"
    fi
    echo "[dry-run] prepare .env from .env.example (generate APP_KEY, ENCRYPTION_KEY, DB_PASSWORD, OSS keys, BACKUP_PASSPHRASE; preserve existing values)"
    echo "[dry-run] docker compose up -d$([[ "$NO_BUILD" == "0" ]] && printf ' --build')"
    echo "[dry-run] wait for http://127.0.0.1:${PORT_PREVIEW}/healthz"
    if [[ "$SKIP_STORAGE" == "1" ]]; then
        echo "[dry-run] skip OSS storage bootstrap (--skip-storage)"
    else
        echo "[dry-run] initialize OSS access key and bucket"
    fi
    echo "[dry-run] docker compose exec -T app php artisan system:bootstrap --tenant-code=$PLATFORM_TENANT --admin-username=$ADMIN_USERNAME --admin-name=$(printf '%q' "$ADMIN_NAME")"
    echo "[dry-run] print access URLs and initial administrator instructions"
    exit 0
fi

require_cmd() {
    command -v "$1" >/dev/null 2>&1 || die "Missing required command: $1"
}

require_cmd docker
require_cmd curl
require_cmd openssl
if ! docker compose version >/dev/null 2>&1; then
    die "Docker Compose v2 is required (docker compose version failed)."
fi

if [[ ! -f "$TARGET_DIR/docker-compose.yml" || ! -f "$TARGET_DIR/artisan" ]]; then
    if [[ -e "$TARGET_DIR" && -n "$(ls -A "$TARGET_DIR" 2>/dev/null)" ]]; then
        die "Target directory exists and is not an AI Industry checkout: $TARGET_DIR"
    fi
    require_cmd git
    log "Cloning $REPO_URL ($BRANCH) into $TARGET_DIR ..."
    mkdir -p "$(dirname "$TARGET_DIR")"
    git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$TARGET_DIR"
fi

cd "$TARGET_DIR"
ENV_FILE=".env"
CREATED_ENV=0

get_env() {
    local key="$1" line
    line="$(grep -E "^${key}=" "$ENV_FILE" 2>/dev/null | tail -n 1 || true)"
    printf '%s' "${line#*=}" | tr -d '\r'
}

set_env() {
    local key="$1" value="$2" tmp
    tmp="$(mktemp "${TMPDIR:-/tmp}/ai-industry-env.XXXXXX")"
    awk -v k="$key" -v v="$value" '
        BEGIN { found = 0 }
        index($0, k "=") == 1 { if (!found) { print k "=" v; found = 1 } next }
        { print }
        END { if (!found) print k "=" v }
    ' "$ENV_FILE" > "$tmp"
    mv "$tmp" "$ENV_FILE"
    chmod 600 "$ENV_FILE"
}

is_unset_value() {
    local value="$1"
    case "$value" in
        ""|base64:|change-me|change_me|changeme|CHANGE_ME|*change-me*|*change_me*|your-*|your_*|YOUR-*|YOUR_*|"<"*">"|"["*"]")
            return 0
            ;;
    esac
    return 1
}

if [[ ! -f "$ENV_FILE" ]]; then
    [[ -f ".env.example" ]] || die ".env.example not found in $TARGET_DIR"
    cp .env.example "$ENV_FILE"
    chmod 600 "$ENV_FILE"
    CREATED_ENV=1
    log "Created .env from .env.example"
fi

if [[ -n "$APP_PORT" ]]; then
    set_env APP_PORT "$APP_PORT"
fi
if [[ -n "$OSS_PORT" ]]; then
    set_env OSS_PORT "$OSS_PORT"
fi
if [[ -n "$OSS_ENDPOINT_ARG" ]]; then
    set_env OSS_ENDPOINT "$OSS_ENDPOINT_ARG"
fi
PORT_VALUE="$(get_env APP_PORT)"
if [[ -z "$PORT_VALUE" ]]; then
    PORT_VALUE="8000"
    set_env APP_PORT "$PORT_VALUE"
fi
current_app_url="$(get_env APP_URL)"
if [[ "$CREATED_ENV" == "1" ]] || { [[ -n "$APP_PORT" ]] && [[ -z "$current_app_url" || "$current_app_url" == http://127.0.0.1:* || "$current_app_url" == http://localhost:* ]]; }; then
    set_env APP_URL "http://127.0.0.1:${PORT_VALUE}"
fi
current_app_url="$(get_env APP_URL)"
if [[ "$current_app_url" == https://* ]]; then
    set_env SESSION_SECURE_COOKIE true
else
    # Plain-HTTP install: apidoc password login rejects non-HTTPS requests
    # behind the nginx->fpm hop unless require_https is disabled.
    set_env APIDOC_REQUIRE_HTTPS false
fi
app_version="$(sed -n "s/.*'version' => env('APP_VERSION', '\([^']*\)').*/\1/p" config/app.php | head -n 1)"
if [[ -n "$app_version" ]]; then
    set_env APP_VERSION "$app_version"
fi

# Fresh installs are production deployments; never ship debug/local defaults.
if [[ "$CREATED_ENV" == "1" ]]; then
    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env LOG_LEVEL info
fi

if is_unset_value "$(get_env APP_KEY)"; then
    set_env APP_KEY "base64:$(openssl rand -base64 32)"
    log "Generated APP_KEY"
fi
if is_unset_value "$(get_env ENCRYPTION_KEY)"; then
    set_env ENCRYPTION_KEY "base64:$(openssl rand -base64 32)"
    log "Generated ENCRYPTION_KEY"
fi
DB_DATABASE_VALUE="$(get_env DB_DATABASE)"
[[ -z "$DB_DATABASE_VALUE" ]] && DB_DATABASE_VALUE="ai_industry"
if [[ "$CREATED_ENV" == "1" ]] && [[ -z "$(get_env DB_SCHEMA_ADMIN_PASSWORD)" ]]; then
    # Fresh Compose install: schema owner (POSTGRES_USER) runs migrations/DDL; the
    # unprivileged runtime role serves app traffic (DB_SCHEMA_RUNTIME_ROLE).
    DB_OWNER_USER="$(get_env DB_USERNAME)"
    [[ -z "$DB_OWNER_USER" || "$DB_OWNER_USER" == "ai_industry_app" ]] && DB_OWNER_USER="ai_industry"
    DB_RUNTIME_USER="$(get_env DB_RUNTIME_USERNAME)"
    [[ -z "$DB_RUNTIME_USER" ]] && DB_RUNTIME_USER="ai_industry_app"
    DB_RUNTIME_PASS="$(openssl rand -hex 16)"
    set_env DB_SCHEMA_ADMIN_USERNAME "$DB_OWNER_USER"
    set_env DB_SCHEMA_ADMIN_PASSWORD "$(openssl rand -hex 16)"
    set_env DB_SCHEMA_ADMIN_DATABASE "$DB_DATABASE_VALUE"
    set_env DB_RUNTIME_USERNAME "$DB_RUNTIME_USER"
    set_env DB_RUNTIME_PASSWORD "$DB_RUNTIME_PASS"
    set_env DB_SCHEMA_RUNTIME_ROLE "$DB_RUNTIME_USER"
    set_env DB_USERNAME "$DB_RUNTIME_USER"
    set_env DB_PASSWORD "$DB_RUNTIME_PASS"
    log "Generated schema owner and runtime DB credentials (runtime role: $DB_RUNTIME_USER)"
else
    if [[ "$CREATED_ENV" == "1" ]] || is_unset_value "$(get_env DB_PASSWORD)"; then
        set_env DB_PASSWORD "$(openssl rand -hex 16)"
        log "Generated DB_PASSWORD"
    fi
    DB_PASSWORD_VALUE="$(get_env DB_PASSWORD)"
    DB_USERNAME_VALUE="$(get_env DB_USERNAME)"
    [[ -z "$DB_USERNAME_VALUE" ]] && DB_USERNAME_VALUE="ai_industry"
    if is_unset_value "$(get_env DB_SCHEMA_ADMIN_USERNAME)"; then
        set_env DB_SCHEMA_ADMIN_USERNAME "$DB_USERNAME_VALUE"
    fi
    if is_unset_value "$(get_env DB_SCHEMA_ADMIN_PASSWORD)"; then
        set_env DB_SCHEMA_ADMIN_PASSWORD "$DB_PASSWORD_VALUE"
    fi
fi
if is_unset_value "$(get_env DB_SCHEMA_ADMIN_DATABASE)"; then
    set_env DB_SCHEMA_ADMIN_DATABASE "$DB_DATABASE_VALUE"
fi
if is_unset_value "$(get_env OPS_METRICS_TOKEN)"; then
    set_env OPS_METRICS_TOKEN "$(openssl rand -hex 24)"
    log "Generated OPS_METRICS_TOKEN"
fi
APIDOC_GENERATED_PASSWORD=""
if is_unset_value "$(get_env APIDOC_PASSWORD)"; then
    APIDOC_GENERATED_PASSWORD="$(openssl rand -hex 12)"
    set_env APIDOC_PASSWORD "$APIDOC_GENERATED_PASSWORD"
    log "Generated APIDOC_PASSWORD"
fi
if is_unset_value "$(get_env APIDOC_SECRET_KEY)"; then
    set_env APIDOC_SECRET_KEY "$(openssl rand -hex 24)"
    log "Generated APIDOC_SECRET_KEY"
fi
if [[ -n "$APIDOC_GENERATED_PASSWORD" ]]; then
    set_env APIDOC_AUTH_ENABLE true
fi
if is_unset_value "$(get_env OSS_ACCESS_KEY_ID)"; then
    set_env OSS_ACCESS_KEY_ID "ai$(openssl rand -hex 8)"
    log "Generated OSS_ACCESS_KEY_ID"
fi
if is_unset_value "$(get_env OSS_SECRET_ACCESS_KEY)"; then
    set_env OSS_SECRET_ACCESS_KEY "$(openssl rand -hex 16)"
    log "Generated OSS_SECRET_ACCESS_KEY"
fi
if is_unset_value "$(get_env OSS_BUCKET)"; then
    set_env OSS_BUCKET "ai-industry"
fi
if is_unset_value "$(get_env BACKUP_PASSPHRASE)"; then
    set_env BACKUP_PASSPHRASE "$(openssl rand -hex 24)"
    log "Generated BACKUP_PASSPHRASE (keep it safe; required for restore)"
fi

log "Starting Docker Compose stack (first build compiles oss, about 10 minutes) ..."
if [[ "$NO_BUILD" == "1" ]]; then
    docker compose up -d
else
    docker compose up -d --build
fi

HEALTH_URL="http://127.0.0.1:${PORT_VALUE}/healthz"
log "Waiting for ${HEALTH_URL} ..."
HEALTH_TIMEOUT="${INSTALL_HEALTH_TIMEOUT:-300}"
DEADLINE=$(( $(date +%s) + HEALTH_TIMEOUT ))
while true; do
    if curl -fsS --max-time 3 "$HEALTH_URL" >/dev/null 2>&1; then
        log "Health check passed: ${HEALTH_URL}"
        break
    fi
    if (( $(date +%s) >= DEADLINE )); then
        docker compose ps || true
        docker compose logs --tail=60 app nginx || true
        die "Timed out waiting for ${HEALTH_URL}. Check container logs with: cd $TARGET_DIR && docker compose logs app nginx"
    fi
    sleep 3
done

read_oss_admin_password() {
    local password secrets
    password="$(get_env OSS_ADMIN_PASSWORD)"
    if ! is_unset_value "$password" && [[ -n "$password" ]]; then
        printf '%s' "$password"
        return 0
    fi
    secrets="$(docker compose exec -T oss sh -c 'cat /secrets/generated.env 2>/dev/null || true' 2>/dev/null | tr -d '\r' || true)"
    password="$(printf '%s\n' "$secrets" | sed -n 's/^ADMIN_PASSWORD=//p' | tail -n 1)"
    if [[ -z "$password" ]]; then
        password="$(printf '%s\n' "$secrets" | sed -n 's/^OSS_ADMIN_PASSWORD=//p' | tail -n 1)"
    fi
    printf '%s' "$password"
}

bootstrap_oss() {
    local oss_port oss_admin_user admin_password oss_ak oss_sk oss_bucket oss_region
    local login_json login_code login_tmp login_body token key_json key_tmp key_code key_body bucket_result

    oss_port="$(get_env OSS_PORT)"
    [[ -z "$oss_port" ]] && oss_port="9000"
    oss_admin_user="$(get_env OSS_ADMIN_USER)"
    [[ -z "$oss_admin_user" ]] && oss_admin_user="admin"
    admin_password="$(read_oss_admin_password)"
    if [[ -z "$admin_password" ]]; then
        warn "Unable to read the OSS admin password from /secrets/generated.env"
        return 1
    fi

    local deadline=$(( $(date +%s) + 60 ))
    until curl -fsS --max-time 3 "http://127.0.0.1:${oss_port}/health/live" >/dev/null 2>&1; do
        if (( $(date +%s) >= deadline )); then
            warn "OSS health endpoint did not become ready on port ${oss_port}"
            return 1
        fi
        sleep 2
    done

    login_json="$(printf '%s' "$admin_password" | docker compose exec -T app php -r '$u=$argv[1]??""; $p=stream_get_contents(STDIN); echo json_encode(["username"=>$u,"password"=>$p]);' "$oss_admin_user")" || return 1
    login_tmp="$(mktemp)"
    login_code="$(curl -sS -o "$login_tmp" -w '%{http_code}' -X POST "http://127.0.0.1:${oss_port}/api/v1/login" -H 'content-type: application/json' --data-binary "$login_json" || true)"
    login_body="$(cat "$login_tmp")"
    rm -f "$login_tmp"
    if [[ "$login_code" != "200" ]]; then
        warn "OSS admin login failed (HTTP ${login_code}): ${login_body}"
        return 1
    fi
    token="$(printf '%s' "$login_body" | docker compose exec -T app php -r '$j=json_decode(stream_get_contents(STDIN), true); echo is_array($j) && isset($j["token"]) ? (string)$j["token"] : "";')"
    if [[ -z "$token" ]]; then
        warn "OSS admin login response did not contain a token"
        return 1
    fi

    oss_ak="$(get_env OSS_ACCESS_KEY_ID)"
    oss_sk="$(get_env OSS_SECRET_ACCESS_KEY)"
    oss_bucket="$(get_env OSS_BUCKET)"
    [[ -z "$oss_bucket" ]] && oss_bucket="ai-industry"
    oss_region="$(get_env OSS_REGION)"
    [[ -z "$oss_region" ]] && oss_region="us-east-1"
    key_json="$(printf '%s\n%s\n' "$oss_ak" "$oss_sk" | docker compose exec -T app php -r '$l = file("php://stdin", FILE_IGNORE_NEW_LINES); echo json_encode(["access_key" => $l[0] ?? "", "secret_key" => $l[1] ?? ""]);')"
    key_tmp="$(mktemp)"
    key_code="$(curl -sS -o "$key_tmp" -w '%{http_code}' -X POST "http://127.0.0.1:${oss_port}/api/v1/access-keys" -H "authorization: Bearer ${token}" -H 'content-type: application/json' --data-binary "$key_json" || true)"
    key_body="$(cat "$key_tmp")"
    rm -f "$key_tmp"
    if [[ "$key_code" =~ ^20[01]$ || "$key_code" == "409" ]]; then
        log "OSS access key configured: ${oss_ak}"
    elif printf '%s' "$key_body" | grep -qiE 'exist|already|duplicate|conflict|已存在|存在'; then
        log "OSS access key already exists: ${oss_ak}"
    else
        warn "OSS access key creation failed (HTTP ${key_code}): ${key_body}"
        return 1
    fi

    bucket_result="$(printf '%s\n%s\n%s\n%s\n' "$oss_ak" "$oss_sk" "$oss_bucket" "$oss_region" | docker compose exec -T app php -r '
require "/var/www/html/vendor/autoload.php";
$l = file("php://stdin", FILE_IGNORE_NEW_LINES);
$ak = (string) ($l[0] ?? ""); $sk = (string) ($l[1] ?? "");
$bucket = (string) ($l[2] ?? ""); $region = (string) ($l[3] ?? "") ?: "us-east-1";
$s3 = new \Aws\S3\S3Client([
    "version" => "latest",
    "region" => $region,
    "endpoint" => "http://oss:9000",
    "use_path_style_endpoint" => true,
    "credentials" => ["key" => $ak, "secret" => $sk],
]);
try {
    $s3->headBucket(["Bucket" => $bucket]);
    echo "bucket-exists\n";
} catch (\Throwable $e) {
    try {
        $s3->createBucket(["Bucket" => $bucket]);
        echo "bucket-created\n";
    } catch (\Throwable $e2) {
        $code = (string) ($e2->getAwsErrorCode() ?? "");
        if (str_starts_with($code, "BucketAlready")) {
            echo "bucket-exists\n";
            exit(0);
        }
        fwrite(STDERR, $e2->getMessage()."\n");
        exit(1);
    }
}
')" || return 1
    log "OSS bucket ready: ${oss_bucket} (${bucket_result})"
}

STORAGE_DISK="$(get_env OBJECT_STORAGE_DISK)"
[[ -z "$STORAGE_DISK" ]] && STORAGE_DISK="oss"
if [[ "$SKIP_STORAGE" == "1" ]]; then
    log "Skipping OSS access-key and bucket bootstrap (--skip-storage)."
elif [[ "$STORAGE_DISK" != "oss" ]]; then
    warn "OBJECT_STORAGE_DISK=${STORAGE_DISK}; skipping automatic OSS bootstrap. Follow docker/README.md to initialize the configured storage."
else
    log "Initializing OSS access key and bucket ..."
    if ! bootstrap_oss; then
        die "OSS bootstrap failed. Fix the error above or rerun with --skip-storage and initialize storage manually (docker/README.md)."
    fi
fi

BOOTSTRAP_ARGS=(system:bootstrap "--tenant-code=${PLATFORM_TENANT}" "--admin-username=${ADMIN_USERNAME}" "--admin-name=${ADMIN_NAME}")
if [[ -n "$ADMIN_PASSWORD" ]]; then
    BOOTSTRAP_ARGS+=("--admin-password=${ADMIN_PASSWORD}")
fi

log "Initializing platform admin and publishing built-in industry packs ..."
if ! docker compose exec -T app php artisan "${BOOTSTRAP_ARGS[@]}"; then
    die "Bootstrap failed. Retry with: cd $TARGET_DIR && docker compose exec app php artisan ${BOOTSTRAP_ARGS[*]}"
fi

cat <<EOF

============================================================
AI Industry installation complete
============================================================
URL:          http://127.0.0.1:${PORT_VALUE}/
Admin panel:  http://127.0.0.1:${PORT_VALUE}/admin
H5 / PWA:     http://127.0.0.1:${PORT_VALUE}/h5
API docs:     http://127.0.0.1:${PORT_VALUE}/apidoc
Health check: http://127.0.0.1:${PORT_VALUE}/healthz
Install dir:  ${TARGET_DIR}

Platform tenant: ${PLATFORM_TENANT}
Admin username:  ${ADMIN_USERNAME}
$(if [[ -n "$APIDOC_GENERATED_PASSWORD" ]]; then printf 'API docs password: %s\n' "$APIDOC_GENERATED_PASSWORD"; fi)The initial admin password (when generated) is printed once above.
Sign in at /admin with the platform tenant code and create your business
tenants with the tenant initialization wizard; built-in industry packs are
already published. Change the initial password after first login.

Useful commands:
  cd ${TARGET_DIR}
  docker compose ps
  docker compose logs -f app nginx
  docker compose exec app php artisan ops:health-report
EOF
