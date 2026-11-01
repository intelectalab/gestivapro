# TaskFlow Audit · Pendientes

Lista general y única del proyecto. Viene del plan original ([historial/PLAN-DE-SPRINTS-borrador-2026-10-31.md](historial/PLAN-DE-SPRINTS-borrador-2026-10-31.md)) con los cambios acordados el 31/10/2026.

## Dónde estamos

- **S0 · Cimientos: terminado el 31/10/2026.** Hay backend (Laravel 13 + PostgreSQL), frontend (React) con el diseño del prototipo, la separación entre organizaciones probada como atacante, pruebas automáticas y el generador del manual en Word. Detalle en [avances/2026-10-31-S0-cimientos.md](avances/2026-10-31-S0-cimientos.md).
- **Siguiente: S1 · Acceso, organizaciones, usuarios y roles.** Antes de empezar se presentan sus decisiones.
- Nada depende hoy de jefatura para seguir con S1–S13.

## Sprints

| Sprint | Nombre | Versión del prototipo | Estado |
|---|---|---|---|
| S0 | Cimientos | — | **Terminado** |
| S1 | Acceso, organizaciones, usuarios, roles, correo y segundo factor | Base | Siguiente |
| S2 | Proyectos e incidencias (núcleo) | Base | Pendiente |
| S3 | Código y ciclo de vida (GitHub, CI, despliegues) | Base | Pendiente |
| S4 | Seguridad: activos y escaneos (paso 1: resultados desde el CI; paso 2: runner propio) | 4.2 | Pendiente · bloquea D-07 |
| S5 | Hallazgos, Estándar mínimo, semáforo, avisos básicos, dashboard mínimo, copias y aviso de caída | 4.2 | Pendiente |
| — | **Hito 1: GSC lo usa por dentro** | | |
| S6 | Planificación (Gantt, calendario, hoja de ruta, objetivos, tiempo, carga) | Base | Pendiente |
| S7a | Colaboración (archivos, documentación, formularios, importar, personas, equipos) | Base | Pendiente |
| S7b | Automatización (notificaciones completas, recordatorios, plantillas de correo, filtros, búsqueda, papelera) | Base | Pendiente |
| S8 | Dashboards y reportes | Base | Pendiente |
| S9 | Plataforma completa (actividad, incidentes, bitácora global) | Base | Pendiente |
| S10 | Componentes y licencias (SBOM) | 4.3 | Pendiente |
| S11 | Auditorías con normas, informe con QR y portal del cliente | 4.4 | Pendiente |
| — | **Hito 2: se puede ofrecer auditoría como servicio** | | |
| S12 | Proveedores y riesgo del código hecho con IA | 4.5 | Pendiente · parte bloqueada por D-04 |
| S13 | Cobertura ampliada y modelo de amenazas | 4.6 | Pendiente |
| S14 | Venta del SaaS: registro, prueba, planes y pagos | 4.7 | Pendiente · bloqueada por D-02 y D-03 |
| S15 | Producción, instalación dedicada y entrega | — | Pendiente · bloqueada por D-01 |
| — | **Hito 3: SaaS a la venta e instalación para gobierno** | | |

### Cambios al plan original (aprobados el 31/10/2026)

1. `Config-Seguridad` («Seguridad y entrega») pasa a S5; `Config-Acceso` («Seguridad de acceso») entra en S1.
2. Correo (SMTP y plantillas básicas) pasa de S7 a S1.
3. Segundo factor (app autenticadora) pasa de S13 a S1.
4. Avisos básicos (plazos de hallazgos y entregas) en S5.
5. Dashboard mínimo con semáforo en S5; el completo sigue en S8.
6. Copias de seguridad y aviso de caída (F3 y F4) en S5, antes del Hito 1.
7. S4 en dos pasos: primero el CI sube resultados, después el runner propio.
8. S7 se divide en S7a y S7b.

### Pantallas por sprint (del prototipo)

