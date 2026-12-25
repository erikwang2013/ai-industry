#!/bin/sh
set -e

# Exits after one hour so the container restart policy recycles worker memory.
exec php artisan queue:work --sleep=3 --tries=3 --max-time=3600
