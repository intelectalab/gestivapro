# TaskFlow Audit · Plan de sprints (propuesta)

Borrador del 2026-10-31, armado a partir del prototipo (`prototipo-taskflow-audit/`, 113 pantallas) y del esquema (`database/schema_v7.php`, 31 tablas, y `database/seeds/`). Es una propuesta: el orden y el alcance se confirman antes de empezar cada sprint.

## Lo que hay que saber antes de empezar

- **El prototipo solo muestra pantallas**: los datos son de ejemplo y no se guarda nada. Todo el sistema hay que construirlo.
- **El esquema v7 cubre solo la parte nueva** (seguridad, auditorías, venta). Las tablas de la base (organizaciones, usuarios, proyectos, incidencias, sprints, tiempo…) no existen todavía: se diseñan en S0–S2 siguiendo las mismas reglas (sirven para MariaDB y SQLite, `org_id` en todo).
- **El esquema habla de un «TaskFlow» anterior** (`lib/schema.php`, `bin/tf.php`, `docs/dev/02`, `docs/audit/07-pantallas.md` del kit). Como el proyecto es nuevo, eso se toma como referencia y no como código que ya exista.
- **En la numeración faltan M5 y M8**: hay que preguntar si se quitaron o están pendientes.

## Orden recomendado

Primero el **uso interno en GSC**, que es el escenario 1 del prototipo: la base mínima de proyectos y después la seguridad y el Estándar mínimo de entrega. Ahí está el valor del producto, y GSC lo puede usar desde que termina S5. Luego se completa el gestor de proyectos y al final van las auditorías, la IA y la venta del SaaS.

| Sprint | Nombre | Versión del prototipo | Estado |
|---|---|---|---|
| S0 | Cimientos | — | Siguiente |
| S1 | Acceso, organizaciones, usuarios y roles | Base | Pendiente |
| S2 | Proyectos e incidencias (núcleo) | Base | Pendiente |
| S3 | Código y ciclo de vida (GitHub, CI, despliegues) | Base | Pendiente |
| S4 | Seguridad: activos, escaneos y runners | 4.2 | Pendiente |
| S5 | Hallazgos, Estándar mínimo y semáforo de entregas | 4.2 | Pendiente |
| — | **Hito 1: GSC lo usa por dentro** | | |
| S6 | Planificación (Gantt, calendario, hoja de ruta, objetivos, tiempo, carga) | Base | Pendiente |
| S7 | Colaboración y automatización | Base | Pendiente |
| S8 | Dashboards y reportes | Base | Pendiente |
| S9 | Plataforma completa (superadministrador) | Base | Pendiente |
| S10 | Componentes y licencias (SBOM) | 4.3 | Pendiente |
| S11 | Auditorías con normas, informe con QR y portal del cliente | 4.4 | Pendiente |
| — | **Hito 2: se puede ofrecer auditoría como servicio** | | |
| S12 | Proveedores y riesgo del código hecho con IA | 4.5 | Pendiente |
| S13 | Cobertura ampliada, modelo de amenazas y segundo factor | 4.6 | Pendiente |
| S14 | Venta del SaaS: registro, prueba, planes y pagos | 4.7 | Pendiente |
| S15 | Producción, instalación dedicada y entrega | — | Pendiente |
| — | **Hito 3: SaaS a la venta e instalación para gobierno** | | |

## Detalle por sprint

Cada sprint cierra con: pruebas automáticas, revisión en el navegador comparando con el prototipo, una entrada en `docs/avances/`, `docs/pendientes.md` al día y el manual por rol actualizado.

### S0 · Cimientos
- Decidir el stack (decisión 1) y crear el repositorio: backend, frontend, Docker, entorno local y pruebas.
- Pasar el diseño del prototipo a componentes reutilizables: `assets/app.css` y `shell.js`, con el menú lateral, tarjetas, chips, tablas, KPI, botones y las fuentes Poppins y Plus Jakarta Sans.
- Diseñar el modelo de datos base y armar la estructura de `docs/` (avances, pendientes, instalación y despliegue, manual).
- **Listo cuando:** el sistema arranca en local con una pantalla vacía con el diseño del prototipo, y las pruebas corren.

