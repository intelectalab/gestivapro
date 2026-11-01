<?php
declare(strict_types=1);

/**
 * TaskFlow Audit · esquema v7 (fuente de verdad del modelo de datos nuevo).
 *
 * Cómo se integra en TaskFlow (receta docs/dev/02 · Base de datos y migraciones):
 *   1. Copiar cada entrada de tfa_schema_tables() dentro del arreglo $t de schema_sql() en lib/schema.php.
 *   2. Copiar tfa_schema_indexes() al arreglo $idx de schema_sql().
 *   3. Copiar tfa_schema_added_columns() dentro de schema_added_columns() (claves 'tabla#7').
 *   4. Subir SCHEMA_VERSION a 7 y documentar cada tabla en DEVDOC_TABLES (lib/devdocs.php) con tfa_schema_docs().
 * Reglas: tipos portables MySQL/MariaDB ↔ SQLite (los mismos que ya usa TaskFlow), sin claves foráneas (como el resto del esquema),
 * org_id en toda tabla que pertenezca a una organización, fechas DATETIME/DATE en la zona horaria de la aplicación.
 * Este archivo lo carga tfa/tools/verificar_esquema.php para comprobar que el esquema completo (base + v7) se crea en SQLite.
 */

function tfa_schema_tables(string $pk): array
{
    return [
        /* ---- Base común ---- */
        'org_settings' => "id $pk, org_id INT NOT NULL DEFAULT 1, k VARCHAR(60) NOT NULL, v TEXT NULL, updated_at DATETIME NOT NULL",
        'ext_integrations' => "ikey VARCHAR(30) NOT NULL PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 1, last_run_at DATETIME NULL, last_ok_at DATETIME NULL,
                    last_error VARCHAR(500) NULL, meta TEXT NULL",
        'org_usage' => "id $pk, org_id INT NOT NULL DEFAULT 1, period VARCHAR(7) NOT NULL, metric VARCHAR(30) NOT NULL, qty INT NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL",

        /* ---- M1 · Activos y escaneos ---- */
        'sec_assets' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'repo', name VARCHAR(150) NOT NULL,
                    ref VARCHAR(500) NULL, repo_id INT NULL, branch VARCHAR(120) NULL, criticality VARCHAR(10) NOT NULL DEFAULT 'media',
                    environment VARCHAR(20) NULL, owner_id INT NULL, auth_attachment_id INT NULL, auth_expires DATE NULL,
                    credentials_enc TEXT NULL, active TINYINT NOT NULL DEFAULT 1, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
        'scan_profiles' => "id $pk, org_id INT NOT NULL DEFAULT 1, asset_id INT NOT NULL, name VARCHAR(80) NOT NULL, engines TEXT NOT NULL,
                    schedule VARCHAR(10) NOT NULL DEFAULT 'manual', run_hour INT NULL, run_weekday INT NULL, timeout_min INT NOT NULL DEFAULT 30,
                    options TEXT NULL, enabled TINYINT NOT NULL DEFAULT 1, last_run_at DATETIME NULL, created_at DATETIME NOT NULL",
        'scan_runners' => "id $pk, org_id INT NULL, name VARCHAR(80) NOT NULL, token_hash VARCHAR(64) NOT NULL, prefix VARCHAR(12) NOT NULL,
                    engines TEXT NULL, status VARCHAR(10) NOT NULL DEFAULT 'activo', last_seen_at DATETIME NULL, last_ip VARCHAR(45) NULL,
                    created_by INT NULL, created_at DATETIME NOT NULL",
        'scan_jobs' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, asset_id INT NOT NULL, profile_id INT NULL,
                    status VARCHAR(10) NOT NULL DEFAULT 'queued', source VARCHAR(10) NOT NULL DEFAULT 'managed', runner_id INT NULL, requested_by INT NULL,
                    commit_sha VARCHAR(64) NULL, branch VARCHAR(120) NULL, version_id INT NULL, engines TEXT NULL, attempts INT NOT NULL DEFAULT 0,
                    queued_at DATETIME NOT NULL, started_at DATETIME NULL, finished_at DATETIME NULL, timeout_at DATETIME NULL,
                    summary TEXT NULL, log MEDIUMTEXT NULL, error VARCHAR(500) NULL",
        'scan_artifacts' => "id $pk, job_id INT NOT NULL, engine VARCHAR(20) NOT NULL, format VARCHAR(12) NOT NULL, path VARCHAR(255) NOT NULL,
                    sha256 VARCHAR(64) NOT NULL, bytes INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL",

        /* ---- M2 · Hallazgos ---- */
        'findings' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, asset_id INT NOT NULL, fingerprint VARCHAR(64) NOT NULL,
                    title VARCHAR(255) NOT NULL, category VARCHAR(12) NOT NULL DEFAULT 'sast', engine VARCHAR(20) NOT NULL, rule_id VARCHAR(190) NULL,
                    cwe VARCHAR(20) NULL, owasp VARCHAR(20) NULL, cve VARCHAR(30) NULL, package VARCHAR(190) NULL, package_version VARCHAR(60) NULL,
                    fixed_version VARCHAR(60) NULL, cvss DECIMAL(3,1) NULL, epss DECIMAL(6,5) NULL, kev TINYINT NOT NULL DEFAULT 0,
                    severity VARCHAR(10) NOT NULL DEFAULT 'media', priority VARCHAR(10) NOT NULL DEFAULT 'media', priority_reason VARCHAR(255) NULL,
                    status VARCHAR(15) NOT NULL DEFAULT 'nuevo', file VARCHAR(500) NULL, line INT NULL, snippet TEXT NULL, evidence TEXT NULL,
                    recommendation TEXT NULL, delivery_item VARCHAR(10) NULL, first_seen_job INT NULL, last_seen_job INT NULL,
                    first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, sla_due DATE NULL, assignee_id INT NULL, task_id INT NULL,
                    accepted_until DATE NULL, accepted_by INT NULL, closed_at DATETIME NULL, reopened_count INT NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
        'finding_events' => "id $pk, finding_id INT NOT NULL, user_id INT NULL, kind VARCHAR(14) NOT NULL DEFAULT 'status', from_status VARCHAR(15) NULL,
                    to_status VARCHAR(15) NULL, note TEXT NULL, ai_provider VARCHAR(30) NULL, created_at DATETIME NOT NULL",
        'finding_occurrences' => "id $pk, finding_id INT NOT NULL, job_id INT NOT NULL, engine VARCHAR(20) NOT NULL, file VARCHAR(500) NULL, line INT NULL,
                    created_at DATETIME NOT NULL",

        /* ---- M3 · Componentes ---- */
        'sbom_components' => "id $pk, org_id INT NOT NULL DEFAULT 1, asset_id INT NOT NULL, job_id INT NOT NULL, name VARCHAR(190) NOT NULL,
                    version VARCHAR(60) NULL, purl VARCHAR(500) NULL, ecosystem VARCHAR(20) NULL, license VARCHAR(120) NULL,
                    direct TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL",
        'license_policies' => "id $pk, org_id INT NOT NULL DEFAULT 1, license VARCHAR(120) NOT NULL, decision VARCHAR(10) NOT NULL DEFAULT 'review',
                    note VARCHAR(255) NULL, created_at DATETIME NOT NULL",
        'vuln_intel' => "cve VARCHAR(30) NOT NULL PRIMARY KEY, epss DECIMAL(6,5) NULL, percentile DECIMAL(6,5) NULL, epss_date DATE NULL,
                    kev TINYINT NOT NULL DEFAULT 0, kev_date DATE NULL, summary VARCHAR(500) NULL, updated_at DATETIME NOT NULL",

        /* ---- M4 · Auditorías y normas ---- */
        'standards' => "id $pk, code VARCHAR(20) NOT NULL, name VARCHAR(150) NOT NULL, version VARCHAR(20) NULL, source_url VARCHAR(255) NULL,
                    active TINYINT NOT NULL DEFAULT 1",
        'standard_controls' => "id $pk, standard_id INT NOT NULL, ref VARCHAR(30) NOT NULL, chapter VARCHAR(150) NULL, level INT NULL,
                    title VARCHAR(255) NOT NULL, description TEXT NULL, auto_rule TEXT NULL, position INT NOT NULL DEFAULT 0",
        'audits' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, code VARCHAR(20) NOT NULL, title VARCHAR(200) NOT NULL,
                    client_name VARCHAR(150) NULL, vendor_name VARCHAR(150) NULL, published SMALLINT NOT NULL DEFAULT 0, scope TEXT NULL, standard_ids VARCHAR(255) NULL, level INT NULL, auditor_id INT NULL, reviewer_id INT NULL,
                    status VARCHAR(12) NOT NULL DEFAULT 'planificada', starts_on DATE NULL, ends_on DATE NULL, score INT NULL, dimension_scores TEXT NULL,
                    verdict VARCHAR(30) NULL, valid_until DATE NULL, limitations TEXT NULL, created_by INT NULL, created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL",
        'audit_controls' => "id $pk, audit_id INT NOT NULL, control_id INT NOT NULL, result VARCHAR(8) NOT NULL DEFAULT 'pending',
                    source VARCHAR(6) NOT NULL DEFAULT 'manual', evidence TEXT NULL, attachment_id INT NULL, note TEXT NULL, by_user INT NULL,
                    updated_at DATETIME NOT NULL",
        'audit_findings' => "audit_id INT NOT NULL, finding_id INT NOT NULL",
        'audit_reports' => "id $pk, audit_id INT NOT NULL, version INT NOT NULL DEFAULT 1, pdf_path VARCHAR(255) NOT NULL, sha256 VARCHAR(64) NOT NULL,
                    verify_token VARCHAR(64) NOT NULL, issued_at DATETIME NOT NULL, issued_by INT NULL, revoked_at DATETIME NULL, revoke_reason VARCHAR(500) NULL",
        'finding_library' => "id $pk, org_id INT NOT NULL DEFAULT 1, title VARCHAR(200) NOT NULL, category VARCHAR(12) NOT NULL DEFAULT 'manual',
                    cwe VARCHAR(20) NULL, severity VARCHAR(10) NOT NULL DEFAULT 'media', description TEXT NULL, impact TEXT NULL,
                    recommendation TEXT NULL, refs TEXT NULL, created_at DATETIME NOT NULL",

        /* ---- M6 · Riesgo IA ---- */
        'ai_risk_snapshots' => "id $pk, org_id INT NOT NULL DEFAULT 1, asset_id INT NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL,
                    large_pr_unreviewed_pct DECIMAL(5,2) NULL, ai_coauthor_pct DECIMAL(5,2) NULL, phantom_deps INT NOT NULL DEFAULT 0,
                    findings_per_kloc DECIMAL(8,2) NULL, score INT NULL, details TEXT NULL, created_at DATETIME NOT NULL",

        /* ---- M7 · Estándar mínimo de entrega ---- */
        'delivery_standards' => "id $pk, org_id INT NOT NULL DEFAULT 1, name VARCHAR(120) NOT NULL, version INT NOT NULL DEFAULT 1,
                    active TINYINT NOT NULL DEFAULT 1, created_by INT NULL, created_at DATETIME NOT NULL",
        'delivery_items' => "id $pk, standard_id INT NOT NULL, code VARCHAR(10) NOT NULL, area VARCHAR(14) NOT NULL DEFAULT 'seguridad',
                    title VARCHAR(255) NOT NULL, kind VARCHAR(8) NOT NULL DEFAULT 'manual', auto_rule TEXT NULL, help_slug VARCHAR(60) NULL,
                    blocking TINYINT NOT NULL DEFAULT 1, position INT NOT NULL DEFAULT 0",
        'delivery_checks' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, version_id INT NOT NULL DEFAULT 0, phase_id INT NULL, standard_id INT NOT NULL,
                    item_id INT NOT NULL, result VARCHAR(8) NOT NULL DEFAULT 'pending', evidence TEXT NULL, attachment_id INT NULL, job_id INT NULL,
                    by_user INT NULL, checked_at DATETIME NULL, forced_reason VARCHAR(500) NULL, updated_at DATETIME NOT NULL",

        /* ---- M9 · Cobertura ampliada ---- */
        'threat_models' => "id $pk, org_id INT NOT NULL DEFAULT 1, project_id INT NOT NULL, version INT NOT NULL DEFAULT 1, title VARCHAR(200) NOT NULL,
                    diagram_doc_id INT NULL, threats TEXT NULL, residual_risk VARCHAR(10) NULL, approved_by INT NULL, approved_at DATETIME NULL,
                    created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
        'user_mfa' => "user_id INT NOT NULL PRIMARY KEY, totp_secret_enc VARCHAR(255) NOT NULL, recovery_codes TEXT NULL, enabled_at DATETIME NULL,
                    last_used_at DATETIME NULL",

        /* ---- M10 · Venta del SaaS ---- */
        'plans' => "id $pk, code VARCHAR(30) NOT NULL, name VARCHAR(80) NOT NULL, price_pen DECIMAL(10,2) NULL, price_usd DECIMAL(10,2) NULL,
                    period VARCHAR(10) NOT NULL DEFAULT 'mensual', limits TEXT NULL, features TEXT NULL, public TINYINT NOT NULL DEFAULT 1,
                    position INT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1",
        'subscriptions' => "id $pk, org_id INT NOT NULL, plan_id INT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'trial', trial_ends DATE NULL,
                    current_period_end DATE NULL, gateway VARCHAR(20) NULL, gateway_ref VARCHAR(120) NULL, cancel_at DATETIME NULL,
                    created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL",
        'billing_invoices' => "id $pk, org_id INT NOT NULL, subscription_id INT NOT NULL, amount DECIMAL(10,2) NOT NULL, currency VARCHAR(3) NOT NULL DEFAULT 'PEN',
                    status VARCHAR(10) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, doc_type VARCHAR(8) NULL, sunat_serie VARCHAR(8) NULL,
                    sunat_numero INT NULL, sunat_status VARCHAR(12) NULL, pdf_path VARCHAR(255) NULL, xml_path VARCHAR(255) NULL,
                    gateway_ref VARCHAR(120) NULL, created_at DATETIME NOT NULL",
        'legal_acceptances' => "id $pk, org_id INT NOT NULL, user_id INT NOT NULL, doc VARCHAR(20) NOT NULL, doc_version VARCHAR(20) NOT NULL,
                    accepted_at DATETIME NOT NULL, ip VARCHAR(45) NULL",
    ];
}

