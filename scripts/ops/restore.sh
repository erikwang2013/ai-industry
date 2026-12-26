#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
LOG_TAG=restore
# shellcheck source=scripts/ops/_common.sh
. "$SCRIPT_DIR/_common.sh"

usage() {
    cat <<'EOF'
Usage: restore.sh --backup-dir DIR --target-db DB --confirm [options]

Options:
  --backup-dir DIR   Backup batch directory (or --latest to use newest under BACKUP_DIR)
  --target-db DB     Target database (must not exist unless --force is given)
  --confirm          Required acknowledgement for a destructive restore
  --schema NAME      Restore only one schema dump (for example tenant_42)
  --force            Allow restoring into an existing database or into the source db name
  --with-globals     Apply globals (roles) dump before the database restore (full restore only)
  --env-file FILE    Load DB_*/BACKUP_* variables from FILE before reading the environment

Safety defaults: refuses without --confirm, refuses an existing target database without
--force, and refuses the source database name from the manifest without --force.
EOF
}

ENV_FILE_ARG=""
BACKUP_PATH=""
USE_LATEST=0
TARGET_DB=""
CONFIRMED=0
FORCE=0
SCHEMA_NAME=""
WITH_GLOBALS=0

while [ $# -gt 0 ]; do
    case "$1" in
        --backup-dir)
            [ $# -ge 2 ] || die "--backup-dir requires a path" 2
            BACKUP_PATH="$2"
            shift 2
            ;;
        --latest)
            USE_LATEST=1
            shift
            ;;
        --target-db)
            [ $# -ge 2 ] || die "--target-db requires a name" 2
            TARGET_DB="$2"
            shift 2
            ;;
        --confirm)
            CONFIRMED=1
            shift
            ;;
        --force)
            FORCE=1
            shift
            ;;
        --schema)
            [ $# -ge 2 ] || die "--schema requires a name" 2
            SCHEMA_NAME="$2"
            shift 2
            ;;
        --with-globals)
            WITH_GLOBALS=1
            shift
            ;;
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
resolve_pg_env

