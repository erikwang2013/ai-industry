#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
LOG_TAG=backup
# shellcheck source=scripts/ops/_common.sh
. "$SCRIPT_DIR/_common.sh"

usage() {
    cat <<'EOF'
Usage: backup.sh [--env-file FILE]

Creates a UTC-stamped encrypted backup batch under BACKUP_DIR:
  - full pg_dump (-Fc) of PGDATABASE
  - per-schema pg_dump for core, tenant_* and archive_* schemas
  - pg_dumpall --globals-only (roles; non-fatal when the role cannot read pg_authid)
  - optional pg_basebackup -Ft -z -X stream when BACKUP_BASEBACKUP=1
Every backup file is encrypted to .enc with openssl aes-256-cbc + pbkdf2 unless
BACKUP_ALLOW_PLAINTEXT=1 is set explicitly without BACKUP_PASSPHRASE.

Environment: PG_BIN, PGHOST/PGPORT/PGUSER/PGPASSWORD/PGDATABASE (or DB_*),
BACKUP_DIR, BACKUP_PASSPHRASE, BACKUP_ALLOW_PLAINTEXT, BACKUP_RETENTION_DAYS
(default 30), BACKUP_MIN_KEEP (default 3), BACKUP_BASEBACKUP (0/1),
BACKUP_OFFSITE_DIR, BACKUP_OFFSITE_COMMAND, BACKUP_VERIFY_AFTER (default 1),
BACKUP_EXTRA_DIRS (comma-separated name=path list archived as name.tar.gz).
EOF
}

ENV_FILE_ARG=""
while [ $# -gt 0 ]; do
    case "$1" in
        --env-file)
            [ $# -ge 2 ] || die "--env-file requires a path" 2
            ENV_FILE_ARG="$2"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            die "unknown argument: $1" 2
            ;;
    esac
done

load_default_env_file "$ENV_FILE_ARG"
BACKUP_ENABLED="${BACKUP_ENABLED:-1}"
case "$(printf '%s' "$BACKUP_ENABLED" | tr '[:upper:]' '[:lower:]')" in
    0|false|off|no|disabled)
        log "BACKUP_ENABLED=$BACKUP_ENABLED; backup skipped"
        # Exit 3 tells the backup loop the run was intentionally skipped so it
        # does not record a successful backup or prune retention state.
        exit 3
        ;;
esac
resolve_pg_env

BACKUP_DIR="$(resolve_backup_dir)"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-30}"
BACKUP_MIN_KEEP="${BACKUP_MIN_KEEP:-3}"
BACKUP_BASEBACKUP="${BACKUP_BASEBACKUP:-0}"
BACKUP_OFFSITE_DIR="${BACKUP_OFFSITE_DIR:-}"
BACKUP_OFFSITE_COMMAND="${BACKUP_OFFSITE_COMMAND:-}"
BACKUP_VERIFY_AFTER="${BACKUP_VERIFY_AFTER:-1}"
BACKUP_ALLOW_PLAINTEXT="${BACKUP_ALLOW_PLAINTEXT:-0}"
BACKUP_EXTRA_DIRS="${BACKUP_EXTRA_DIRS:-}"

case "$BACKUP_RETENTION_DAYS" in ''|*[!0-9]*) die "BACKUP_RETENTION_DAYS must be a non-negative integer" 2 ;; esac
case "$BACKUP_MIN_KEEP" in ''|*[!0-9]*) die "BACKUP_MIN_KEEP must be a non-negative integer" 2 ;; esac
[ "$BACKUP_MIN_KEEP" -ge 1 ] || die "BACKUP_MIN_KEEP must be >= 1" 2
case "$BACKUP_BASEBACKUP" in 0|1) ;; *) die "BACKUP_BASEBACKUP must be 0 or 1" 2 ;; esac
case "$BACKUP_VERIFY_AFTER" in 0|1) ;; *) die "BACKUP_VERIFY_AFTER must be 0 or 1" 2 ;; esac
case "$BACKUP_ALLOW_PLAINTEXT" in 0|1) ;; *) die "BACKUP_ALLOW_PLAINTEXT must be 0 or 1" 2 ;; esac