function tfa_schema_indexes(): array
{
    return [
        'CREATE UNIQUE INDEX idx_orgset_key ON org_settings (org_id, k)',
        'CREATE UNIQUE INDEX idx_orgusage_key ON org_usage (org_id, period, metric)',
        'CREATE INDEX idx_assets_project ON sec_assets (project_id)',
        'CREATE INDEX idx_profiles_asset ON scan_profiles (asset_id)',
        'CREATE UNIQUE INDEX idx_runners_hash ON scan_runners (token_hash)',
        'CREATE INDEX idx_jobs_status ON scan_jobs (status, queued_at)',
        'CREATE INDEX idx_jobs_asset ON scan_jobs (asset_id)',
        'CREATE INDEX idx_artifacts_job ON scan_artifacts (job_id)',
        'CREATE UNIQUE INDEX idx_findings_fp ON findings (asset_id, fingerprint)',
        'CREATE INDEX idx_findings_project ON findings (project_id, status, priority)',
        'CREATE INDEX idx_findings_sla ON findings (status, sla_due)',
        'CREATE INDEX idx_findings_cve ON findings (cve)',
        'CREATE INDEX idx_fevents_finding ON finding_events (finding_id)',
        'CREATE INDEX idx_foccur_finding ON finding_occurrences (finding_id)',
        'CREATE INDEX idx_sbom_asset ON sbom_components (asset_id, job_id)',
        'CREATE INDEX idx_sbom_purl ON sbom_components (purl)',
        'CREATE UNIQUE INDEX idx_licpol_key ON license_policies (org_id, license)',
        'CREATE UNIQUE INDEX idx_standards_code ON standards (code)',
        'CREATE INDEX idx_controls_std ON standard_controls (standard_id)',
        'CREATE UNIQUE INDEX idx_audits_code ON audits (org_id, code)',
        'CREATE UNIQUE INDEX idx_actrl_key ON audit_controls (audit_id, control_id)',
        'CREATE UNIQUE INDEX idx_afind_key ON audit_findings (audit_id, finding_id)',
        'CREATE UNIQUE INDEX idx_areports_token ON audit_reports (verify_token)',
        'CREATE INDEX idx_areports_audit ON audit_reports (audit_id)',
        'CREATE INDEX idx_airisk_asset ON ai_risk_snapshots (asset_id, period_end)',
        'CREATE INDEX idx_ditems_std ON delivery_items (standard_id)',
        'CREATE UNIQUE INDEX idx_dchecks_key ON delivery_checks (project_id, version_id, item_id)',
        'CREATE INDEX idx_threat_project ON threat_models (project_id)',
        'CREATE UNIQUE INDEX idx_plans_code ON plans (code)',
        'CREATE INDEX idx_subs_org ON subscriptions (org_id)',
        'CREATE INDEX idx_invoices_org ON billing_invoices (org_id)',
        'CREATE INDEX idx_legal_org ON legal_acceptances (org_id, doc)',
    ];
}

