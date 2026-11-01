# S0 · Cimientos · 31/10/2026

## Qué hay ahora

- **Repositorio armado** con tres partes: `backend/` (API en Laravel 13.39), `frontend/` (React 19 con TypeScript y Vite) y `docker-compose.yml` (PostgreSQL 17 y Mailpit, el buzón de pruebas para correos).
- **Separación entre organizaciones desde el primer día**, con dos barreras:
  1. Un filtro automático en el código: toda consulta lleva la organización. Si no hay organización, no se ve nada.
  2. La seguridad por filas de PostgreSQL: aunque el código olvide filtrar, la base se niega a mostrar o escribir datos de otra organización.
- **Modelo de datos base** (ver [../modelo-de-datos.md](../modelo-de-datos.md)): organizaciones, usuarios, roles y permisos, membresías, ajustes por organización y una bitácora que la base no deja modificar ni borrar.
- **Catálogo de 18 permisos y 15 roles de fábrica**, con los de seguridad y auditoría del material de partida.
- **Diseño del prototipo pasado a componentes**: menú lateral, cabecera, tarjetas, indicadores, tablas, chips, pestañas, botones y campos. Las fuentes van dentro del sistema, así que no hace falta internet.
- **Apariencia por organización**: los colores salen de la API y se aplican a toda la pantalla. Se puede probar en `/componentes`.
- **Cabeceras de seguridad** en todas las respuestas (puntos S2 y S11 del Estándar). La raíz de la API no muestra la versión de Laravel.
- **Manual por rol en Word**: 7 archivos en `docs/manual/`, con capturas reales, regenerados con `npm run manual`.
- **Organización interna creada**: GRUPO DE SOLUCIONES CREATIVAS, de tipo interna.

## Cómo lo probé

- **Backend: 12 pruebas, todas pasan.** Ocho son de ataque entre organizaciones: la organización A intenta leer, crear, modificar y mover datos de la B, por el código y con SQL directo. También se prueba que la bitácora no se puede borrar, las cabeceras de seguridad y que los errores no muestran rutas ni versiones.
- **Frontend: 4 pruebas unitarias.** Incluyen que un color con código malicioso se ignora.
- **Navegador (Playwright): 4 pruebas, en escritorio y en celular (8 en total), todas pasan.**
- **Revisión a ojo en el navegador**, comparando lado a lado con `Mi-Trabajo.html` del prototipo: el menú, los indicadores, la tabla y los chips coinciden. Probé el ancho de celular (375 px, sin desplazamiento lateral) y el cambio de color en vivo.
- Comprobé que el usuario de la base de la aplicación no es superusuario y no puede saltarse la seguridad por filas.

**No se probó:** el ingreso, el correo y los permisos en uso, porque son de S1; tampoco la instalación en un servidor (S15).

## Qué quedó corto

- En el celular, el menú se ve entero encima del contenido, como en el prototipo. Se hace plegable en S1.
- El usuario de la aplicación en la base todavía puede activar el modo «sistema». Ver [../pendientes.md](../pendientes.md).
- Los botones de ayuda, notificaciones y cuenta de la cabecera aparecen en S1, con el ingreso.

## Lo que decidí yo (se puede cambiar)

1. **PostgreSQL en vez de MariaDB**, para tener la segunda barrera (seguridad por filas), igual que en cursos.intelectalab.com.
2. **Docker solo para la base y el correo.** PHP y Node corren en la máquina, porque en Windows es más rápido. Los contenedores de la aplicación completa llegan en S15.
3. **Puerto 5434 para la base**, porque el ERP ya usa el 5432 en esta máquina.
4. **Identificador de organización con UUID**, para que no se pueda adivinar.
5. **`npm run manual` en lugar de `make manual`**, porque Windows no trae `make`.
6. **Laravel Boost instalado** (ayuda de desarrollo, igual que en el ERP), porque lo pide el CLAUDE.md del proyecto Laravel.
7. **Siete manuales**: Superadministrador, Administrador, Líder de proyecto, Desarrollador, QA y Revisión, Auditor, Cliente.
8. **S7 se partió en S7a y S7b** sin cambiar los demás números.

## Siguiente paso

S1 · Acceso, organizaciones, usuarios, roles, correo y segundo factor. Antes de construir se traen sus decisiones.