### S1 · Acceso, organizaciones, usuarios y roles
- Pantallas: Login, Recuperar, Restablecer, Verificar-Codigo (código por correo), Cambiar-Contrasena, Invitacion, Mi-Cuenta, Config-Usuarios, Config-Roles, Config-Seguridad, Config-Organizacion, Config-General, Config-Bitacora, Plataforma-Organizaciones, Plataforma-Usuarios.
- Multi-organización (cada una ve solo sus datos), los roles y permisos de `roles_permissions.json` y una bitácora de todo lo que se hace.
- **Listo cuando:** el superadministrador crea una organización, invita a su administrador, este invita a su equipo con roles, y nadie puede ver datos de otra organización (probado como lo haría un atacante).

### S2 · Proyectos e incidencias (núcleo)
- Pantallas: Proyectos, Proyectos-Plantillas, Proyecto-Resumen, Proyecto-Backlog (sprints), Proyecto-Tablero (arrastrar), Proyecto-Lista, Proyecto-Tabla, Incidencia-Detalle, Proyecto-Equipo, Proyecto-Actividad, Proyecto-Config (flujo, campos, etiquetas), Config-Tipos.
- **Listo cuando:** se crea un proyecto desde una plantilla (Scrum, Kanban, Cascada…) y se trabajan las incidencias de punta a punta.

### S3 · Código y ciclo de vida
- Pantallas: Proyecto-Codigo (Conexion, Commits, PR, CI, Releases, Personas), Ciclo-de-Vida, Proyecto-Ciclo (Bitacora, Despliegues, Orquestacion, Trazabilidad), Proyecto-Versiones, Config-Integraciones, Proyecto-Config-Integraciones.
- Conexión con GitHub, ambientes (Desarrollo, Pruebas, Producción) y registro de despliegues (`sdlc_deploys` con huella del artefacto).
- **Listo cuando:** un proyecto muestra sus commits, PR y despliegues, y se sabe qué versión está en cada ambiente.

### S4 · Seguridad: activos, escaneos y runners (4.2)
- Pantallas: Seguridad-Resumen, Seguridad-Activos, Seguridad-Escaneos, Conectar-CI, Plataforma-Runners.
- Tablas: `sec_assets`, `scan_profiles`, `scan_runners`, `scan_jobs`, `scan_artifacts`, `ext_integrations`.
- Runners que ejecutan los escáneres, reciben resultados en SARIF (máximo 20 MB) y escaneos manuales o programados. Si se escanea un sitio en vivo, se adjunta la autorización.
- **Listo cuando:** se registra un repositorio o una URL, se lanza un escaneo y los resultados llegan al sistema.

### S5 · Hallazgos, Estándar mínimo y semáforo (4.2)
- Pantallas: Seguridad-Hallazgos, Hallazgo-Detalle, Entrega-Proyecto, Semaforo-Entregas, Centro-Ayuda y la configuración de seguridad y entrega.
- Tablas: `findings`, `finding_events`, `finding_occurrences`, `finding_library`, `delivery_standards`, `delivery_items`, `delivery_checks`, `org_settings`.
- Plazos por gravedad (7, 30, 90 y 180 días), prioridad por CVSS y EPSS, falso positivo y riesgo aceptado con permiso propio, y el **bloqueo de Producción** mientras no se cumplan los 21 puntos (S1–S14, F1–F7) o haya un hallazgo alto abierto.
- **Listo cuando:** un hallazgo pasa de «nuevo» a corregido y verificado, y una entrega queda bloqueada hasta cumplir el Estándar.

### S6 · Planificación
- Pantallas: Proyecto-Gantt, Proyecto-Calendario, Proyecto-Dependencias, Hoja-de-Ruta, Objetivos, Portafolios, Tiempo, Carga-de-Trabajo, Proyecto-Carga, Proyecto-Riesgos.

### S7 · Colaboración y automatización
- Pantallas: Proyecto-Archivos, Proyecto-Documentacion, Proyecto-Formularios, Formulario-Publico, Proyecto-Importar, Notificaciones, Config-Recordatorios, Config-Correo, Config-Plantillas-Correo, Proyecto-Config-Automatizacion, Filtros, Busqueda, Papelera, Persona, Equipos.

