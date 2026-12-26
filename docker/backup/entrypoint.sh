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

STOP=0
on_signal() {
    STOP=1
    log "signal received; stopping after the current run"
}
trap on_signal TERM INT

run_once() {
    local batch status
    log "starting backup run"
    if [ "${BACKUP_VERIFY_AFTER:-1}" = "1" ]; then
        # backup.sh still hash-verifies before retention; the full decrypt verify runs below.
        export BACKUP_VERIFY_DELEGATED=1
    fi
    if batch="$(backup.sh)"; then
        log "backup run succeeded: $batch"
        if [ "${BACKUP_VERIFY_AFTER:-1}" = "1" ]; then
            if backup-verify.sh --latest; then
                log "verify-after-backup passed"
            else
                log "verify-after-backup FAILED"
                return 1
            fi
        fi
        return 0
    else
        status=$?
        log "backup run failed (exit $status)"
        return 1
    fi
}

if [ "${BACKUP_ON_START:-0}" = "1" ]; then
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
