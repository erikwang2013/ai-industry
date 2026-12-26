#!/usr/bin/env bash
# Shared helpers for backup/restore ops scripts. Sourced, not executed directly.

export LC_ALL=C

LOG_TAG="${LOG_TAG:-ops}"

log() {
    printf '%s [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$LOG_TAG" "$*" >&2
}

die() {
    local message="$1"
    local code="${2:-1}"
    log "ERROR: $message"
    exit "$code"
}

json_escape() {
    local s="${1-}"
    s="${s//\\/\\\\}"
    s="${s//\"/\\\"}"
    s="${s//$'\n'/\\n}"
    s="${s//$'\r'/\\r}"
    s="${s//$'\t'/\\t}"
    printf '%s' "$s"
}

load_env_file() {
    local file="$1" line key val
    [ -f "$file" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        case "$line" in
            ''|\#*) continue ;;
        esac
        [[ "$line" == *=* ]] || continue
        key="${line%%=*}"
        val="${line#*=}"
        key="${key#"${key%%[![:space:]]*}"}"
        key="${key%"${key##*[![:space:]]}"}"
        [[ "$key" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || continue
        if [[ "$val" == \"*\" && "$val" == *\" && ${#val} -ge 2 ]]; then
            val="${val:1:${#val}-2}"
        elif [[ "$val" == \'*\' && "$val" == *\' && ${#val} -ge 2 ]]; then
            val="${val:1:${#val}-2}"
        fi
        if [ -z "${!key+x}" ]; then
            printf -v "$key" '%s' "$val"
            export "$key"
        fi
    done < "$file"
}

load_default_env_file() {
    local explicit="${1-}" candidate repo_root
    if [ -n "$explicit" ]; then
        [ -f "$explicit" ] || die "env file not found: $explicit" 1
        load_env_file "$explicit"
        return 0
    fi
    candidate="${BACKUP_ENV_FILE:-${ENV_FILE:-}}"
    if [ -z "$candidate" ]; then
        repo_root="$(CDPATH= cd -- "$SCRIPT_DIR/../.." 2>/dev/null && pwd || true)"
        if [ -n "$repo_root" ] && [ -f "$repo_root/.env" ]; then
            candidate="$repo_root/.env"
        fi
    fi
    if [ -n "$candidate" ] && [ -f "$candidate" ]; then
        load_env_file "$candidate"
    fi
}

resolve_pg_env() {
    export PGHOST="${PGHOST:-${DB_HOST:-127.0.0.1}}"
    export PGPORT="${PGPORT:-${DB_PORT:-5432}}"
    export PGUSER="${PGUSER:-${DB_USERNAME:-postgres}}"
    if [ -z "${PGPASSWORD:-}" ]; then
        export PGPASSWORD="${DB_PASSWORD:-}"
    else
        export PGPASSWORD
    fi
    export PGDATABASE="${PGDATABASE:-${DB_DATABASE:-ai_industry}}"
    if [ -n "${PG_BIN:-}" ]; then
        case ":$PATH:" in
            *":$PG_BIN:"*) ;;
            *) export PATH="$PG_BIN:$PATH" ;;
        esac
    fi
}

resolve_backup_dir() {
    if [ -n "${BACKUP_DIR:-}" ]; then
        printf '%s\n' "$BACKUP_DIR"
        return 0
    fi
    local repo_root
    repo_root="$(CDPATH= cd -- "$SCRIPT_DIR/../.." 2>/dev/null && pwd || true)"
    if [ -n "$repo_root" ] && [ -d "$repo_root/storage/app" ]; then
        printf '%s\n' "$repo_root/storage/app/backups"
    else
        printf '%s\n' /backups
    fi
}

find_latest_backup() {
    local base="$1" d latest=""
    [ -d "$base" ] || { printf '\n'; return 0; }
    for d in "$base"/backup_*; do
        [ -d "$d" ] || continue
        [ -f "$d/manifest.json" ] || continue
        latest="$d"
    done
    printf '%s\n' "$latest"
}

file_size() {
    local size
    size="$(stat -c %s "$1" 2>/dev/null || wc -c < "$1")"
    printf '%s' "$size" | tr -d '[:space:]'
}

file_sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
    else
        openssl dgst -sha256 "$1" | awk '{print $NF}'
    fi
}

json_valid() {
    local file="$1"
    if command -v jq >/dev/null 2>&1; then
        jq -e . "$file" >/dev/null 2>&1
        return $?
    fi
    if command -v python3 >/dev/null 2>&1; then
        python3 -m json.tool "$file" >/dev/null 2>&1
        return $?
    fi
    local first last
    first="$(head -c 1 "$file" | tr -d '[:space:]')"
    last="$(tail -c 2 "$file" | tr -d '[:space:]')"
    [ "$first" = "{" ] && [ "${last: -1}" = "}" ]
}

is_safe_relative_name() {
    local name="$1"
    case "$name" in
        ''|/*|*..*) return 1 ;;
    esac
    [[ "$name" =~ ^[A-Za-z0-9._/@+-]+$ ]]
}

manifest_file_lines() {
    grep -F '{"name":' "$1" || true
}

entry_field() {
    local line="$1" field="$2"
    printf '%s' "$line" | sed -n "s/.*\"${field}\":\"\\([^\"]*\\)\".*/\\1/p"
}

entry_number() {
    local line="$1" field="$2"
    printf '%s' "$line" | sed -n "s/.*\"${field}\":\\([0-9][0-9]*\\).*/\\1/p"
}

entry_bool() {
    local line="$1" field="$2"
    printf '%s' "$line" | sed -n "s/.*\"${field}\":\\(true\\|false\\).*/\\1/p"
}
