# Despliegue de GestivaPro (S15)

Producción en **https://epsoftware.intelectalab.com**, en el servidor `licoria` (Ubuntu 24.04, nginx, PHP 8.4, PostgreSQL 16), que comparte con el ERP de cursos, el gestor EGGP y citas. GestivaPro va **aislado** (decisión S15-1): su propio usuario de sistema, su propio proceso de PHP y su propia base.

| Archivo | Para qué | Dónde va en el servidor |
| --- | --- | --- |
| `env.production.example` | Variables del backend | `/var/www/taskflow-audit/backend/.env` (dueño `taskflow`, permisos 600) |
| `nginx/taskflow-audit.conf` | Sitio web: la aplicación desde `frontend/dist` y `/api` a Laravel | `/etc/nginx/sites-available/` + enlace en `sites-enabled` |
| `php-fpm/taskflow-audit.conf` | Proceso de PHP propio con el usuario `taskflow` | `/etc/php/8.4/fpm/pool.d/` |
| `cron/taskflow-audit` | Programador de Laravel cada minuto (todas las tareas y la cola) | `/etc/cron.d/` |
| `scripts/setup-db.sh` | Crea la base y los usuarios `tfa_migrate`, `tfa_app` y `tfa_platform` (una vez) | Se ejecuta como root |
| `scripts/deploy.sh` | Publica una versión nueva | Se ejecuta como root |

## Primera instalación (resumen)

1. Usuario de sistema `taskflow` (sin permisos de administrador) y llave SSH de **solo lectura** del repositorio privado (`maxlac/taskflow-audit` › Settings › Deploy keys, sin permiso de escritura).
2. `git clone` en `/var/www/taskflow-audit` con ese usuario; `backend/.env` desde `env.production.example` y `php artisan key:generate`.
3. `scripts/setup-db.sh` (base y usuarios con claves generadas en el servidor).
4. Pool de PHP, sitio de nginx (primero solo HTTP), certificado con `certbot certonly --webroot -w /var/www/letsencrypt -d epsoftware.intelectalab.com`, luego HTTPS.
5. `scripts/deploy.sh` (código, pantallas, dependencias, migraciones).
6. Docker solo para ClamAV y el runner de código y web, con límite de memoria (S15-3).
   - ClamAV: `docker run -d --name tfa_clamav --restart unless-stopped --memory 2560m --memory-swap 2560m -p 127.0.0.1:3310:3310 -v tfa_clamav:/var/lib/clamav clamav/clamav:1.4`. No bajar de 2,5 GB: usa unos 950 MB y al recargar las firmas diarias necesita casi el doble (con 1,5 GB lo mataban cada noche, visto el 17/11/2026). En un contenedor ya creado: `docker update --memory 2560m --memory-swap 2560m tfa_clamav` (sin reiniciar).
7. Superadministrador real con `php artisan tfa:superadmin` (invitación por correo, S1) y la organización interna GSC.
8. `BACKUP_KEY` propia y guardada **fuera del servidor**, junto con `APP_KEY`.

## Publicar una versión

El usuario hace commit y push; luego, en el servidor: `/var/www/taskflow-audit/deploy/scripts/deploy.sh`. Las pantallas se arman antes de tocar la base: si fallan, no cambia nada. Mientras corren las migraciones el sitio responde «en mantenimiento».
