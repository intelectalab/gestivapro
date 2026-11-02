#!/usr/bin/env bash
# Publica una versión de Sello de Software en el servidor (S15). Se ejecuta como root, desde cualquier carpeta:
#   /var/www/taskflow-audit/deploy/scripts/deploy.sh [rama]      (por defecto, main)
# Todo lo de la aplicación corre con el usuario «taskflow»; las migraciones, con tfa_migrate (dueño de las
# tablas). Si un paso falla, el script se detiene y el sitio vuelve a estar arriba con la versión anterior
# del código ya publicado (git no avanzó si falló el pull; si falló después, se ve el error y se repite).
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/taskflow-audit}"
BRANCH="${1:-main}"
APP_USER="taskflow"
PHP="${PHP_BIN:-/usr/bin/php8.4}"
COMPOSER="$(command -v composer)"
MIGRATE_SECRET="/home/$APP_USER/.tfa_migrate"   # clave de tfa_migrate, solo legible por taskflow

as_app() { sudo -u "$APP_USER" -H bash -c "cd '$1' && ${2}"; }

down=0
trap 'if [ "$down" = 1 ]; then as_app "$APP_DIR/backend" "$PHP artisan up" || true; fi; echo "!! El despliegue se detuvo: revisa el mensaje de arriba."' ERR

echo "== Código: rama $BRANCH"
as_app "$APP_DIR" "git fetch --prune origin && git checkout $BRANCH && git pull --ff-only origin $BRANCH"
as_app "$APP_DIR" "git log --oneline -1"

echo "== Pantallas (se arman antes de tocar la base: si fallan, nada cambia)"
as_app "$APP_DIR/frontend" "npm ci --no-audit --no-fund && npm run build"

echo "== Backend"
as_app "$APP_DIR/backend" "$PHP $COMPOSER install --no-dev --optimize-autoloader --no-interaction"
as_app "$APP_DIR/backend" "$PHP artisan down --retry=30"
down=1
as_app "$APP_DIR/backend" "$PHP artisan config:clear"
# Las migraciones con el dueño de las tablas; la clave se lee de un archivo que no está en .env.
as_app "$APP_DIR/backend" "DB_USERNAME=tfa_migrate DB_PASSWORD=\"\$(cat $MIGRATE_SECRET)\" $PHP artisan migrate --force"
as_app "$APP_DIR/backend" "$PHP artisan config:cache && $PHP artisan route:cache && $PHP artisan event:cache"
as_app "$APP_DIR/backend" "$PHP artisan queue:restart"
as_app "$APP_DIR/backend" "$PHP artisan up"
down=0

echo "== Procesos"
systemctl reload php8.4-fpm

echo "== Comprobación"
URL="$(grep -E '^APP_URL=' "$APP_DIR/backend/.env" | cut -d= -f2-)"
curl --silent --show-error --fail --output /dev/null "$URL/up" && echo "Sello de Software responde en $URL"
curl --silent --fail "$URL/api/salud" && echo
