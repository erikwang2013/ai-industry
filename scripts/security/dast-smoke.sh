#!/usr/bin/env bash
# Lightweight unauthenticated DAST smoke against a running AI Industry instance.
# Usage: BASE_URL=http://127.0.0.1:8000 bash scripts/security/dast-smoke.sh
set -euo pipefail

BASE_URL="${BASE_URL:-http://127.0.0.1:8000}"
BASE_URL="${BASE_URL%/}"
TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-dast.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT
FAILED=0

request() {
    local name="$1" method="$2" path="$3" expected="$4"; shift 4
    local headers_file="$TMP_DIR/${name}.headers" body_file="$TMP_DIR/${name}.body"
    local status
    status="$(curl -sS -o "$body_file" -D "$headers_file" -w '%{http_code}' -X "$method" "$@" "${BASE_URL}${path}")"
    if printf '%s' " $expected " | grep -q " ${status} "; then
        echo "PASS  ${name}: ${method} ${path} -> ${status}"
    else
        echo "FAIL  ${name}: ${method} ${path} -> ${status} (expected ${expected})" >&2
        head -c 300 "$body_file" >&2 || true
        echo >&2
        FAILED=1
    fi
}

header_contains() {
    local name="$1" header="$2" needle="$3"
    if grep -iq "^${header}:.*${needle}" "$TMP_DIR/${name}.headers"; then
        echo "PASS  header ${header} contains ${needle}"
    else
        echo "FAIL  header ${header} missing ${needle}" >&2
        FAILED=1
    fi
}

header_exists() {
    local name="$1" header="$2"
    if grep -iq "^${header}:" "$TMP_DIR/${name}.headers"; then
        echo "PASS  header ${header} present"
    else
        echo "FAIL  header ${header} missing" >&2
        FAILED=1
    fi
}

request health GET /healthz "200 503"
if [ -f "$TMP_DIR/health.headers" ]; then
    header_exists health "X-Request-Id"
    header_contains health "X-Content-Type-Options" "nosniff"
    header_contains health "X-Frame-Options" "SAMEORIGIN"
fi

request me_unauth GET /api/v1/me "401"
request admin_unauth GET /api/v1/admin/features "401"
request metrics_no_token GET /metrics "403"
request metrics_bad_token GET /metrics "403" -H "Authorization: Bearer invalid-token"
request login_bad_credentials POST /api/v1/auth/login "401 422 403" \
    -H "Content-Type: application/json" -d '{"tenant_code":"__missing__","username":"__none__","password":"invalid"}'
request hidden_env GET /.env "403 404"
request hidden_git GET /.git/config "403 404"
request h5_shell GET /h5 "200 503"
request admin_redirect GET /admin "302 200"

if [ -n "${METRICS_TOKEN:-}" ]; then
    request metrics_valid GET /metrics "200" -H "Authorization: Bearer ${METRICS_TOKEN}"
    if grep -q 'ai_industry_up ' "$TMP_DIR/metrics_valid.body"; then
        echo "PASS  metrics body exposes ai_industry_up"
    else
        echo "FAIL  metrics body missing ai_industry_up" >&2
        FAILED=1
    fi
fi

if [ "$FAILED" -ne 0 ]; then
    echo "DAST smoke FAILED" >&2
    exit 1
fi

echo "DAST smoke passed against ${BASE_URL}"
