#!/bin/sh
set -e

# Exits after one hour so the container restart policy recycles worker memory.
# Timeout stays below the database queue retry_after default (1000s).
exec php artisan queue:work --sleep=3 --tries=3 --max-time=3600 --timeout=950 --memory=512