USE_ENCRYPTION=1
if [ -z "${BACKUP_PASSPHRASE:-}" ]; then
    if [ "$BACKUP_ALLOW_PLAINTEXT" = "1" ]; then
        USE_ENCRYPTION=0
        log "WARNING: BACKUP_PASSPHRASE is empty; BACKUP_ALLOW_PLAINTEXT=1, storing unencrypted dumps"
    else
        die "BACKUP_PASSPHRASE is required (or explicitly set BACKUP_ALLOW_PLAINTEXT=1)" 1
    fi
else
    export BACKUP_PASSPHRASE
fi

umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR" 2>/dev/null || true

for tool in pg_dump pg_dumpall psql; do
    command -v "$tool" >/dev/null 2>&1 || die "required command not found: $tool (check PG_BIN/PATH)" 1
done
if [ "$USE_ENCRYPTION" = "1" ]; then
    command -v openssl >/dev/null 2>&1 || die "openssl not found (required for encryption)" 1
fi
if [ "$BACKUP_BASEBACKUP" = "1" ]; then
    command -v pg_basebackup >/dev/null 2>&1 || die "pg_basebackup not found (required when BACKUP_BASEBACKUP=1)" 1
fi

WORK_DIR=""
LOCK_DIR=""
cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    if [ -n "$WORK_DIR" ] && [ -d "$WORK_DIR" ]; then
        rm -rf -- "$WORK_DIR"
    fi
    if [ -n "$LOCK_DIR" ]; then
        rmdir -- "$LOCK_DIR" 2>/dev/null || true
    fi
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

exec 9>"$BACKUP_DIR/.backup.lock"
if command -v flock >/dev/null 2>&1; then
    if ! flock -n 9; then
        die "another backup is already running (lock: $BACKUP_DIR/.backup.lock)" 1
    fi
else
    LOCK_DIR="$BACKUP_DIR/.backup.lock.d"
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        die "another backup is already running (lock: $LOCK_DIR)" 1
    fi
fi

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
CREATED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
CREATED_EPOCH="$(date -u +%s)"
WORK_DIR="$BACKUP_DIR/.tmp-${STAMP}-$$"
mkdir -p "$WORK_DIR"
chmod 700 "$WORK_DIR"

FILE_ENTRIES=()
add_file_entry() {
    local name="$1" kind="$2" schema="$3" encrypted="$4"
    local path="$WORK_DIR/$name" bytes sha
    [ -f "$path" ] || die "internal error: recorded file missing: $name" 1
    bytes="$(file_size "$path")"
    sha="$(file_sha256 "$path")"
    FILE_ENTRIES+=("{\"name\":\"$(json_escape "$name")\",\"kind\":\"$kind\",\"schema\":\"$(json_escape "$schema")\",\"sha256\":\"$sha\",\"bytes\":$bytes,\"encrypted\":$encrypted}")
}

store_file() {
    # src: temporary plaintext path, base: relative output name without .enc
    local src="$1" base="$2" kind="$3" schema="$4" dst
    if [ "$USE_ENCRYPTION" = "1" ]; then
        dst="$WORK_DIR/${base}.enc"
        mkdir -p "$(dirname -- "$dst")"
        if ! openssl enc -aes-256-cbc -salt -pbkdf2 -pass env:BACKUP_PASSPHRASE -in "$src" -out "$dst" 2>/dev/null; then
            rm -f -- "$dst"
            die "encryption failed for $base" 1
        fi
        rm -f -- "$src"
        add_file_entry "${base}.enc" "$kind" "$schema" true
    else
        dst="$WORK_DIR/${base}"
        mkdir -p "$(dirname -- "$dst")"
        if [ "$src" != "$dst" ]; then
            mv -- "$src" "$dst"
        fi
        add_file_entry "$base" "$kind" "$schema" false
    fi
}

