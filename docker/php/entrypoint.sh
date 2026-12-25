#!/bin/sh
set -e

# The web container owns schema migrations; postgres is healthy before this starts.
if [ "$1" = "php-fpm" ]; then
    php artisan migrate --force
fi

exec "$@"
