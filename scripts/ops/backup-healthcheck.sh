#!/usr/bin/env bash
# Container healthcheck for the backup service.
# Fails when no successful backup is recent enough, or when the most recent
# attempt failed after the last success.
set -euo pipefail

state_dir="${BACKUP_STATE_DIR:-/backups/.backup-state}"
max_age="${BACKUP_HEALTH_MAX_AGE_SECONDS:-172800}"
ok_file="$state_dir/last_success_epoch"
fail_file="$state_dir/last_failure_epoch"

[ -s "$ok_file" ] || { echo "no successful backup recorded"; exit 1; }

now="$(date -u +%s)"
last_ok="$(cat "$ok_file")"
case "$last_ok" in ''|*[!0-9]*) echo "invalid success timestamp"; exit 1 ;; esac

if [ $((now - last_ok)) -gt "$max_age" ]; then
    echo "last successful backup is $((now - last_ok))s old (max ${max_age}s)"
    exit 1
fi

if [ -s "$fail_file" ]; then
    last_fail="$(cat "$fail_file")"
    case "$last_fail" in
        ''|*[!0-9]*) ;;
        *)
            if [ "$last_fail" -gt "$last_ok" ]; then
                echo "most recent backup attempt failed at $last_fail"
                exit 1
            fi
            ;;
    esac
fi

exit 0
