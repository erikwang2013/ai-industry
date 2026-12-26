#!/usr/bin/env bash
# Local release security gate: secret scan + dependency audit + SBOM generation.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-/usr/local/php/bin/php}"
if [ ! -x "$PHP_BIN" ]; then
    PHP_BIN="$(command -v php)"
fi
export PATH="$(dirname "$PHP_BIN"):$PATH"

echo "==> Secret scan"
"$PHP_BIN" "$ROOT/scripts/security/scan-secrets.php" "$ROOT"

echo "==> Composer dependency audit"
if command -v composer >/dev/null 2>&1; then
    (cd "$ROOT" && composer audit --no-dev --no-interaction)
else
    echo "composer not found; skipping composer audit" >&2
fi

echo "==> SBOM (CycloneDX)"
SBOM_OUT="${SBOM_OUT:-$ROOT/build/sbom.cdx.json}"
"$PHP_BIN" "$ROOT/scripts/security/generate-sbom.php" "--output=$SBOM_OUT"

echo "Security gate passed."