- **S1:** Login, Recuperar, Restablecer, Verificar-Codigo, Cambiar-Contrasena, Invitacion, Segundo-Factor, Mi-Cuenta, Config-General, Config-Organizacion, Config-Usuarios, Config-Roles, Config-Acceso, Config-Correo, Config-Bitacora, Plataforma-Organizaciones, Plataforma-Usuarios.
- **S2:** Proyectos, Proyectos-Plantillas, Proyecto-Resumen, Proyecto-Backlog, Proyecto-Tablero, Proyecto-Lista, Proyecto-Tabla, Incidencia-Detalle, Proyecto-Equipo, Proyecto-Actividad, Proyecto-Config (Flujo, Campos, Etiquetas), Config-Tipos, Mi-Trabajo.
- **S3:** Proyecto-Codigo (Conexion, Commits, PR, CI, Releases, Personas), Ciclo-de-Vida, Proyecto-Ciclo (Bitacora, Despliegues, Orquestacion, Trazabilidad), Proyecto-Versiones, Proyecto-Config-Integraciones.
- **S4:** Seguridad-Resumen, Seguridad-Activos, Seguridad-Escaneos, Conectar-CI, Plataforma-Runners, Config-Integraciones.
- **S5:** Seguridad-Hallazgos, Hallazgo-Detalle, Entrega-Proyecto, Semaforo-Entregas, Config-Seguridad, Centro-Ayuda, Plataforma-Copias, Dashboard-Roles (mínimo), Notificaciones (básico).
- **S6:** Proyecto-Gantt, Proyecto-Calendario, Proyecto-Dependencias, Hoja-de-Ruta, Objetivos, Portafolios, Tiempo, Carga-de-Trabajo, Proyecto-Carga, Proyecto-Riesgos.
- **S7a:** Proyecto-Archivos, Proyecto-Documentacion, Proyecto-Formularios, Formulario-Publico, Proyecto-Importar, Persona, Equipos.
- **S7b:** Notificaciones, Config-Recordatorios, Config-Plantillas-Correo, Proyecto-Config-Automatizacion, Filtros, Busqueda, Papelera.
- **S8:** Dashboard-Roles, Mi-Dashboard, Reportes, Reporte-Detalle, Proyecto-Informes.
- **S9:** Plataforma-Actividad, Plataforma-Incidentes, Plataforma-Auditoria.
- **S10:** Componentes-SBOM. **S11:** Auditorias-Lista, Auditoria-Alcance, Auditoria-Pentest, Auditoria-Hallazgos, Auditoria-Controles, Auditoria-Informe, Verificacion-Publica, Portal-Cliente.
- **S12:** Proveedores, Riesgo-IA, Asistente-IA. **S13:** Cobertura-Ampliada, Modelo-Amenazas. **S14:** Registro, Plan-y-Pagos, Negocio-Plataforma.

## Decisiones tomadas

| # | Decisión | Fecha |
|---|---|---|
| 1 | Se construye desde cero; el prototipo es solo referencia de pantallas y funcionamiento. | 31/10/2026 |
| 2 | No se migran datos: los del prototipo son de prueba. | 31/10/2026 |
| 3 | Laravel (13) en el backend y React en el frontend. | 31/10/2026 |
| 4 | Una sola base con `org_id`, filtro automático y seguridad por filas de PostgreSQL (como cursos.intelectalab.com). | 31/10/2026 |
| 5 | Modelo de datos propio desde cero, con claves foráneas; el esquema v7 queda como referencia. | 31/10/2026 |
| 6 | Rol por organización + membresía por proyecto. | 31/10/2026 |
| 7 | Entorno local con Docker (base de datos y correo de pruebas). | 31/10/2026 |
| 8 | Personalización completa por organización (nombre, logo, colores, ingreso, etiquetas, módulos), como gestor.eggp.edu.pe. | 31/10/2026 |
| 9 | Pruebas con PHPUnit y Playwright. | 31/10/2026 |
| 10 | Manual en Word por rol, regenerado con un comando. | 31/10/2026 |
| 11 | El usuario configura GitHub; el `.gitignore` lo prepara el desarrollo. | 31/10/2026 |
| 12–19 | Cambios al plan aprobados (ver arriba). | 31/10/2026 |
| 22 | Planes con precios de prueba; la empresa pone los reales después. | 31/10/2026 |

## Decisiones pendientes

| Código | Decisión | Quién | Bloquea |
|---|---|---|---|
| D-01 | Dominio y servidor (subdominio aún no habilitado). | Jefatura | S15 |
| D-02 | Pasarela de pago. Recomendación: Mercado Pago, que ya usa el ERP de cursos (se reutiliza el código). | Jefatura | S14 (cobro) |
| D-03 | Comprobantes electrónicos SUNAT. Opciones: un proveedor (PSE/OSE) como Nubefact, o emisión directa con certificado digital (librería Greenter). | Jefatura | S14 (comprobantes) |
| D-04 | Proveedor de IA para el asistente y el riesgo IA (o ninguno). | Jefatura | Parte de S12 |
| D-05 | Precios y límites reales de los planes (hoy van de prueba). | Empresa | Publicar el SaaS (S15) |
| D-06 | Qué era «M8» en el material original. Ya no bloquea: el modelo de datos es propio. | — | Nada |
| D-07 | Motores de escaneo del runner (ZAP, Gitleaks, Trivy, Semgrep…) y sus licencias para un SaaS. Se trae con recomendación antes de S4. | Desarrollo | S4 paso 2 |

## Quedó corto o por mejorar

- **Menú en el celular:** igual que en el prototipo, el menú aparece completo encima del contenido. Hay que hacerlo plegable (punto F6). → S1.
- **Barrera de la base de datos:** el usuario de la aplicación puede activar el modo «sistema» que salta la seguridad por filas. Solo sería aprovechable con una inyección SQL (que el código evita), pero conviene separar un usuario de base solo para migraciones y tareas de plataforma. → S15, o antes si aparece una tarea de plataforma.
- **Sin ingreso todavía:** la apariencia por organización existe en el backend, pero sin sesión siempre se ven los valores de fábrica. → S1.
- **`make` no existe en Windows:** el manual se genera con `npm run manual` en lugar de `make manual`.
