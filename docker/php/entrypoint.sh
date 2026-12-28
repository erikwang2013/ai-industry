#!/bin/sh
set -e

# The web container owns schema migrations; postgres is healthy before this starts.
# When a separate runtime role is provisioned, migrations run with the schema
# owner (admin) credentials while normal traffic uses the unprivileged runtime role.
if [ "$1" = "php-fpm" ]; then
    if [ -n "${DB_SCHEMA_ADMIN_USERNAME:-}" ] && [ -n "${DB_SCHEMA_ADMIN_PASSWORD:-}" ]; then
        DB_USERNAME="$DB_SCHEMA_ADMIN_USERNAME" DB_PASSWORD="$DB_SCHEMA_ADMIN_PASSWORD" php artisan migrate --force
    else
        php artisan migrate --force
    fi
fi

exec "$@"
