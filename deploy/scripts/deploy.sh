#!/usr/bin/env bash
# Publica una versión de GestivaPro en el servidor (S15; respaldo y vuelta atrás desde S26 · REL-01).
# Se ejecuta como root, desde cualquier carpeta:
#   /var/www/taskflow-audit/deploy/scripts/deploy.sh [rama]      publica la rama (por defecto, main)
#   /var/www/taskflow-audit/deploy/scripts/deploy.sh --volver    vuelve a la versión publicada antes
# Pasos: copia de seguridad cifrada de la base → código → pantallas → migraciones (solo agregan, regla S35-4)
# → prueba de humo. Si la prueba de humo falla, vuelve sola a la versión anterior (sin deshacer migraciones:
# como solo agregan columnas y tablas, el código anterior sigue funcionando con la base nueva).
# Cada publicación queda anotada en deploy/historial.log (fecha, commit, versión) y con una etiqueta git local
# «publicado-AAAAMMDD-HHMMSS».
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/taskflow-audit}"
APP_USER="taskflow"
PHP="${PHP_BIN:-/usr/bin/php8.4}"
COMPOSER="$(command -v composer)"
MIGRATE_SECRET="/home/$APP_USER/.tfa_migrate"   # clave de tfa_migrate, solo legible por taskflow
HISTORY="$APP_DIR/deploy/historial.log"

as_app() { sudo -u "$APP_USER" -H bash -c "cd '$1' && ${2}"; }

MODE="publicar"
BRANCH="main"
if [ "${1:-}" = "--volver" ]; then MODE="volver"; elif [ -n "${1:-}" ]; then BRANCH="$1"; fi

down=0
trap 'if [ "$down" = 1 ]; then as_app "$APP_DIR/backend" "$PHP artisan up" || true; fi; echo "!! El despliegue se detuvo: revisa el mensaje de arriba."' ERR

PREVIOUS="$(as_app "$APP_DIR" "git rev-parse HEAD")"

build_and_cache() {
  echo "== Pantallas (se arman antes de tocar la base: si fallan, nada cambia)"
  as_app "$APP_DIR/frontend" "npm ci --no-audit --no-fund && npm run build"
  echo "== Backend"
  as_app "$APP_DIR/backend" "$PHP $COMPOSER install --no-dev --optimize-autoloader --no-interaction"
}

caches_and_up() {
  as_app "$APP_DIR/backend" "$PHP artisan config:cache && $PHP artisan route:cache && $PHP artisan event:cache"
  as_app "$APP_DIR/backend" "$PHP artisan queue:restart"
  as_app "$APP_DIR/backend" "$PHP artisan up"
  down=0
  systemctl reload php8.4-fpm
}

smoke_test() {
  local url
  url="$(grep -E '^APP_URL=' "$APP_DIR/backend/.env" | cut -d= -f2-)"
  echo "== Prueba de humo en $url"
  curl --silent --show-error --fail --max-time 20 --output /dev/null "$url/up" \
    && curl --silent --fail --max-time 20 "$url/api/salud" | grep -q '"ok":true' \
    && curl --silent --fail --max-time 20 --output /dev/null "$url/" \
    && echo "GestivaPro responde bien en $url"
}

record() {
  local commit version stamp
  commit="$(as_app "$APP_DIR" "git rev-parse --short HEAD")"
  version="$(cat "$APP_DIR/VERSION" 2>/dev/null || echo '?')"
  stamp="$(date +%Y%m%d-%H%M%S)"
  as_app "$APP_DIR" "git tag -f publicado-$stamp HEAD >/dev/null"
  echo "$(date '+%Y-%m-%d %H:%M:%S') $1 commit=$commit version=$version antes=${PREVIOUS:0:7}" >> "$HISTORY"
}

if [ "$MODE" = "volver" ]; then
  TARGET="$(grep ' publicar ' "$HISTORY" 2>/dev/null | tail -n 2 | head -n 1 | sed -E 's/.*commit=([0-9a-f]+).*/\1/')"
  if [ -z "$TARGET" ] || [ "$TARGET" = "${PREVIOUS:0:${#TARGET}}" ]; then echo "!! No hay una publicación anterior distinta de la actual en $HISTORY."; exit 1; fi
  echo "== Volver a la versión anterior: $TARGET (sin deshacer migraciones)"
  as_app "$APP_DIR" "git checkout --quiet $TARGET"
  build_and_cache
  as_app "$APP_DIR/backend" "$PHP artisan down --retry=30"; down=1
  as_app "$APP_DIR/backend" "$PHP artisan config:clear"
  caches_and_up
  smoke_test
  record "volver"
  echo "Listo: se volvió a $TARGET. Para seguir publicando después, el próximo despliegue vuelve a la rama main."
  exit 0
fi

echo "== Copia de seguridad antes de publicar"
as_app "$APP_DIR/backend" "$PHP artisan tfa:backup"

echo "== Código: rama $BRANCH"
as_app "$APP_DIR" "git fetch --prune origin && git checkout $BRANCH && git pull --ff-only origin $BRANCH"
as_app "$APP_DIR" "git log --oneline -1"

build_and_cache
as_app "$APP_DIR/backend" "$PHP artisan down --retry=30"
down=1
as_app "$APP_DIR/backend" "$PHP artisan config:clear"
# Las migraciones con el dueño de las tablas; la clave se lee de un archivo que no está en .env.
as_app "$APP_DIR/backend" "DB_USERNAME=tfa_migrate DB_PASSWORD=\"\$(cat $MIGRATE_SECRET)\" $PHP artisan migrate --force"
caches_and_up

if smoke_test; then
  record "publicar"
else
  echo "!! La prueba de humo falló: vuelvo a la versión anterior (${PREVIOUS:0:7})."
  as_app "$APP_DIR" "git checkout --quiet $PREVIOUS"
  build_and_cache
  as_app "$APP_DIR/backend" "$PHP artisan config:clear"
  caches_and_up
  smoke_test || true
  record "fallo-y-volvio"
  exit 1
fi
