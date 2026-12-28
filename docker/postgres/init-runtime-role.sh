#!/bin/sh
set -eu

# Runs once on first PostgreSQL init (docker-entrypoint-initdb.d). Creates the
# non-owner application runtime role when the installer configured one, and
# grants DML on core/public tables created later by the schema owner.
RUNTIME_USER="${DB_RUNTIME_USERNAME:-}"
RUNTIME_PASS="${DB_RUNTIME_PASSWORD:-}"

[ -n "$RUNTIME_USER" ] || exit 0
[ -n "$RUNTIME_PASS" ] || exit 0

case "$RUNTIME_USER" in
    [a-z_]*) ;;
    *) echo "[init-runtime-role] invalid DB_RUNTIME_USERNAME" >&2; exit 1 ;;
esac
case "$RUNTIME_USER" in
    *[!a-z0-9_]*) echo "[init-runtime-role] invalid DB_RUNTIME_USERNAME" >&2; exit 1 ;;
esac

escaped_pass="$(printf '%s' "$RUNTIME_PASS" | sed "s/'/''/g")"

psql -X -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
create schema if not exists core authorization "$POSTGRES_USER";
do \$\$
begin
    if not exists (select 1 from pg_roles where rolname = '$RUNTIME_USER') then
        create role "$RUNTIME_USER" login password '$escaped_pass' nosuperuser nocreatedb nocreaterole noinherit;
    else
        alter role "$RUNTIME_USER" with login password '$escaped_pass' nosuperuser nocreatedb nocreaterole noinherit;
    end if;
end
\$\$;
grant usage on schema core, public to "$RUNTIME_USER";
grant select, insert, update, delete on all tables in schema core, public to "$RUNTIME_USER";
grant usage, select on all sequences in schema core, public to "$RUNTIME_USER";
alter default privileges for role "$POSTGRES_USER" in schema core grant select, insert, update, delete on tables to "$RUNTIME_USER";
alter default privileges for role "$POSTGRES_USER" in schema core grant usage, select on sequences to "$RUNTIME_USER";
alter default privileges for role "$POSTGRES_USER" in schema public grant select, insert, update, delete on tables to "$RUNTIME_USER";
alter default privileges for role "$POSTGRES_USER" in schema public grant usage, select on sequences to "$RUNTIME_USER";
SQL
