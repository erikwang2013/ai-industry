#!/usr/bin/env bash
set -uo pipefail

log() {
    printf '%s [backup-loop] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

interval="${BACKUP_INTERVAL_SECONDS:-86400}"
case "$interval" in
    ''|*[!0-9]*) log "invalid BACKUP_INTERVAL_SECONDS=$interval"; exit 2 ;;
esac
if [ "$interval" -lt 1 ]; then
    log "invalid BACKUP_INTERVAL_SECONDS=$interval (must be >= 1)"
    exit 2
fi

drill_interval="${DRILL_INTERVAL_SECONDS:-604800}"
case "$drill_interval" in
    ''|*[!0-9]*) log "invalid DRILL_INTERVAL_SECONDS=$drill_interval"; exit 2 ;;
esac

state_dir="${BACKUP_STATE_DIR:-/backups/.backup-state}"
mkdir -p "$state_dir" 2>/dev/null || true
ok_file="$state_dir/last_success_epoch"
fail_file="$state_dir/last_failure_epoch"
drill_file="$state_dir/last_drill_attempt_epoch"

STOP=0
on_signal() {
    STOP=1
    log "signal received; stopping after the current run"
}
trap on_signal TERM INT

prune_wal_archive() {
    local wal_dir="${WAL_ARCHIVE_DIR:-/wal-archive}"
    local days="${WAL_RETENTION_DAYS:-30}"
    case "$days" in ''|*[!0-9]*) log "invalid WAL_RETENTION_DAYS=$days; skipping WAL retention"; return 0 ;; esac
    [ -d "$wal_dir" ] || return 0
    if [ ! -w "$wal_dir" ]; then
        log "WARNING: WAL archive $wal_dir is not writable; skipping retention"
        return 0
    fi
    find "$wal_dir" -maxdepth 1 -type f -name '*.partial' -mmin +60 -delete 2>/dev/null || true
    if [ "$days" -ge 1 ]; then
        find "$wal_dir" -maxdepth 1 -type f ! -name '*.partial' -mtime +"$days" -delete 2>/dev/null || true
    fi
}

run_drill_if_due() {
    local now last
    now="$(date -u +%s)"
    if [ -s "$drill_file" ]; then
        last="$(cat "$drill_file" 2>/dev/null || echo 0)"
        case "$last" in ''|*[!0-9]*) last=0 ;; esac
        if [ "$drill_interval" -eq 0 ] || [ $((now - last)) -lt "$drill_interval" ]; then
            return 0
        fi
    fi
    log "starting scheduled restore drill"
    if DRILL_REPORT_DIR="${DRILL_REPORT_DIR:-$state_dir/drills}" scheduled-drill.sh --latest; then
        log "scheduled restore drill passed"
    else
        log "scheduled restore drill FAILED (report written to ${DRILL_REPORT_DIR:-$state_dir/drills})"
    fi
    printf '%s\n' "$now" >"$drill_file"
}

run_once() {
    local batch status
    log "starting backup run"
    # backup.sh fully verifies the new batch (decrypt + hash) before publishing and pruning.
    if batch="$(backup.sh)"; then
        log "backup run succeeded: $batch"
        printf '%s\n' "$(date -u +%s)" >"$ok_file"
        rm -f -- "$fail_file"
        prune_wal_archive
        run_drill_if_due
        return 0
    else
        status=$?
        log "backup run failed (exit $status)"
        printf '%s\n' "$(date -u +%s)" >"$fail_file"
        return 1
    fi
}

if [ "${BACKUP_ON_START:-1}" = "1" ]; then
    run_once || true
fi

while [ "$STOP" -eq 0 ]; do
    sleep "$interval" &
    SLEEP_PID=$!
    wait "$SLEEP_PID" 2>/dev/null || true
    kill "$SLEEP_PID" 2>/dev/null || true
    wait "$SLEEP_PID" 2>/dev/null || true
    [ "$STOP" -eq 0 ] || break
    run_once || true
done

log "backup loop stopped"
