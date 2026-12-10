#!/bin/sh
set -eu

: "${MIGRATION_DB_USER:?MIGRATION_DB_USER must be set}"
: "${MIGRATION_DB_PASS:?MIGRATION_DB_PASS must be set}"
: "${DB_USER:?DB_USER must be set}"
: "${POSTGRES_DB:?POSTGRES_DB must be set}"

# Load the baseline schema as the non-superuser DDL owner.
export PGPASSWORD="$MIGRATION_DB_PASS"
psql -v ON_ERROR_STOP=1 --username "$MIGRATION_DB_USER" --dbname "$POSTGRES_DB" \
    --file /opt/ruya/ruya_v3.sql

# Give the runtime role DML access to the baseline objects before app startup.
psql -v ON_ERROR_STOP=1 --username "$MIGRATION_DB_USER" --dbname "$POSTGRES_DB" \
    --set=app_user="$DB_USER" <<'SQL'
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"app_user";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO :"app_user";
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO :"app_user";
SQL
unset PGPASSWORD