/** Columnas nuevas en tablas existentes (se agregan con schema_added_columns()). */
function tfa_schema_added_columns(): array
{
    return [
        'organizations#7' => ['kind' => "VARCHAR(12) NOT NULL DEFAULT 'saas'", 'trial_ends' => 'DATE NULL', 'ruc' => 'VARCHAR(11) NULL',
                              'billing_name' => 'VARCHAR(150) NULL', 'billing_address' => 'VARCHAR(255) NULL', 'white_label_domain' => 'VARCHAR(150) NULL'],
        'users#7' => ['mfa_required' => 'TINYINT NOT NULL DEFAULT 0'],
        'sdlc_deploys#7' => ['artifact_sha256' => 'VARCHAR(64) NULL', 'signature' => 'TEXT NULL'],
    ];
}

/** Descripción de cada tabla para DEVDOC_TABLES y para docs/audit/02-modelo-de-datos.md. */
function tfa_schema_docs(): array
{
    return [
        'org_settings' => ['Base', 'Ajustes por organización (SLA, umbrales de prioridad, clave de IA cifrada, política de entrega). Clave única org_id + k.'],
        'ext_integrations' => ['Base', 'Estado de cada integración externa (EPSS, KEV, OSV, bases del escáner, registros de paquetes, IA): interruptor y última actualización.'],
        'org_usage' => ['Base', 'Consumo mensual por organización (minutos de escaneo, activos, almacenamiento) para los límites del plan.'],
        'sec_assets' => ['M1', 'Activo evaluado: repositorio, imagen, URL, ZIP, API, app móvil o cuenta de nube. Una URL exige carta de autorización vigente para DAST.'],
        'scan_profiles' => ['M1', 'Motores y frecuencia de escaneo de un activo.'],
        'scan_runners' => ['M1', 'Ejecutores registrados; se autentican con un token propio (solo se guarda su hash).'],
        'scan_jobs' => ['M1', 'Cola e historial de escaneos (managed, ci, upload, intel).'],
        'scan_artifacts' => ['M1', 'Archivos originales recibidos de cada motor, guardados fuera de la carpeta pública con su hash.'],
        'findings' => ['M2', 'Hallazgo consolidado y deduplicado por huella; único por activo + huella.'],
        'finding_events' => ['M2', 'Historial del hallazgo (solo inserción): cambios de estado, comentarios y sugerencias de la IA (kind).'],
        'finding_occurrences' => ['M2', 'Escaneos y motores que vieron el hallazgo.'],
        'sbom_components' => ['M3', 'Componentes del SBOM por escaneo.'],
        'license_policies' => ['M3', 'Licencias permitidas, a revisar o prohibidas por organización.'],
        'vuln_intel' => ['M3', 'EPSS y KEV por CVE, actualizados por el cron.'],
        'standards' => ['M4', 'Normas de referencia (ASVS5, OWASP10, ISO25010, ISO27001, LPDP29733, SBS504, OWASPLLM10, OWASPAPI10, MASVS).'],
        'standard_controls' => ['M4', 'Controles de cada norma, con regla automática opcional.'],
        'audits' => ['M4', 'Encargo de auditoría con alcance, normas, auditor, revisor, puntaje y dictamen.'],
        'audit_controls' => ['M4', 'Resultado de cada control en una auditoría.'],
        'audit_findings' => ['M4', 'Hallazgos incluidos en la auditoría.'],
        'audit_reports' => ['M5', 'Informe emitido e inmutable (hash SHA-256, token de verificación del QR, revocación).'],
        'finding_library' => ['M4', 'Biblioteca de hallazgos de pentest manual en español, por organización.'],
        'ai_risk_snapshots' => ['M6', 'Índice de riesgo IA por activo y periodo.'],
        'delivery_standards' => ['M7', 'Estándar mínimo de entrega con versiones, por organización.'],
        'delivery_items' => ['M7', 'Puntos del estándar (S1–S14, F1–F7 u otros propios).'],
        'delivery_checks' => ['M7', 'Resultado de cada punto en cada entrega (proyecto + versión; version_id 0 = proyecto sin versiones).'],
        'threat_models' => ['M9', 'Modelo de amenazas STRIDE por proyecto y versión.'],
        'user_mfa' => ['M9', 'Segundo factor con app (TOTP) y códigos de recuperación.'],
        'plans' => ['M10', 'Planes comerciales con precios y límites.'],
        'subscriptions' => ['M10', 'Suscripción de cada organización.'],
        'billing_invoices' => ['M10', 'Cobros y comprobantes electrónicos SUNAT.'],
        'legal_acceptances' => ['M10', 'Aceptación de términos, privacidad y acuerdo de tratamiento de datos, con versión.'],
    ];
}
