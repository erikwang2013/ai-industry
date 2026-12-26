#!/usr/bin/env bash
# Wrapper for periodic restore drills: writes a timestamped JSON report into
# OPS_DRILL_REPORT_DIR (default storage/app/drills) and exits non-zero on failure.
# Suggested cron: 15 3 * * 0 bash scripts/ops/scheduled-drill.sh
set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(CDPATH= cd -- "$SCRIPT_DIR/../.." && pwd)"
export DRILL_REPORT_DIR="${DRILL_REPORT_DIR:-$REPO_ROOT/storage/app/drills}"
mkdir -p "$DRILL_REPORT_DIR"

echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] starting restore drill (reports: $DRILL_REPORT_DIR)" >&2
if bash "$SCRIPT_DIR/restore-drill.sh" --latest "$@"; then
    echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] restore drill succeeded" >&2
else
    rc=$?
    echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] restore drill FAILED (exit $rc)" >&2
    exit "$rc"
fi
