#!/usr/bin/env bash
# Crea la base de Sello de Software y sus tres usuarios en el PostgreSQL del servidor (S15-1). Una sola vez, como root.
#   tfa_migrate  dueño del esquema y de las tablas; solo lo usa deploy.sh para las migraciones.
#   tfa_app      el de la aplicación: lee y escribe, sin saltarse la seguridad por filas (NOBYPASSRLS).
#   tfa_platform solo lectura para las pantallas de Plataforma (S9): ve todas las organizaciones, no cambia nada.
# Las claves se generan aquí, se escriben en backend/.env (tfa_app y tfa_platform) y en /home/taskflow/.tfa_migrate,
# y nunca se muestran en pantalla.
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/taskflow-audit}"
ENV_FILE="$APP_DIR/backend/.env"
APP_USER="taskflow"
DB="taskflow_audit"
RESTORE_DB="taskflow_audit_restore"

gen() { openssl rand -base64 36 | tr -d '/+=\n' | cut -c1-40; }
P_MIGRATE="$(gen)"; P_APP="$(gen)"; P_PLATFORM="$(gen)"

psql_su() { sudo -u postgres psql -v ON_ERROR_STOP=1 -q "$@"; }

if sudo -u postgres psql -Atc "select 1 from pg_roles where rolname='tfa_app'" | grep -q 1; then
  echo "Los usuarios de Sello de Software ya existen: no se cambia nada."; exit 1
fi

psql_su <<SQL
CREATE ROLE tfa_migrate LOGIN PASSWORD '$P_MIGRATE' NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE ROLE tfa_app LOGIN PASSWORD '$P_APP' NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE ROLE tfa_platform LOGIN PASSWORD '$P_PLATFORM' NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB;
ALTER ROLE tfa_migrate SET search_path = tfa;
ALTER ROLE tfa_app SET search_path = tfa;
ALTER ROLE tfa_platform SET search_path = tfa;
ALTER ROLE tfa_platform SET default_transaction_read_only = on;
CREATE DATABASE $DB OWNER tfa_migrate;
-- Base para la prueba semanal de restauración de copias (tfa:backup-verify): la usa la aplicación.
CREATE DATABASE $RESTORE_DB OWNER tfa_app;
SQL

psql_su -d "$DB" <<SQL
REVOKE ALL ON DATABASE $DB FROM PUBLIC;
GRANT CONNECT ON DATABASE $DB TO tfa_app, tfa_platform;
CREATE SCHEMA tfa AUTHORIZATION tfa_migrate;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA tfa TO tfa_app, tfa_platform;
-- Lo que creen las migraciones (dueño tfa_migrate) queda disponible para la aplicación y para Plataforma.
ALTER DEFAULT PRIVILEGES FOR ROLE tfa_migrate IN SCHEMA tfa GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO tfa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE tfa_migrate IN SCHEMA tfa GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO tfa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE tfa_migrate IN SCHEMA tfa GRANT EXECUTE ON FUNCTIONS TO tfa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE tfa_migrate IN SCHEMA tfa GRANT SELECT ON TABLES TO tfa_platform;
SQL

psql_su -d "$RESTORE_DB" -c "CREATE SCHEMA tfa AUTHORIZATION tfa_app;"

# Claves: tfa_app y tfa_platform en .env; tfa_migrate en un archivo aparte que solo lee «taskflow».
sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=$P_APP|; s|^DB_PLATFORM_PASSWORD=.*|DB_PLATFORM_PASSWORD=$P_PLATFORM|" "$ENV_FILE"
umask 077
printf '%s' "$P_MIGRATE" > "/home/$APP_USER/.tfa_migrate"
chown "$APP_USER:$APP_USER" "/home/$APP_USER/.tfa_migrate" "$ENV_FILE"
chmod 600 "/home/$APP_USER/.tfa_migrate" "$ENV_FILE"
echo "Base $DB y usuarios tfa_migrate, tfa_app y tfa_platform creados. Claves guardadas sin mostrarse."
