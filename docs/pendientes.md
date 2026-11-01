# TaskFlow Audit · Pendientes

Lista general y única del proyecto. Viene del plan original ([historial/PLAN-DE-SPRINTS-borrador-2026-10-31.md](historial/PLAN-DE-SPRINTS-borrador-2026-10-31.md)) con los cambios acordados el 31/10/2026.

## Dónde estamos

- **S2 · Proyectos e incidencias: terminado el 01/11/2026.** Hay proyectos desde plantillas (Scrum, Kanban, Cascada y propias), backlog y sprints, tablero para arrastrar con reglas de flujo, lista, tabla editable, ficha de incidencia con criterios y comentarios, equipo con invitaciones, actividad, configuración del proyecto, tipos de incidencia y Mi trabajo. Detalle en [avances/2026-11-01-S2-proyectos.md](avances/2026-11-01-S2-proyectos.md).
- S1 · Acceso, organizaciones, usuarios y roles: terminado el 01/11/2026 ([avance](avances/2026-11-01-S1-acceso.md)).
- **Siguiente: S3 · Código y ciclo de vida.** Antes de empezar se presentan sus decisiones.
- Nada depende hoy de jefatura para seguir con S3–S13.

## Sprints

| Sprint | Nombre | Versión del prototipo | Estado |
|---|---|---|---|
| S0 | Cimientos | — | **Terminado** (31/10) |
| S1 | Acceso, organizaciones, usuarios, roles, correo y segundo factor | Base | **Terminado** (01/11) |
| S2 | Proyectos e incidencias (núcleo) | Base | **Terminado** (01/11) |
| S3 | Código y ciclo de vida (GitHub, CI, despliegues) | Base | Siguiente |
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
| S1-1 | Una sola entrada para todas las organizaciones; la dirección propia por organización llega con D-01. | 31/10/2026 |
| S1-2 | Sesión con cookie protegida, se cierra tras 2 horas sin uso. Los tokens de API pasan a S4. | 31/10/2026 |
| S1-3 | Roles en dos niveles: organización (Administrador, Área de revisión, Usuario) y proyecto (Líder, Desarrollador, Analista, QA, Cliente, Auditor, Revisor de auditoría, Cliente auditado). Superadministrador aparte. | 31/10/2026 |
| S1-4 | Contraseña de 12+ caracteres, sin contraseñas comunes; bloqueo de 15 min tras 5 fallos; sin vencimiento por defecto. | 31/10/2026 |
| S1-5 | Segundo factor: obligatorio para el superadministrador; obligatorio de fábrica para administradores; opcional para el resto; 8 códigos de recuperación. | 31/10/2026 |
| S1-6 | El primer superadministrador se crea con un comando que envía un enlace (nadie ve su contraseña). | 31/10/2026 |
| S1-7 | Invitaciones de 72 horas y un solo uso; si la persona ya tiene cuenta, solo se agrega la membresía. | 31/10/2026 |
| S1-8 | Correo de la plataforma por defecto y SMTP propio opcional (contraseña cifrada). Sin `mail()` de PHP. | 31/10/2026 |
| S1-9 | Personalización completa y modo oscuro desde S1. | 31/10/2026 |
| S1-10 | Sin «ingresar como otro usuario». | 31/10/2026 |
| S2-1 | Alcance de S2 sin Tiempo (S6), Seguir (S7b), Adjuntos (S7a), Automatización (S7b) ni Integraciones (S3). | 01/11/2026 |
| S2-2 | Claves de 2 a 10 letras, fijas; números correlativos que no se reusan. | 01/11/2026 |
| S2-3 | Plantillas Scrum, Kanban y Cascada + plantillas propias (con o sin incidencias). | 01/11/2026 |
| S2-4 | Flujo por proyecto: quién puede mover, límite por columna, «requiere aprobación» y «criterios cumplidos». | 01/11/2026 |
| S2-5 | Visibilidad Privado u Organización; «Equipo» llega en S7a. Nada visible fuera de la organización. | 01/11/2026 |
| S2-6 | Rol de organización «Líder de proyectos», que crea proyectos. | 01/11/2026 |
| S2-7 | Invitar al proyecto: miembro existente o invitación de S1 + rol de proyecto. | 01/11/2026 |
| S2-8 | Texto con formato sencillo (tipo Markdown), sin HTML. | 01/11/2026 |
| S2-9 | Prioridad Crítica/Alta/Media/Baja; puntos de 0 a 100. | 01/11/2026 |
| S2-10 | Campos personalizados: texto, número, fecha, lista y casilla. | 01/11/2026 |
| S2-11 | Tablero que se actualiza cada 30 s (sin tiempo real). | 01/11/2026 |
| S2-12 | Nada se borra: papelera; archivar = solo lectura. | 01/11/2026 |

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

- **Barrera de la base de datos:** el usuario de la aplicación puede activar el modo «sistema» que salta la seguridad por filas. Solo sería aprovechable con una inyección SQL (que el código evita), pero conviene separar un usuario de base solo para migraciones y tareas de plataforma. → S15, o antes si aparece una tarea de plataforma.
- **Marca antes de ingresar:** la pantalla de ingreso muestra la marca de fábrica, porque todavía no hay dirección propia por organización. → Cuando se resuelva D-01.
- **Imagen de fondo del ingreso:** el campo existe, pero falta poder subir la imagen. → S7a (junto con archivos).
- **Avisos por correo de seguridad** (cuenta bloqueada, nuevo ingreso desde otro equipo): no se envían todavía. → S5 (avisos básicos).
- **Proyectos en «Usuarios»:** el prototipo muestra en qué proyectos está cada persona; aparecerá cuando existan proyectos. → S2.
- **Cifrado de claves:** la clave SMTP y la del segundo factor se cifran con la llave de la aplicación (`APP_KEY`); en producción hay que guardarla fuera del servidor y respaldarla. → S15.
- **Ordenar dentro de una columna del tablero:** hoy el orden se cambia en el backlog; en el tablero solo se cambia de columna. → S6 o cuando se pida.
- **Roles propios en el flujo:** en «quién puede mover» solo aparecen Líder, Desarrollador, Analista y QA; los roles de proyecto creados por la organización no. → S7b.
- **Papelera para restaurar** proyectos e incidencias. → S7b.
- **Menciones con @ y «Seguir» una incidencia.** → S7b (notificaciones).
- **Tablero en tiempo real:** hoy se refresca cada 30 s; si dos mueven la misma tarjeta, gana la última. → Evaluar después del Hito 1.
- **Listas muy grandes:** listas y tablero traen hasta 1 000 incidencias por proyecto; falta paginar. → S8.
- **Búsqueda de la Plataforma:** busca por nombre o correo con hasta 200 resultados; falta paginar. → S9.
- **`make` no existe en Windows:** el manual se genera con `npm run manual` en lugar de `make manual`.
