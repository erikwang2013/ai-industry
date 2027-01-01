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
drill_fail_file="$state_dir/last_drill_failure_epoch"

STOP=0
on_signal() {
    STOP=1
    log "signal received; stopping after the current run"
}
trap on_signal TERM INT

prune_wal_archive() {
    local wal_dir="${WAL_ARCHIVE_DIR:-/wal-archive}"
    local days="${WAL_RETENTION_DAYS:-30}"
    local backup_dir="${BACKUP_DIR:-/backups}"
    case "$days" in ''|*[!0-9]*) log "invalid WAL_RETENTION_DAYS=$days; skipping WAL retention"; return 0 ;; esac
    [ -d "$wal_dir" ] || return 0
    if [ ! -w "$wal_dir" ]; then
        log "WARNING: WAL archive $wal_dir is not writable; skipping retention"
        return 0
    fi
    find "$wal_dir" -maxdepth 1 -type f -name '*.partial' -mmin +60 -delete 2>/dev/null || true

    # PITR needs the WAL chain starting from the oldest retained basebackup:
    # files newer than the oldest kept basebackup must never be pruned, and
    # timeline .history / .backup markers are always kept.
    local oldest_epoch="" manifest epoch
    for manifest in "$backup_dir"/backup_*/manifest.json; do
        [ -f "$manifest" ] || continue
        grep -q '"basebackup":[[:space:]]*true' "$manifest" 2>/dev/null || continue
        epoch="$(sed -n 's/.*"created_epoch":[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$manifest" | head -n 1)"
        case "$epoch" in ''|*[!0-9]*) continue ;; esac
        if [ -z "$oldest_epoch" ] || [ "$epoch" -lt "$oldest_epoch" ]; then
            oldest_epoch="$epoch"
        fi
    done
    if [ "$days" -lt 1 ]; then
        log "WAL_RETENTION_DAYS=$days < 1; keeping all WAL archive segments"
        return 0
    fi

    local now cutoff cutoff_by_days wal name mtime
    now="$(date -u +%s)"
    cutoff_by_days=$((now - days * 86400))
    if [ -z "$oldest_epoch" ]; then
        log "WARNING: no retained basebackup found; PITR is unavailable and WAL segments older than ${days}d are pruned"
        cutoff="$cutoff_by_days"
    else
        cutoff="$oldest_epoch"
        if [ "$cutoff_by_days" -lt "$cutoff" ]; then
            cutoff="$cutoff_by_days"
        fi
    fi

    for wal in "$wal_dir"/*; do
        [ -f "$wal" ] || continue
        name="$(basename -- "$wal")"
        case "$name" in
            *.history|*.backup|*.partial) continue ;;
        esac
        # Only prune 24-char WAL segment names.
        case "$name" in
            [0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f][0-9A-Fa-f]) ;;
            *) continue ;;
        esac
        mtime="$(stat -c %Y "$wal" 2>/dev/null || echo 0)"
        case "$mtime" in ''|*[!0-9]*) continue ;; esac
        if [ "$mtime" -gt 0 ] && [ "$mtime" -lt "$cutoff" ]; then
            rm -f -- "$wal"
        fi
    done
}

run_drill_if_due() {
    local now last last_fail retry_interval
    now="$(date -u +%s)"
    retry_interval="${DRILL_RETRY_SECONDS:-3600}"
    case "$retry_interval" in ''|*[!0-9]*) retry_interval=3600 ;; esac
    if [ -s "$drill_file" ]; then
        last="$(cat "$drill_file" 2>/dev/null || echo 0)"
        case "$last" in ''|*[!0-9]*) last=0 ;; esac
        if [ "$drill_interval" -eq 0 ] || [ $((now - last)) -lt "$drill_interval" ]; then
            return 0
        fi
    fi
    if [ -s "$drill_fail_file" ]; then
        last_fail="$(cat "$drill_fail_file" 2>/dev/null || echo 0)"
        case "$last_fail" in ''|*[!0-9]*) last_fail=0 ;; esac
        if [ $((now - last_fail)) -lt "$retry_interval" ]; then
            return 0
        fi
    fi
    log "starting scheduled restore drill"
    if DRILL_REPORT_DIR="${DRILL_REPORT_DIR:-$state_dir/drills}" scheduled-drill.sh --latest; then
        log "scheduled restore drill passed"
        printf '%s\n' "$now" >"$drill_file"
        rm -f -- "$drill_fail_file"
    else
        log "scheduled restore drill FAILED (report written to ${DRILL_REPORT_DIR:-$state_dir/drills}); retrying in ${retry_interval}s"
        printf '%s\n' "$now" >"$drill_fail_file"
    fi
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
        if [ "$status" -eq 3 ]; then
            log "backup disabled (BACKUP_ENABLED); success/failure state left unchanged"
            return 0
        fi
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
