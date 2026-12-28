# syntax=docker/dockerfile:1
FROM postgres:16-alpine

# Minimal runtime for scripts/ops: bash, openssl (openssl enc), jq (manifest JSON),
# coreutils/util-linux (sha256sum, stat, flock). postgres client tools come from the base image.
RUN apk add --no-cache bash openssl jq coreutils util-linux \
    && mkdir -p /backups \
    && chown postgres:postgres /backups

COPY scripts/ops/_common.sh scripts/ops/backup.sh scripts/ops/backup-verify.sh scripts/ops/restore.sh scripts/ops/restore-drill.sh scripts/ops/scheduled-drill.sh scripts/ops/backup-healthcheck.sh /usr/local/bin/
COPY docker/backup/entrypoint.sh /usr/local/bin/backup-entrypoint

RUN chmod +x /usr/local/bin/_common.sh /usr/local/bin/backup.sh /usr/local/bin/backup-verify.sh /usr/local/bin/restore.sh /usr/local/bin/restore-drill.sh /usr/local/bin/scheduled-drill.sh /usr/local/bin/backup-healthcheck.sh /usr/local/bin/backup-entrypoint

USER postgres
WORKDIR /backups
VOLUME ["/backups"]

ENTRYPOINT ["backup-entrypoint"]