SERVER_VERSION="$(psql -X -q -w -At -c 'show server_version' 2>/dev/null || true)"
[ -n "$SERVER_VERSION" ] || die "cannot connect to PostgreSQL (${PGUSER}@${PGHOST}:${PGPORT}/${PGDATABASE})" 1

SCHEMA_LIST="$(psql -X -q -w -At -c "select nspname from pg_namespace where nspname = 'core' or nspname ~ '^(tenant_|archive_)' order by nspname" 2>/dev/null)" \
    || die "failed to list core/tenant_*/archive_* schemas" 1
SCHEMAS=()
while IFS= read -r schema; do
    [ -n "$schema" ] || continue
    SCHEMAS+=("$schema")
done <<< "$SCHEMA_LIST"

log "starting backup of database $PGDATABASE (server $SERVER_VERSION, schemas: ${#SCHEMAS[@]})"

if ! pg_dump -w -Fc -d "$PGDATABASE" -f "$WORK_DIR/full.dump" 2>"$WORK_DIR/.pg_dump.err"; then
    err="$(head -c 400 "$WORK_DIR/.pg_dump.err" | tr '\n' ' ')"
    die "pg_dump full database failed: $err" 1
fi
rm -f -- "$WORK_DIR/.pg_dump.err"
store_file "$WORK_DIR/full.dump" "full.dump" full ""

for schema in "${SCHEMAS[@]}"; do
    safe_schema="$(printf '%s' "$schema" | tr -c 'A-Za-z0-9_.-' '_')"
    log "dumping schema $schema"
    if ! pg_dump -w -Fc --schema="$schema" -d "$PGDATABASE" -f "$WORK_DIR/schema_${safe_schema}.dump" 2>"$WORK_DIR/.pg_dump.err"; then
        err="$(head -c 400 "$WORK_DIR/.pg_dump.err" | tr '\n' ' ')"
        die "pg_dump schema $schema failed: $err" 1
    fi
    rm -f -- "$WORK_DIR/.pg_dump.err"
    store_file "$WORK_DIR/schema_${safe_schema}.dump" "schema_${safe_schema}.dump" schema "$schema"
done

GLOBALS_INCLUDED=false
if pg_dumpall -w --globals-only -f "$WORK_DIR/globals.sql" 2>"$WORK_DIR/.globals.err"; then
    rm -f -- "$WORK_DIR/.globals.err"
    store_file "$WORK_DIR/globals.sql" "globals.sql" globals ""
    GLOBALS_INCLUDED=true
else
    log "WARNING: pg_dumpall --globals-only failed; roles not backed up ($(head -c 300 "$WORK_DIR/.globals.err" | tr '\n' ' '))"
    rm -f -- "$WORK_DIR/.globals.err" "$WORK_DIR/globals.sql"
fi

BASEBACKUP_INCLUDED=false
if [ "$BACKUP_BASEBACKUP" = "1" ]; then
    RAW_BB="$WORK_DIR/.basebackup-raw"
    mkdir -p "$RAW_BB"
    log "creating pg_basebackup (-Ft -z -X stream) for PITR"
    if ! pg_basebackup -w -Ft -z -X stream -D "$RAW_BB" 2>"$WORK_DIR/.basebackup.err"; then
        err="$(head -c 400 "$WORK_DIR/.basebackup.err" | tr '\n' ' ')"
        die "pg_basebackup failed: $err" 1
    fi
    rm -f -- "$WORK_DIR/.basebackup.err"
    if [ "$USE_ENCRYPTION" = "1" ]; then
        while IFS= read -r rel; do
            [ -n "$rel" ] || continue
            store_file "$RAW_BB/$rel" "basebackup/$rel" basebackup ""
        done < <(cd "$RAW_BB" && find . -type f | sed 's|^\./||' | LC_ALL=C sort)
        rm -rf -- "$RAW_BB"
    else
        while IFS= read -r rel; do
            [ -n "$rel" ] || continue
            mkdir -p "$(dirname -- "$WORK_DIR/basebackup/$rel")"
            mv -- "$RAW_BB/$rel" "$WORK_DIR/basebackup/$rel"
            add_file_entry "basebackup/$rel" basebackup "" false
        done < <(cd "$RAW_BB" && find . -type f | sed 's|^\./||' | LC_ALL=C sort)
        rm -rf -- "$RAW_BB"
    fi
    BASEBACKUP_INCLUDED=true
