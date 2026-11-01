#!/bin/sh
# Base local. Las tablas las crean las migraciones de Laravel.
# El usuario de la aplicación no es superusuario ni puede saltarse la seguridad por filas (RLS):
# así la separación entre organizaciones se aplica también dentro de la base.
set -e
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d taskflow_audit <<SQL
CREATE ROLE ${APP_DB_USER} LOGIN PASSWORD '${APP_DB_PASSWORD}' NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE SCHEMA IF NOT EXISTS tfa AUTHORIZATION ${APP_DB_USER};
ALTER ROLE ${APP_DB_USER} SET search_path = tfa;
CREATE DATABASE taskflow_audit_test OWNER ${APP_DB_USER};
SQL
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d taskflow_audit_test <<SQL
CREATE SCHEMA IF NOT EXISTS tfa AUTHORIZATION ${APP_DB_USER};
SQL

# S9 · Usuario de SOLO LECTURA para las pantallas de Plataforma: ve todas las organizaciones (salta la
# seguridad por filas) pero la base rechaza cualquier cambio. Solo se crea si hay clave en .env.
if [ -n "${PLATFORM_DB_PASSWORD}" ]; then
  psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d taskflow_audit <<SQL
CREATE ROLE tfa_platform LOGIN PASSWORD '${PLATFORM_DB_PASSWORD}' NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB;
ALTER ROLE tfa_platform SET search_path = tfa;
ALTER ROLE tfa_platform SET default_transaction_read_only = on;
SQL
  for db in taskflow_audit taskflow_audit_test; do
    psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$db" <<SQL
GRANT USAGE ON SCHEMA tfa TO tfa_platform;
GRANT SELECT ON ALL TABLES IN SCHEMA tfa TO tfa_platform;
ALTER DEFAULT PRIVILEGES FOR ROLE ${APP_DB_USER} IN SCHEMA tfa GRANT SELECT ON TABLES TO tfa_platform;
SQL
  done
fi
