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

## Operación con varios proyectos (S51, OPI-02)

**Tareas de IA a la vez.** La cola «ia» (análisis con IA, avance del kit, correcciones) corre de fábrica **2 tareas a la vez**; se cambia de 1 a 4 en Plataforma › Operación y vale desde el minuto siguiente (el programador de Laravel lanza un `queue:work ia --name=ia-N` por cada una). Si el proveedor de IA responde 429, la tarea espera 1 minuto y luego 2 antes de rendirse. Las corridas programadas de los perfiles de evaluación respetan ese mismo tope: las que no tienen turno esperan 15 minutos y reintentan hasta las 06:00 de Lima.

**Atrasos.** Plataforma › Operación muestra, por cola, lo que está en cola, en curso, atrasado (más de 1 hora) y fallido hoy. El comando `tfa:operacion-revisar` (cada hora) avisa al superadministrador una vez por día si hay atrasos.

### Poner un runner en otro servidor

Los runners no tocan la base: solo hablan con la API por HTTPS con su token. Para llevar uno a otra máquina (por ejemplo, para no cargar `licoria`):

1. En la máquina nueva: Docker y una copia de la carpeta `runner/` (no hace falta el resto del repositorio).
2. En Plataforma › Runners crea un runner nuevo del tipo que quieras (código, DAST, nube o IA) y copia su token; se muestra una sola vez.
3. En `runner/.env` de esa máquina: `TFA_URL=https://epsoftware.intelectalab.com` y el token en la variable del tipo (`TFA_RUNNER_TOKEN`, `TFA_DAST_TOKEN`, `TFA_NUBE_TOKEN` o `TFA_IA_TOKEN`). El archivo `.env` nunca va al repositorio.
4. `docker compose up -d --build runner-codigo` (o el servicio que toque). En Plataforma › Runners debe aparecer «en línea» en menos de un minuto.
5. Si la máquina nueva reemplaza a la vieja, en `licoria` baja el servicio (`docker compose stop runner-codigo`) y revoca su token en Plataforma › Runners.

La máquina solo necesita salida a internet por HTTPS hacia GestivaPro, GitHub y los registros de paquetes; no hay que abrirle puertos de entrada.

### Medir la memoria del antivirus y de los runners

- Un vistazo: `docker stats --no-stream` (columna MEM USAGE / LIMIT de `tfa_clamav` y de cada `runner-*`).
- Durante un escaneo real o la recarga nocturna de firmas de ClamAV, repetir cada 5 segundos y guardar el máximo: `docker stats --format '{{.Name}} {{.MemUsage}}' | tee /root/memoria-$(date +%F).log` (cortar con Ctrl+C).
- Si un contenedor se reinició por falta de memoria: `docker inspect -f '{{.Name}} {{.State.OOMKilled}} {{.RestartCount}}' $(docker ps -aq)`.
- Memoria libre del servidor: `free -h` (no tiene swap: lo que pasa del tope lo mata el sistema). ClamAV no debe bajar de 2,5 GB (ver arriba); si un runner de código llega a su tope con repositorios grandes, súbelo en `runner/docker-compose.yml` o llévalo a otra máquina.
