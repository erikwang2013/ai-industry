#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
LOG_TAG=restore-drill
# shellcheck source=scripts/ops/_common.sh
. "$SCRIPT_DIR/_common.sh"

usage() {
    cat <<'EOF'
Usage: restore-drill.sh [--latest | --backup-dir DIR] [DIR] [--report FILE] [--env-file FILE]

Runs a restore drill against the newest (or given) backup batch:
  1. backup-verify.sh on the batch
  2. restore the full dump into a unique temporary database
     ai_industry_restore_drill_<UTC>_<pid>
  3. sanity checks: core key tables, core.erik_operation_log / core.erik_sys_tenant queryable,
     restored schema count matches the manifest
  4. drop the temporary database (also via trap on failure)
A structured JSON report is printed to stdout; --report also writes it to FILE.
Exit code is 0 only when every check passes.
EOF
}

ENV_FILE_ARG=""
BACKUP_PATH=""
USE_LATEST=0
REPORT_FILE=""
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
        --report)
            [ $# -ge 2 ] || die "--report requires a path" 2
            REPORT_FILE="$2"
            shift 2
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
        -*)
            die "unknown argument: $1" 2
            ;;
        *)
            [ -z "$BACKUP_PATH" ] || die "unexpected argument: $1" 2
            BACKUP_PATH="$1"
            shift
            ;;
    esac
done

load_default_env_file "$ENV_FILE_ARG"
resolve_pg_env

START_EPOCH="$(date -u +%s)"
STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-restore-drill.XXXXXX")"
chmod 700 "$TMP_DIR"

CHECKS_JSON=()
OVERALL_OK=1
ERROR_MSG=""
DRILL_DB=""
DRILL_DB_DROPPED=0

trim_detail() {
    printf '%s' "${1-}" | tr '\n\r\t' '   ' | cut -c1-400
}

add_check() {
    local name="$1" passed="$2" detail="$3" pbool=false
    if [ "$passed" = "1" ]; then
        pbool=true
    else
        OVERALL_OK=0
        if [ -z "$ERROR_MSG" ]; then
            ERROR_MSG="${name}: ${detail}"
        fi
    fi
    CHECKS_JSON+=("{\"name\":\"$(json_escape "$name")\",\"passed\":$pbool,\"detail\":\"$(json_escape "$detail")\"}")
}

combine_output() {
    local out=""
    if [ -f "$1" ]; then
        out="$(<"$1")"
    fi
    if [ -f "$2" ]; then
        if [ -n "$out" ]; then
            out+=$'\n'
        fi
        out+="$(<"$2")"
    fi
    trim_detail "$out"
}

run_psql() {
    psql -X -q -w -At -v ON_ERROR_STOP=1 -d "$DRILL_DB" -c "$1" 2>"$TMP_DIR/psql.err"
}

psql_error() {
    if [ -f "$TMP_DIR/psql.err" ]; then
        trim_detail "$(<"$TMP_DIR/psql.err")"
    fi
}

drop_drill_db() {
    [ -n "$DRILL_DB" ] || return 0
    [ "$DRILL_DB_DROPPED" = "0" ] || return 0
    if psql -X -q -w -d postgres -c "drop database if exists \"$DRILL_DB\" with (force)" >/dev/null 2>&1; then
        DRILL_DB_DROPPED=1
        return 0
    fi
    return 1
}

cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    drop_drill_db || true
    rm -rf -- "$TMP_DIR"
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

finish() {
    local exit_code="${1:-1}" end_epoch finish_at duration checks="" check ok_bool=false report
    [ "$OVERALL_OK" = "1" ] || exit_code=1
    end_epoch="$(date -u +%s)"
    finish_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    duration=$((end_epoch - START_EPOCH))
    if [ "$OVERALL_OK" = "1" ]; then
        ok_bool=true
    fi
    for check in "${CHECKS_JSON[@]}"; do
        if [ -n "$checks" ]; then
            checks+=$',\n'
        fi
        checks+="    $check"
    done
    report="$(cat <<EOF
{
  "success": $ok_bool,
  "backup_dir": "$(json_escape "$BACKUP_PATH")",
  "temp_database": "$(json_escape "$DRILL_DB")",
  "started_at": "$STARTED_AT",
  "finished_at": "$finish_at",
  "duration_seconds": $duration,
  "checks": [
$checks
  ],
  "error": "$(json_escape "$ERROR_MSG")"
}
EOF
)"
    printf '%s\n' "$report"
    if [ -n "$REPORT_FILE" ]; then
        printf '%s\n' "$report" >"$REPORT_FILE"
    fi
    if [ -n "${DRILL_REPORT_DIR:-}" ]; then
        mkdir -p "$DRILL_REPORT_DIR"
        drill_report_file="$DRILL_REPORT_DIR/restore-drill-$(date -u +%Y%m%dT%H%M%SZ)-$$.json"
        printf '%s\n' "$report" >"$drill_report_file"
    fi
    exit "$exit_code"
}

