# Modelo de datos

Modelo propio, diseñado desde cero. El esquema v7 del material de partida (`database/schema_v7.php`) sirve como referencia de lo que hay que guardar, no como plantilla obligatoria.

## Reglas

1. **Toda tabla que pertenece a una organización lleva `org_id`** (UUID) con clave foránea a `organizations`, y se activa la seguridad por filas con `Rls::enable()` en su migración.
2. **El modelo de Laravel usa `BelongsToOrg`**: filtra por organización, llena `org_id` al crear e impide crear o mover registros a otra organización.
3. **Claves foráneas en todas las relaciones.** Se borra en cascada solo lo que no tiene sentido sin su dueño.
4. **Nombres de tablas y columnas en inglés; todo lo que ve la gente, en español.**
5. **Lo que se borra va a la papelera** (`deleted_at`). La bitácora no se borra nunca.
6. **Las fechas se guardan en la zona horaria America/Lima.**

## Tablas creadas en S0

| Tabla | Para qué | Seguridad por filas |
|---|---|---|
| `organizations` | Organizaciones: interna, SaaS o dedicada; estado, RUC y dominio propio. | No (es la que resuelve la organización) |
| `users` | Personas. `is_platform_admin` marca al superadministrador. También guarda el bloqueo por intentos y el segundo factor obligatorio. | No (una persona puede estar en varias organizaciones) |
| `roles` | Roles de cada organización (los de fábrica con `is_system`). | Sí |
| `role_permissions` | Qué permisos tiene cada rol. El catálogo está en `config/permissions.php`. | Sí |
| `memberships` | A qué organización pertenece cada persona y con qué rol. | Sí |
| `org_settings` | Ajustes por organización en JSON: apariencia, etiquetas, módulos, plazos… | Sí |
| `audit_logs` | Bitácora: quién, qué, cuándo, desde dónde, valor anterior y nuevo. La base rechaza cambios y borrados. | Sí (las filas sin organización son de la plataforma) |

## Tablas y columnas agregadas en S1

| Tabla | Para qué | Seguridad por filas |
|---|---|---|
| `roles.scope` | Nivel del rol: `org` (organización) o `project` (proyecto). | (columna) |
| `users.theme`, `users.password_changed_at` | Tema elegido y fecha del último cambio de contraseña (para el vencimiento). | (columnas) |
| `invitations` | Invitaciones: correo, rol, hash del enlace (el enlace solo va por correo), vencimiento, aceptada o anulada. | Sí |
| `user_mfa` | Segundo factor: clave TOTP cifrada, hashes de los códigos de recuperación y último código usado (para que no se repita). | No (es de la persona) |
| `login_attempts` | Cada intento de ingreso, correcto o fallido, con motivo e IP. | No |
| `email_login_codes` | Códigos de ingreso por correo: solo el hash, vencen a los 10 minutos y aceptan 5 intentos. | No |

Ajustes por organización en `org_settings` (clave → valor): `appearance` (marca, ingreso, logo y favicon), `labels` (etiquetas), `modules` (módulos), `access` (seguridad de acceso), `mail` (correo; la contraseña va cifrada) y `general`.

## Tablas previstas por sprint

| Sprint | Tablas (nombres tentativos) |
|---|---|
| S2 | `projects`, `project_members`, `project_templates`, `issue_types`, `workflows`, `workflow_states`, `issues`, `issue_comments`, `labels`, `custom_fields`, `sprints`, `activities` |
| S3 | `repositories`, `commits`, `pull_requests`, `ci_runs`, `releases`, `environments`, `deploys`, `versions`, `lifecycle_phases`, `quality_gates` |
| S4 | `sec_assets`, `scan_profiles`, `scan_runners`, `scan_jobs`, `scan_artifacts`, `ext_integrations` |
| S5 | `findings`, `finding_events`, `finding_occurrences`, `delivery_standards`, `delivery_items`, `delivery_checks`, `notifications`, `backups` |
| S6–S9 | Planificación, tiempo, archivos, formularios, filtros, papelera, reportes |
| S10 | `sbom_components`, `license_policies`, `vuln_intel` |
| S11 | `standards`, `standard_controls`, `audits`, `audit_controls`, `audit_findings`, `audit_reports`, `finding_library` |
| S12–S13 | `vendors`, `ai_risk_snapshots`, `threat_models` |
| S14 | `plans`, `subscriptions`, `billing_invoices`, `legal_acceptances`, `org_usage` |

Las semillas del material de partida (`database/seeds/*.json`) se cargan en el sprint que usa cada tabla: el Estándar mínimo en S5, las normas en S11 y los planes (con precios de prueba) en S14.