### S8 · Dashboards y reportes
- Pantallas: Dashboard-Roles (uno por rol), Mi-Dashboard (widgets), Mi-Trabajo, Reportes, Reporte-Detalle, Proyecto-Informes. Descarga en Excel y PDF con gráficos.

### S9 · Plataforma completa
- Pantallas: Plataforma-Actividad, Plataforma-Incidentes, Plataforma-Auditoria (bitácora global), Plataforma-Copias (respaldos).

### S10 · Componentes y licencias (4.3)
- Pantalla: Componentes-SBOM. Tablas: `sbom_components`, `license_policies`, `vuln_intel`.
- Las bases de vulnerabilidades se actualizan cada noche (a las 03:00) y avisan de vulnerabilidades nuevas en componentes ya registrados sin volver a escanear.

### S11 · Auditorías (4.4)
- Pantallas: Auditorias-Lista, Auditoria-Alcance, Auditoria-Pentest, Auditoria-Hallazgos, Auditoria-Controles, Auditoria-Informe, Verificacion-Publica (QR), Portal-Cliente.
- Tablas: `standards`, `standard_controls`, `audits`, `audit_controls`, `audit_findings`, `audit_reports`. Las normas (OWASP ASVS 5.0…) se importan del CSV oficial, no se copian a mano.
- **Listo cuando:** se emite un informe firmado con un QR que cualquiera puede verificar, y el cliente lo ve en su portal.

### S12 · Proveedores y riesgo IA (4.5)
- Pantallas: Proveedores, Riesgo-IA, Asistente-IA (opcional). Tabla: `ai_risk_snapshots`. Depende de la decisión 6.

### S13 · Cobertura ampliada (4.6)
- Pantallas: Cobertura-Ampliada (APIs, móvil, apps con IA, nube), Modelo-Amenazas, Segundo-Factor.
- Tablas: `threat_models`, `user_mfa`, y `mfa_required` en usuarios. Datos personales (Ley 29733) y modo sin internet.

### S14 · Venta del SaaS (4.7)
- Pantallas: Registro (prueba de 14 días), Plan-y-Pagos, Negocio-Plataforma.
- Tablas: `plans`, `subscriptions`, `billing_invoices`, `legal_acceptances`, `org_usage`, y datos de facturación y RUC en organizaciones.
- Aviso 3 días antes de que termine la prueba, 30 días de gracia antes del cierre, límites por plan, pasarela de pago y comprobantes SUNAT. Depende de las decisiones 4 y 7.

### S15 · Producción y entrega
- Docker en el VPS, ambiente de pruebas, prueba de seguridad completa del propio sistema (que cumpla su Estándar mínimo), guía de instalación dedicada para gobierno, manual final y guion de presentación.

## Decisiones antes de S0 (con mi recomendación)

1. **Stack.** Recomiendo Laravel + React con MariaDB, como en el ERP: se reutilizan la forma de probar, documentar y desplegar. Otra opción es PHP sin framework, como sugiere el esquema (`lib/schema.php`).
2. **Orden.** Recomiendo el de la tabla: el uso interno de GSC primero (hito 1 en S5). Otra opción es construir todo el gestor de proyectos (S6–S9) antes de la seguridad.
3. **Dominio y servidor.** El prototipo menciona `proyectos.intelectalab.com` en el VPS de Contabo con Docker. Confirmarlo con jefatura; solo bloquea S15.
4. **Precios y límites de los planes** (DN-02). Lo decide jefatura; solo bloquea S14.
5. **Motores de escaneo del runner** (por ejemplo ZAP para sitios web; DT-04 pide confirmar la versión). Bloquea S4.
6. **Proveedor de IA** para el asistente y el riesgo IA. Es opcional; solo bloquea parte de S12.
7. **Pasarela de pago y facturación electrónica.** Bloquea S14.
8. **Documento de especificación y kit** (`docs/audit/07-pantallas.md`…). Si existe, pasa a ser el «Maestro» que manda sobre el prototipo.
9. **M5 y M8.** ¿Se quitaron o faltan?