[ "$CONFIRMED" = "1" ] || die "refusing to restore without --confirm" 2
[ -n "$TARGET_DB" ] || die "--target-db is required" 2
[[ "$TARGET_DB" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || die "invalid target database name: $TARGET_DB" 2
if [ -n "$SCHEMA_NAME" ]; then
    [[ "$SCHEMA_NAME" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || die "invalid schema name: $SCHEMA_NAME" 2
    [ "$WITH_GLOBALS" = "0" ] || die "--with-globals cannot be combined with --schema" 2
fi

if [ "$USE_LATEST" = "1" ] || [ -z "$BACKUP_PATH" ]; then
    base="$(resolve_backup_dir)"
    BACKUP_PATH="$(find_latest_backup "$base")"
    [ -n "$BACKUP_PATH" ] || die "no backup batches found under $base" 1
fi
[ -d "$BACKUP_PATH" ] || die "backup directory not found: $BACKUP_PATH" 1
BACKUP_PATH="$(CDPATH= cd -- "$BACKUP_PATH" && pwd)"
manifest="$BACKUP_PATH/manifest.json"
[ -f "$manifest" ] || die "manifest.json missing in $BACKUP_PATH" 1
json_valid "$manifest" || die "manifest.json is not valid JSON: $manifest" 1

version="$(sed -n 's/^  "version": *\([0-9][0-9]*\).*/\1/p' "$manifest" | head -n 1)"
[[ "$version" =~ ^[0-9]+$ ]] || die "manifest missing numeric version" 1
[ "$version" -eq 1 ] || die "unsupported manifest version: $version" 1
SOURCE_DB="$(sed -n 's/^  "database": *"\([^"]*\)".*/\1/p' "$manifest" | head -n 1)"
[ -n "$SOURCE_DB" ] || die "manifest missing database field" 1

if [ "$TARGET_DB" = "$SOURCE_DB" ] && [ "$FORCE" != "1" ]; then
    die "refusing to restore into source database '$SOURCE_DB' without --force" 1
fi

command -v psql >/dev/null 2>&1 || die "psql not found (check PG_BIN/PATH)" 1
command -v pg_restore >/dev/null 2>&1 || die "pg_restore not found (check PG_BIN/PATH)" 1

maintenance_db=postgres
target_exists="$(psql -X -q -w -At -d "$maintenance_db" -c "select 1 from pg_database where datname = '$TARGET_DB'" 2>/dev/null)" \
    || die "cannot connect to PostgreSQL to check target database" 1
TARGET_EXISTS=0
[ "$target_exists" = "1" ] && TARGET_EXISTS=1
if [ "$TARGET_EXISTS" = "1" ] && [ "$FORCE" != "1" ]; then
    die "target database '$TARGET_DB' already exists; pass --force to allow restore into it" 1
fi

mapfile -t entries < <(manifest_file_lines "$manifest")
[ "${#entries[@]}" -gt 0 ] || die "manifest lists no files" 1

SELECTED_LINE=""
GLOBALS_LINE=""
for line in "${entries[@]}"; do
    kind="$(entry_field "$line" kind)"
    if [ -n "$SCHEMA_NAME" ]; then
        schema="$(entry_field "$line" schema)"
        if [ "$kind" = "schema" ] && [ "$schema" = "$SCHEMA_NAME" ]; then
            SELECTED_LINE="$line"
        fi
    else
        if [ "$kind" = "full" ] && [ -z "$SELECTED_LINE" ]; then
            SELECTED_LINE="$line"
        fi
    fi
    if [ "$kind" = "globals" ]; then
        GLOBALS_LINE="$line"
    fi
done
if [ -n "$SCHEMA_NAME" ]; then
    [ -n "$SELECTED_LINE" ] || die "schema dump for '$SCHEMA_NAME' not found in backup manifest" 1
else
    [ -n "$SELECTED_LINE" ] || die "full database dump not found in backup manifest" 1
fi
if [ "$WITH_GLOBALS" = "1" ]; then
    [ -n "$GLOBALS_LINE" ] || die "--with-globals requested but backup has no globals dump" 1
fi

selected_name="$(entry_field "$SELECTED_LINE" name)"
selected_sha="$(entry_field "$SELECTED_LINE" sha256)"
selected_bytes="$(entry_number "$SELECTED_LINE" bytes)"
selected_enc="$(entry_bool "$SELECTED_LINE" encrypted)"
is_safe_relative_name "$selected_name" || die "unsafe file name in manifest: $selected_name" 1
selected_path="$BACKUP_PATH/$selected_name"
[ -f "$selected_path" ] || die "backup file missing: $selected_name" 1
actual_bytes="$(file_size "$selected_path")"
[ "$actual_bytes" = "$selected_bytes" ] || die "size mismatch for $selected_name: manifest=$selected_bytes actual=$actual_bytes" 1
actual_sha="$(file_sha256 "$selected_path")"
[ "$actual_sha" = "$selected_sha" ] || die "sha256 mismatch for $selected_name" 1

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-restore.XXXXXX")"
chmod 700 "$TMP_DIR"
CREATED_TARGET=0
cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    if [ "$rc" -ne 0 ] && [ "$CREATED_TARGET" = "1" ]; then
        psql -X -q -w -d "$maintenance_db" -c "drop database if exists \"$TARGET_DB\" with (force)" >/dev/null 2>&1 || true
    fi
    rm -rf -- "$TMP_DIR"
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

decrypt_selected() {
    if [ "$selected_enc" = "true" ]; then
        [ -n "${BACKUP_PASSPHRASE:-}" ] || die "BACKUP_PASSPHRASE is required to decrypt $selected_name" 1
        command -v openssl >/dev/null 2>&1 || die "openssl not found (required for decryption)" 1
        local plain="$TMP_DIR/restore.dump"
        if ! openssl enc -d -aes-256-cbc -pbkdf2 -pass env:BACKUP_PASSPHRASE -in "$selected_path" -out "$plain" 2>/dev/null; then
            rm -f -- "$plain"
            die "failed to decrypt $selected_name (wrong BACKUP_PASSPHRASE or corrupt file)" 1
        fi
        chmod 600 "$plain"
        local magic
        magic="$(head -c 5 "$plain")"
        [ "$magic" = "PGDMP" ] || die "decrypted $selected_name is not a pg_dump custom-format archive" 1
        PLAIN_DUMP="$plain"
    else
        PLAIN_DUMP="$selected_path"
    fi
}
PLAIN_DUMP=""

apply_globals() {
    local gname gsha gbytes genc gpath gplain
    gname="$(entry_field "$GLOBALS_LINE" name)"
    gsha="$(entry_field "$GLOBALS_LINE" sha256)"
    gbytes="$(entry_number "$GLOBALS_LINE" bytes)"
    genc="$(entry_bool "$GLOBALS_LINE" encrypted)"
    is_safe_relative_name "$gname" || die "unsafe file name in manifest: $gname" 1
    gpath="$BACKUP_PATH/$gname"
    [ -f "$gpath" ] || die "globals file missing: $gname" 1
    [ "$(file_size "$gpath")" = "$gbytes" ] || die "size mismatch for $gname" 1
    [ "$(file_sha256 "$gpath")" = "$gsha" ] || die "sha256 mismatch for $gname" 1
    if [ "$genc" = "true" ]; then
        [ -n "${BACKUP_PASSPHRASE:-}" ] || die "BACKUP_PASSPHRASE is required to decrypt $gname" 1
        command -v openssl >/dev/null 2>&1 || die "openssl not found (required for decryption)" 1
        gplain="$TMP_DIR/globals.sql"
        if ! openssl enc -d -aes-256-cbc -pbkdf2 -pass env:BACKUP_PASSPHRASE -in "$gpath" -out "$gplain" 2>/dev/null; then
            rm -f -- "$gplain"
            die "failed to decrypt $gname" 1
        fi
        chmod 600 "$gplain"
    else
        gplain="$gpath"
    fi
    log "applying globals (roles) from $gname"
    if ! psql -X -q -w -d "$maintenance_db" -v ON_ERROR_STOP=0 -f "$gplain" >/dev/null; then
        die "failed to apply globals from $gname" 1
    fi
    rm -f -- "$TMP_DIR/globals.sql"
}

decrypt_selected

if [ "$WITH_GLOBALS" = "1" ]; then
    apply_globals
fi

if [ "$TARGET_EXISTS" = "1" ]; then
    log "restoring into existing database '$TARGET_DB' (--force)"
else
    log "creating target database '$TARGET_DB'"
    if ! psql -X -q -w -d "$maintenance_db" -v ON_ERROR_STOP=1 -c "create database \"$TARGET_DB\"" >/dev/null; then
        die "failed to create target database '$TARGET_DB'" 1
    fi
    CREATED_TARGET=1
fi

if [ -n "$SCHEMA_NAME" ] && [ "$TARGET_EXISTS" = "1" ]; then
    log "dropping existing schema \"$SCHEMA_NAME\" in '$TARGET_DB' before schema restore (--force)"
    if ! psql -X -q -w -d "$TARGET_DB" -v ON_ERROR_STOP=1 -c "drop schema if exists \"$SCHEMA_NAME\" cascade" >/dev/null; then
        die "failed to drop existing schema '$SCHEMA_NAME'" 1
    fi
fi

RESTORE_ARGS=(-w --exit-on-error --single-transaction -d "$TARGET_DB")
if [ -z "$SCHEMA_NAME" ] && [ "$TARGET_EXISTS" = "1" ]; then
    RESTORE_ARGS+=(--clean --if-exists)
fi

log "restoring $selected_name into database '$TARGET_DB'${SCHEMA_NAME:+ (schema $SCHEMA_NAME)}"
if ! pg_restore "${RESTORE_ARGS[@]}" "$PLAIN_DUMP"; then
    die "pg_restore failed; target database may be incomplete" 1
fi

if [ -z "$SCHEMA_NAME" ] && [ "$WITH_GLOBALS" != "1" ]; then
    if [ -n "$GLOBALS_LINE" ]; then
        globals_name="$(entry_field "$GLOBALS_LINE" name)"
        log "NOTE: globals (roles) were not restored; re-run with --with-globals or apply $BACKUP_PATH/$globals_name manually"
    else
        log "NOTE: backup contains no globals dump; roles must already exist in the target cluster"
    fi
fi

if [ -n "$SCHEMA_NAME" ]; then
    printf 'RESTORE OK: %s -> database %s (schema %s)\n' "$BACKUP_PATH" "$TARGET_DB" "$SCHEMA_NAME"
else
    printf 'RESTORE OK: %s -> database %s\n' "$BACKUP_PATH" "$TARGET_DB"
fi