fi

if [ -n "$BACKUP_EXTRA_DIRS" ]; then
    IFS=',' read -r -a EXTRA_SPECS <<< "$BACKUP_EXTRA_DIRS"
    for spec in "${EXTRA_SPECS[@]}"; do
        [ -n "$spec" ] || continue
        extra_name="${spec%%=*}"
        extra_dir="${spec#*=}"
        if ! [[ "$extra_name" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
            die "invalid BACKUP_EXTRA_DIRS name: $extra_name" 2
        fi
        if [ -z "$extra_dir" ] || [ ! -d "$extra_dir" ]; then
            die "BACKUP_EXTRA_DIRS path missing for $extra_name: $extra_dir" 1
        fi
        log "archiving extra volume $extra_name from $extra_dir"
        if ! ( cd "$extra_dir" && tar -cf - . ) | gzip -c >"$WORK_DIR/${extra_name}.tar.gz"; then
            die "failed to archive extra volume $extra_name ($extra_dir)" 1
        fi
        store_file "$WORK_DIR/${extra_name}.tar.gz" "${extra_name}.tar.gz" extra "$extra_name"
    done
fi

SCHEMAS_JSON=""
for schema in "${SCHEMAS[@]}"; do
    if [ -n "$SCHEMAS_JSON" ]; then
        SCHEMAS_JSON+=","
    fi
    SCHEMAS_JSON+="\"$(json_escape "$schema")\""
done

FILES_JSON=""
for entry in "${FILE_ENTRIES[@]}"; do
    if [ -n "$FILES_JSON" ]; then
        FILES_JSON+=$',\n'
    fi
    FILES_JSON+="    $entry"
done

ENCRYPTED_BOOL=false
ENCRYPTION_NAME=none
if [ "$USE_ENCRYPTION" = "1" ]; then
    ENCRYPTED_BOOL=true
    ENCRYPTION_NAME=aes-256-cbc-pbkdf2
fi

cat >"$WORK_DIR/manifest.json.tmp" <<EOF
{
  "version": 1,
  "created_at": "$CREATED_AT",
  "created_epoch": $CREATED_EPOCH,
  "database": "$(json_escape "$PGDATABASE")",
  "pg_version": "$(json_escape "$SERVER_VERSION")",
  "encryption": "$ENCRYPTION_NAME",
  "encrypted": $ENCRYPTED_BOOL,
  "basebackup": $BASEBACKUP_INCLUDED,
  "globals": $GLOBALS_INCLUDED,
  "schemas": [$SCHEMAS_JSON],
  "files": [
$FILES_JSON
  ]
}
EOF
mv -- "$WORK_DIR/manifest.json.tmp" "$WORK_DIR/manifest.json"

BACKUP_VERIFY_DELEGATED="${BACKUP_VERIFY_DELEGATED:-0}"
if [ "$BACKUP_VERIFY_AFTER" = "1" ] && [ "$BACKUP_VERIFY_DELEGATED" != "1" ]; then
    log "verifying backup before publish/retention"
    if ! "$SCRIPT_DIR/backup-verify.sh" "$WORK_DIR" >&2; then
        die "backup verification failed; aborting (existing backups untouched)" 1
    fi
else
    if [ "$BACKUP_VERIFY_DELEGATED" = "1" ]; then
        log "running hash-only verification before publish/retention (decrypt verify delegated to entrypoint)"
    else
        log "running hash-only verification before publish/retention"
    fi
    if ! BACKUP_PASSPHRASE="" "$SCRIPT_DIR/backup-verify.sh" "$WORK_DIR" >&2; then
        die "backup verification failed; aborting (existing backups untouched)" 1
    fi
fi

BATCH_NAME="backup_${STAMP}"
if [ -e "$BACKUP_DIR/$BATCH_NAME" ]; then
    suffix=2
    while [ -e "$BACKUP_DIR/${BATCH_NAME}-${suffix}" ]; do
        suffix=$((suffix + 1))
    done
    BATCH_NAME="${BATCH_NAME}-${suffix}"
fi
FINAL_DIR="$BACKUP_DIR/$BATCH_NAME"
mv -- "$WORK_DIR" "$FINAL_DIR"
WORK_DIR=""
chmod 700 "$FINAL_DIR" 2>/dev/null || true
log "published backup batch $FINAL_DIR"

if [ -n "$BACKUP_OFFSITE_DIR" ]; then
    log "syncing batch to offsite directory $BACKUP_OFFSITE_DIR"
    mkdir -p "$BACKUP_OFFSITE_DIR"
    OFF_TMP="$BACKUP_OFFSITE_DIR/.tmp-${BATCH_NAME}-$$"
    OFF_DEST="$BACKUP_OFFSITE_DIR/$BATCH_NAME"
    rm -rf -- "$OFF_TMP"
    mkdir -p "$OFF_TMP"
    if command -v rsync >/dev/null 2>&1; then
        if ! rsync -a "$FINAL_DIR/" "$OFF_TMP/"; then
            rm -rf -- "$OFF_TMP"
            die "offsite rsync failed; old backups kept" 1
        fi
    else
        if ! cp -a "$FINAL_DIR/." "$OFF_TMP/"; then
            rm -rf -- "$OFF_TMP"
            die "offsite copy failed; old backups kept" 1
        fi
    fi
    rm -rf -- "$OFF_DEST"
    mv -- "$OFF_TMP" "$OFF_DEST"
    log "offsite copy complete: $OFF_DEST"
fi

if [ -n "$BACKUP_OFFSITE_COMMAND" ]; then
    log "running BACKUP_OFFSITE_COMMAND"
    if ! sh -c "$BACKUP_OFFSITE_COMMAND \"\$1\"" backup "$FINAL_DIR"; then
        die "BACKUP_OFFSITE_COMMAND failed; old backups kept" 1
    fi
fi

prune_old_batches() {
    local target_dir="$1"
    local now retention_seconds min_keep idx name dir epoch
    local candidate
    local batches=()
    [ -d "$target_dir" ] || return 0
    now="$(date -u +%s)"
    retention_seconds=$((BACKUP_RETENTION_DAYS * 86400))
    min_keep="$BACKUP_MIN_KEEP"
    for candidate in "$target_dir"/backup_*; do
        [ -d "$candidate" ] || continue
        batches+=("$(basename -- "$candidate")")
    done
    [ "${#batches[@]}" -gt 0 ] || return 0
    mapfile -t batches < <(printf '%s\n' "${batches[@]}" | LC_ALL=C sort -r)
    idx=0
    for name in "${batches[@]}"; do
        idx=$((idx + 1))
        [ "$name" = "$BATCH_NAME" ] && continue
        [ "$idx" -le "$min_keep" ] && continue
        dir="$target_dir/$name"
        epoch=""
        if [ -f "$dir/manifest.json" ]; then
            epoch="$(sed -n 's/.*"created_epoch":[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$dir/manifest.json" | head -n 1)"
        fi
        if ! [[ "$epoch" =~ ^[0-9]+$ ]]; then
            epoch="$(stat -c %Y "$dir" 2>/dev/null || echo "$now")"
        fi
        if [ $((now - epoch)) -gt "$retention_seconds" ]; then
            log "retention: removing expired batch $name from $target_dir (keep >= $min_keep, retention ${BACKUP_RETENTION_DAYS}d)"
            rm -rf -- "$dir"
        fi
    done
}
prune_old_batches "$BACKUP_DIR"
if [ -n "$BACKUP_OFFSITE_DIR" ] && [ -d "$BACKUP_OFFSITE_DIR" ]; then
    prune_old_batches "$BACKUP_OFFSITE_DIR"
fi

log "backup complete: $FINAL_DIR"
printf '%s\n' "$FINAL_DIR"