if [ "$USE_LATEST" = "1" ] || [ -z "$BACKUP_PATH" ]; then
    base="$(resolve_backup_dir)"
    BACKUP_PATH="$(find_latest_backup "$base")"
    if [ -z "$BACKUP_PATH" ]; then
        add_check backup_dir 0 "no backup batches found under $base"
        finish 1
    fi
fi
if [ ! -d "$BACKUP_PATH" ]; then
    add_check backup_dir 0 "backup directory not found: $BACKUP_PATH"
    finish 1
fi
BACKUP_PATH="$(CDPATH= cd -- "$BACKUP_PATH" && pwd)"
add_check backup_dir 1 "$BACKUP_PATH"

command -v psql >/dev/null 2>&1 || { add_check psql_available 0 "psql not found (check PG_BIN/PATH)"; finish 1; }

if bash "$SCRIPT_DIR/backup-verify.sh" "$BACKUP_PATH" >"$TMP_DIR/verify.out" 2>"$TMP_DIR/verify.err"; then
    add_check backup_verify 1 "$(combine_output "$TMP_DIR/verify.out" "")"
else
    add_check backup_verify 0 "$(combine_output "$TMP_DIR/verify.err" "$TMP_DIR/verify.out")"
    finish 1
fi

DRILL_DB="ai_industry_restore_drill_$(date -u +%Y%m%dT%H%M%SZ)_$$"
log "restoring $BACKUP_PATH into temporary database $DRILL_DB"
if bash "$SCRIPT_DIR/restore.sh" --backup-dir "$BACKUP_PATH" --target-db "$DRILL_DB" --confirm >"$TMP_DIR/restore.out" 2>"$TMP_DIR/restore.err"; then
    add_check restore_full 1 "$(combine_output "$TMP_DIR/restore.out" "")"
else
    add_check restore_full 0 "$(combine_output "$TMP_DIR/restore.err" "$TMP_DIR/restore.out")"
    finish 1
fi

KEY_TABLES_SQL="select count(*) from information_schema.tables where table_schema = 'core' and table_name in ('erik_sys_tenant','erik_sys_user','erik_operation_log','erik_sys_config','erik_sys_role','erik_sys_org','erik_attachment','erik_migrations')"
if key_count="$(run_psql "$KEY_TABLES_SQL")"; then
    if [ "$key_count" = "8" ]; then
        add_check core_key_tables 1 "$key_count/8"
    else
        add_check core_key_tables 0 "expected 8 core key tables, found $key_count"
    fi
else
    add_check core_key_tables 0 "query failed: $(psql_error)"
fi

if op_log_count="$(run_psql "select count(*) from core.erik_operation_log")" && [[ "$op_log_count" =~ ^[0-9]+$ ]]; then
    add_check operation_log_queryable 1 "count=$op_log_count"
else
    add_check operation_log_queryable 0 "core.erik_operation_log query failed: $(psql_error)"
fi

if tenant_count="$(run_psql "select count(*) from core.erik_sys_tenant")" && [[ "$tenant_count" =~ ^[0-9]+$ ]]; then
    add_check sys_tenant_queryable 1 "count=$tenant_count"
else
    add_check sys_tenant_queryable 0 "core.erik_sys_tenant query failed: $(psql_error)"
fi

manifest="$BACKUP_PATH/manifest.json"
expected_schemas="$(sed -n 's/^  "schemas": *\[\(.*\)\],*$/\1/p' "$manifest" | head -n 1)"
expected_count="$(printf '%s' "$expected_schemas" | { grep -o '"[^"]*"' || true; } | wc -l | tr -d '[:space:]')"
[ -n "$expected_count" ] || expected_count=0
if schema_count="$(run_psql "select count(*) from pg_namespace where nspname = 'core' or nspname ~ '^(tenant_|archive_)'")" && [[ "$schema_count" =~ ^[0-9]+$ ]]; then
    if [ "$schema_count" = "$expected_count" ] && [ "$schema_count" -ge 1 ]; then
        add_check schema_count 1 "restored=$schema_count expected=$expected_count"
    else
        add_check schema_count 0 "restored=$schema_count expected=$expected_count"
    fi
else
    add_check schema_count 0 "schema count query failed: $(psql_error)"
fi

if drop_drill_db && [ "$(psql -X -q -w -At -d postgres -c "select 1 from pg_database where datname = '$DRILL_DB'" 2>/dev/null)" != "1" ]; then
    add_check temp_database_cleanup 1 "dropped $DRILL_DB"
else
    add_check temp_database_cleanup 0 "failed to drop temporary database $DRILL_DB"
fi

if [ "$OVERALL_OK" = "1" ]; then
    finish 0
else
    finish 1
fi
