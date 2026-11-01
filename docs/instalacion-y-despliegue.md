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

3. **Frontend:**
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

### Pruebas

```bash
npm test
```

Corre las pruebas del backend, las del frontend y las del navegador (escritorio y celular). Las del backend usan la base `taskflow_audit_test`, que se crea sola con Docker.

### Manual en Word

Con el backend y el frontend corriendo:

```bash
npm run manual
```

Deja los manuales en `docs/manual/`, un `.docx` por rol, con capturas nuevas.

## Datos importantes

- **Ninguna clave va al repositorio.** Los archivos `.env` están en `.gitignore`; solo se suben los `.env.example`, que van sin claves.
- **El usuario de la base de la aplicación (`tfa_app`)** no es superusuario y no puede saltarse la seguridad por filas. No hay que darle más permisos.
- **No se usa XAMPP.** El ERP ya ocupa el puerto 5432 en esta máquina, por eso usamos el 5434.

## Producción

Pendiente: llega en S15 y depende de la decisión D-01 (dominio y servidor).
