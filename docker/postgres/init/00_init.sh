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
