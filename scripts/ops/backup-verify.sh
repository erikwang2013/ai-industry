#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
LOG_TAG=backup-verify
# shellcheck source=scripts/ops/_common.sh
. "$SCRIPT_DIR/_common.sh"

usage() {
    cat <<'EOF'
Usage: backup-verify.sh [--latest | --backup-dir DIR] [DIR] [--env-file FILE]

Validates a backup batch:
  - manifest.json is valid JSON and has a supported version
  - every file listed in manifest exists, matches bytes and sha256
  - when BACKUP_PASSPHRASE is set, encrypted files are decrypted and header-checked
    (PGDMP for dumps, gzip magic for compressed basebackup files)

With no DIR and no --backup-dir, or with --latest, the newest backup_* batch under
BACKUP_DIR (env or default) is verified.
EOF
}

ENV_FILE_ARG=""
BACKUP_PATH=""
USE_LATEST=0
while [ $# -gt 0 ]; do
    case "$1" in
        --latest)
            USE_LATEST=1
            shift
            ;;
        --backup-dir)
            [ $# -ge 2 ] || die "--backup-dir requires a path" 2
            BACKUP_PATH="$2"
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
database="$(sed -n 's/^  "database": *"\([^"]*\)".*/\1/p' "$manifest" | head -n 1)"
[ -n "$database" ] || die "manifest missing database field" 1
created_at="$(sed -n 's/^  "created_at": *"\([^"]*\)".*/\1/p' "$manifest" | head -n 1)"
[ -n "$created_at" ] || die "manifest missing created_at field" 1

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/ai-backup-verify.XXXXXX")"
chmod 700 "$TMP_DIR"
cleanup() {
    local rc=$?
    trap - EXIT INT TERM
    rm -rf -- "$TMP_DIR"
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mapfile -t entries < <(manifest_file_lines "$manifest")
[ "${#entries[@]}" -gt 0 ] || die "manifest lists no files" 1

count=0
full_count=0
encrypted_count=0
decrypted_count=0
for line in "${entries[@]}"; do
    name="$(entry_field "$line" name)"
    kind="$(entry_field "$line" kind)"
    sha="$(entry_field "$line" sha256)"
    bytes="$(entry_number "$line" bytes)"
    encrypted="$(entry_bool "$line" encrypted)"
    [ -n "$name" ] || die "manifest file entry missing name" 1
    is_safe_relative_name "$name" || die "unsafe file name in manifest: $name" 1
    [ -n "$kind" ] || die "manifest entry missing kind: $name" 1
    [ -n "$sha" ] || die "manifest entry missing sha256: $name" 1
    [[ "$bytes" =~ ^[0-9]+$ ]] || die "manifest entry missing bytes: $name" 1
    case "$encrypted" in true|false) ;; *) die "manifest entry missing encrypted flag: $name" 1 ;; esac

    path="$BACKUP_PATH/$name"
    [ -f "$path" ] || die "backup file missing: $name" 1
    actual_bytes="$(file_size "$path")"
    [ "$actual_bytes" = "$bytes" ] || die "size mismatch for $name: manifest=$bytes actual=$actual_bytes" 1
    actual_sha="$(file_sha256 "$path")"
    [ "$actual_sha" = "$sha" ] || die "sha256 mismatch for $name" 1

    count=$((count + 1))
    if [ "$kind" = "full" ]; then
        full_count=$((full_count + 1))
    fi

    if [ "$encrypted" = "true" ]; then
        encrypted_count=$((encrypted_count + 1))
        if [ -n "${BACKUP_PASSPHRASE:-}" ]; then
            command -v openssl >/dev/null 2>&1 || die "openssl not found (required to verify encrypted files)" 1
            plain="$TMP_DIR/decrypt.$count"
            if ! openssl enc -d -aes-256-cbc -pbkdf2 -pass env:BACKUP_PASSPHRASE -in "$path" -out "$plain" 2>/dev/null; then
                rm -f -- "$plain"
                die "decryption failed for $name (wrong BACKUP_PASSPHRASE or corrupt ciphertext)" 1
            fi
            if [ "$kind" = "full" ] || [ "$kind" = "schema" ]; then
                magic="$(head -c 5 "$plain")"
                [ "$magic" = "PGDMP" ] || die "decrypted $name is not a pg_dump custom-format archive" 1
            elif [ "$kind" = "basebackup" ]; then
                case "$name" in
                    *.gz.enc)
                        magic_hex="$(od -An -tx1 -N2 "$plain" | tr -d ' \n')"
                        [ "$magic_hex" = "1f8b" ] || die "decrypted $name is not a gzip archive" 1
                        ;;
                esac
            fi
            plain_size="$(file_size "$plain")"
            [[ "$plain_size" =~ ^[0-9]+$ ]] && [ "$plain_size" -gt 0 ] || die "decrypted $name is empty" 1
            rm -f -- "$plain"
            decrypted_count=$((decrypted_count + 1))
        fi
    fi
done

[ "$full_count" -ge 1 ] || die "manifest has no full database dump entry" 1
if [ "$encrypted_count" -gt 0 ] && [ -z "${BACKUP_PASSPHRASE:-}" ]; then
    log "WARNING: BACKUP_PASSPHRASE is not set; skipped decrypt check for $encrypted_count encrypted files (hash check passed)"
fi

printf 'VERIFY OK: %s (%s files, %s encrypted, %s decrypted)\n' "$BACKUP_PATH" "$count" "$encrypted_count" "$decrypted_count"
