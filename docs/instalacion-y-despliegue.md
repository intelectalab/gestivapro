# Instalación y despliegue

## Entorno local (Windows)

### Lo que hace falta

- PHP 8.4 con las extensiones `pdo_pgsql`, `pgsql`, `intl`, `mbstring`, `zip` y `gd`
- Composer 2
- Node 22
- Docker Desktop (encendido)

### Primera vez

1. **Servicios (base de datos y correo de pruebas).** En la raíz del proyecto:
   ```bash
   copy .env.example .env
   ```
   Completa `DB_ADMIN_PASSWORD` y `APP_DB_PASSWORD` en `.env` con claves largas al azar. Después:
   ```bash
   docker compose up -d
   ```
   La base queda en `127.0.0.1:5434` y el buzón de correos de prueba en http://localhost:8025.

2. **Backend:**
   ```bash
   cd backend
   composer install
   copy .env.example .env
   php artisan key:generate
   ```
   En `backend/.env`, pon en `DB_PASSWORD` el mismo valor de `APP_DB_PASSWORD`. Después:
   ```bash
   php artisan migrate --seed
   ```
   Eso crea la organización interna (GRUPO DE SOLUCIONES CREATIVAS) sin ninguna persona.

3. **Primer superadministrador** (le llega un correo para crear su contraseña; en local llega a http://localhost:8025):
   ```bash
   php backend/artisan tfa:superadmin tu-correo@empresa.com --name="Tu Nombre"
   ```
   Al ingresar, el sistema le pide activar el segundo factor.

4. **Datos de demostración (solo en local, opcional).** Sirven para probar y para las capturas del manual. En `backend/.env` completa `DEMO_PASSWORD` (12+ caracteres) y `DEMO_TOTP_SECRET` (32 caracteres en base32). Después:
   ```bash
   php backend/artisan tfa:demo
   ```
   Crea 6 personas en 2 organizaciones (GSC y Comercial Andina SAC) y los 6 proyectos del prototipo (Portal de Pagos PCL con sus incidencias), todas con esa contraseña y esa clave de segundo factor. Para ingresar, agrega la clave de `DEMO_TOTP_SECRET` a tu app autenticadora. El comando se niega a correr fuera del entorno local.

5. **Frontend:**
   ```bash
   cd frontend
   npm install
   npx playwright install chromium
   ```

### Día a día

Corre cada uno en su propia terminal:

```bash
docker compose up -d
```

```bash
php backend/artisan serve --host=127.0.0.1 --port=8000
```

```bash
npm --prefix frontend run dev
```

Abre http://localhost:5173. El frontend pasa `/api` al backend, así que no hace falta configurar CORS.

`backend/.env` trae `PHP_CLI_SERVER_WORKERS=4` para que el servidor local atienda varios pedidos a la vez (el tablero se refresca solo). En producción no se usa `php artisan serve`.

### Pruebas

```bash
npm test
```

Corre las pruebas del backend, las del frontend y las del navegador (escritorio y celular). Las del backend usan la base `taskflow_audit_test`, que se crea sola con Docker. Las del navegador necesitan el backend y el frontend corriendo, los datos de demostración y Mailpit (para leer el correo de invitación).

Si se corren muchas veces seguidas, el límite de intentos de ingreso puede frenar las pruebas (es la protección funcionando). Para limpiarlo en local:

```bash
php backend/artisan cache:clear
```

### Manual en Word

Con el backend y el frontend corriendo y los datos de demostración cargados:

```bash
npm run manual
```

Deja los manuales en `docs/manual/`, un `.docx` por rol, con capturas nuevas.

## Datos importantes

- **Ninguna clave va al repositorio.** Los archivos `.env` están en `.gitignore`; solo se suben los `.env.example`, que van sin claves.
- **El usuario de la base de la aplicación (`tfa_app`)** no es superusuario y no puede saltarse la seguridad por filas. No hay que darle más permisos.
- **No se usa XAMPP.** El ERP ya ocupa el puerto 5432 en esta máquina, por eso usamos el 5434.

## Producción

Llega en S15 y depende de la decisión D-01 (dominio y servidor). Lo que ya se sabe que hará falta en el `.env` de producción:

- `APP_ENV=production` y `APP_DEBUG=false`, para que los errores no muestren rutas ni versiones.
- `SESSION_SECURE_COOKIE=true`, para que la cookie de sesión solo viaje por HTTPS.
- `SANCTUM_STATEFUL_DOMAINS` y `FRONTEND_URL` con el dominio real.
- `APP_KEY` guardada también fuera del servidor: con ella se cifran las claves SMTP y las del segundo factor. Si se pierde, nadie puede ingresar con su segundo factor.
- Datos del servidor de correo real (`MAIL_*`).
- Nunca `DEMO_PASSWORD` ni `DEMO_TOTP_SECRET`.
