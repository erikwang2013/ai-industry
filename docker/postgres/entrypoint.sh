#!/bin/sh
set -e

# Named volumes are mounted root-owned; PostgreSQL runs archive_command as postgres.
if [ "$(id -u)" = "0" ]; then
    mkdir -p /wal-archive
    chown postgres:postgres /wal-archive
    chmod 700 /wal-archive
fi

exec /usr/local/bin/docker-entrypoint.sh "$@"
