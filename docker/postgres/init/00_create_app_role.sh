#!/bin/sh
set -eu

: "${POSTGRES_USER:?POSTGRES_USER must identify the current bootstrap superuser}"
: "${DB_BOOTSTRAP_USER:?DB_BOOTSTRAP_USER must be set}"
: "${POSTGRES_PASSWORD:?POSTGRES_PASSWORD must be set}"
: "${DB_USER:?DB_USER must be set}"
: "${DB_PASS:?DB_PASS must be set}"
: "${MIGRATION_DB_USER:?MIGRATION_DB_USER must be set}"
: "${MIGRATION_DB_PASS:?MIGRATION_DB_PASS must be set}"
: "${READONLY_DB_USER:?READONLY_DB_USER must be set}"
: "${READONLY_DB_PASS:?READONLY_DB_PASS must be set}"
: "${AUTH_DB_USER:?AUTH_DB_USER must be set}"
: "${AUTH_DB_PASS:?AUTH_DB_PASS must be set}"
: "${POSTGRES_DB:?POSTGRES_DB must be set}"

# Idempotent role provisioning. Runs on fresh init and can be invoked manually
# as the current superuser when upgrading an existing PostgreSQL data volume.
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
    --set=bootstrap_user="$DB_BOOTSTRAP_USER" --set=bootstrap_password="$POSTGRES_PASSWORD" \
    --set=app_user="$DB_USER" --set=app_password="$DB_PASS" \
    --set=migration_user="$MIGRATION_DB_USER" --set=migration_password="$MIGRATION_DB_PASS" \
    --set=readonly_user="$READONLY_DB_USER" --set=readonly_password="$READONLY_DB_PASS" \
    --set=auth_user="$AUTH_DB_USER" --set=auth_password="$AUTH_DB_PASS" \
    --set=db_name="$POSTGRES_DB" <<'SQL'
SELECT format('CREATE ROLE %I WITH LOGIN SUPERUSER CREATEDB CREATEROLE REPLICATION BYPASSRLS PASSWORD %L', :'bootstrap_user', :'bootstrap_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname=:'bootstrap_user')
\gexec
ALTER ROLE :"bootstrap_user" WITH LOGIN SUPERUSER CREATEDB CREATEROLE REPLICATION BYPASSRLS PASSWORD :'bootstrap_password';

SELECT format('CREATE ROLE %I WITH LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS', :'app_user', :'app_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname=:'app_user')
\gexec
SELECT format('CREATE ROLE %I WITH LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS', :'migration_user', :'migration_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname=:'migration_user')
\gexec
SELECT format('CREATE ROLE %I WITH LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS', :'readonly_user', :'readonly_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname=:'readonly_user')
\gexec
SELECT format('CREATE ROLE %I WITH LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS', :'auth_user', :'auth_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname=:'auth_user')
\gexec

ALTER ROLE :"migration_user" WITH LOGIN PASSWORD :'migration_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
ALTER ROLE :"readonly_user" WITH LOGIN PASSWORD :'readonly_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
ALTER ROLE :"auth_user" WITH LOGIN PASSWORD :'auth_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
ALTER ROLE :"bootstrap_user" SET search_path=public, pg_catalog;
ALTER ROLE :"migration_user" SET search_path=public, pg_catalog;
ALTER ROLE :"readonly_user" SET search_path=public, pg_catalog;
ALTER ROLE :"auth_user" SET search_path=public, pg_catalog;

ALTER DATABASE :"db_name" OWNER TO :"migration_user";
ALTER SCHEMA public OWNER TO :"migration_user";
-- Existing deployments may have all objects owned by the old superuser app role.
REASSIGN OWNED BY :"app_user" TO :"migration_user";
GRANT :"app_user" TO :"migration_user";
GRANT CONNECT, TEMPORARY ON DATABASE :"db_name"
    TO :"app_user", :"migration_user", :"readonly_user", :"auth_user";
GRANT ALL ON SCHEMA public TO :"migration_user";
GRANT USAGE ON SCHEMA public TO :"app_user", :"readonly_user", :"auth_user";

CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS unaccent;
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;

ALTER DEFAULT PRIVILEGES FOR ROLE :"migration_user" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"migration_user" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"app_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"migration_user" IN SCHEMA public
    GRANT EXECUTE ON FUNCTIONS TO :"app_user";
ALTER DEFAULT PRIVILEGES FOR ROLE :"migration_user" IN SCHEMA public
    GRANT SELECT ON TABLES TO :"readonly_user";

-- Demote an old application superuser only after the new bootstrap role,
-- DDL role, grants, schema ownership, and extensions are safely established.
ALTER ROLE :"app_user" WITH LOGIN PASSWORD :'app_password'
    NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
SQL
