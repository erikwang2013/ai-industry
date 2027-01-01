#!/usr/bin/env bash
# Container healthcheck for the backup service.
# Fails when backups are disabled, when no successful backup is recent enough,
# when the most recent attempt failed after the last success, or when a mounted
# backup/WAL/attachment volume is nearly full.
set -euo pipefail

state_dir="${BACKUP_STATE_DIR:-/backups/.backup-state}"
max_age="${BACKUP_HEALTH_MAX_AGE_SECONDS:-172800}"
ok_file="$state_dir/last_success_epoch"
fail_file="$state_dir/last_failure_epoch"
min_free_percent="${DISK_MIN_FREE_PERCENT:-5}"

enabled="${BACKUP_ENABLED:-1}"
case "$(printf '%s' "$enabled" | tr '[:upper:]' '[:lower:]')" in
    0|false|off|no|disabled)
        echo "backup is disabled (BACKUP_ENABLED=$enabled); no backups are being taken"
        exit 1
        ;;
esac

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

check_disk() {
    local dir="$1" avail_kb total_kb pct
    [ -d "$dir" ] || return 0
    avail_kb="$(df -Pk "$dir" 2>/dev/null | awk 'NR==2 {print $4}')"
    total_kb="$(df -Pk "$dir" 2>/dev/null | awk 'NR==2 {print $2}')"
    case "$avail_kb" in ''|*[!0-9]*) return 0 ;; esac
    case "$total_kb" in ''|*[!0-9]*) return 0 ;; esac
    [ "$total_kb" -gt 0 ] || return 0
    pct=$(( avail_kb * 100 / total_kb ))
    if [ "$pct" -lt "$min_free_percent" ]; then
        echo "disk free on $dir is ${pct}% (< ${min_free_percent}%)"
        return 1
    fi
    return 0
}

check_disk "${BACKUP_DIR:-/backups}" || exit 1
check_disk "${WAL_ARCHIVE_DIR:-/wal-archive}" || exit 1

# BACKUP_EXTRA_DIRS is a comma-separated name=path list (e.g. attachments=/attachments).
if [ -n "${BACKUP_EXTRA_DIRS:-}" ]; then
    IFS=',' read -ra extra_entries <<< "${BACKUP_EXTRA_DIRS}"
    for entry in "${extra_entries[@]}"; do
        extra_path="${entry#*=}"
        [ -n "$extra_path" ] && [ "$extra_path" != "$entry" ] && { check_disk "$extra_path" || exit 1; }
    done
fi

exit 0
