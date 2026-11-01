<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S4 · Seguridad: activos y escaneos. Activos con carta de autorización (DAST), perfiles, tokens de CI
 * por proyecto, trabajos de escaneo y sus archivos originales, hallazgos consolidados por huella y
 * dónde se vieron, runners y la inteligencia pública de vulnerabilidades (EPSS y KEV).
 * Todo lo de una organización lleva org_id con seguridad por filas. vuln_intel es pública (sin org_id)
 * y los runners de plataforma no tienen organización (org_id vacío): esas dos tablas no usan RLS.
 */
return new class extends Migration
{
    private const TABLES = ['sec_assets', 'scan_profiles', 'ci_tokens', 'scan_jobs', 'scan_artifacts', 'findings', 'finding_occurrences'];

    public function up(): void
    {
        Schema::create('sec_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('kind', 10); // repo | url | image | zip
            $table->string('name', 150);
            $table->string('ref', 500); // URL del repositorio, dirección web, imagen:etiqueta o nombre del ZIP
            $table->string('branch', 120)->nullable();
            $table->string('criticality', 10)->default('media'); // critica | alta | media | baja
            $table->string('environment', 15)->nullable(); // desarrollo | qa | preproduccion | produccion
            // Carta de autorización (solo direcciones web) y archivo ZIP: fuera de la carpeta pública, con su huella.
            $table->string('auth_path', 255)->nullable();
            $table->string('auth_sha256', 64)->nullable();
            $table->date('auth_expires_on')->nullable();
            $table->foreignId('auth_uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('auth_uploaded_at')->nullable();
            $table->string('file_path', 255)->nullable();
            $table->string('file_sha256', 64)->nullable();
            $table->unsignedInteger('file_bytes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('scan_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->unique()->constrained('sec_assets')->cascadeOnDelete();
            $table->jsonb('engines'); // opengrep | gitleaks | trivy | syft | zap
            $table->string('schedule', 10)->default('manual'); // manual | diario | semanal
            $table->unsignedTinyInteger('run_hour')->default(2);
            $table->unsignedTinyInteger('run_weekday')->default(1);
            $table->unsignedSmallInteger('timeout_min')->default(30);
            $table->string('zap_mode', 8)->default('pasivo'); // pasivo | activo
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
        });

        // Token del CI: solo sirve para subir resultados de un proyecto. Se guarda solo su hash.
        Schema::create('ci_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('prefix', 12);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('scan_runners', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->nullable()->constrained('organizations')->cascadeOnDelete(); // vacío = plataforma
            $table->string('name', 80);
            $table->string('kind', 6); // codigo | dast
            $table->string('prefix', 12);
            $table->string('token_hash', 64)->unique();
            $table->string('status', 10)->default('activo'); // activo | revocado
            $table->string('version', 20)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('scan_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->string('source', 10); // ci | subido | manual | diario | semanal
            $table->string('status', 10)->default('en_cola'); // en_cola | corriendo | procesando | terminado | fallo | cancelado
            $table->jsonb('engines')->nullable();
            $table->string('zap_mode', 8)->nullable();
            $table->unsignedSmallInteger('timeout_min')->default(30);
            $table->foreignId('runner_id')->nullable()->constrained('scan_runners')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ci_token_id')->nullable()->constrained('ci_tokens')->nullOnDelete();
            $table->string('commit_sha', 40)->nullable();
            $table->string('branch', 120)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->jsonb('summary')->nullable(); // {nuevos, repetidos, cerrados, motores}
            $table->text('log')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('queued_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'queued_at']);
            $table->index(['asset_id', 'finished_at']);
        });

        Schema::create('scan_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('job_id')->constrained('scan_jobs')->cascadeOnDelete();
            $table->string('engine', 20);
            $table->string('format', 12); // sarif | trivy | zap | cyclonedx | spdx
            $table->string('original_name', 150);
            $table->string('path', 255);
            $table->string('sha256', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('results')->default(0);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('findings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('title', 255);
            $table->string('category', 8); // sast | secreto | sca | dast
            $table->string('engine', 20);
            $table->string('rule_id', 190)->nullable();
            $table->string('cwe', 20)->nullable();
            $table->string('cve', 30)->nullable();
            $table->string('package', 190)->nullable();
            $table->string('package_version', 60)->nullable();
            $table->string('fixed_version', 60)->nullable();
            $table->decimal('cvss', 3, 1)->nullable();
            $table->string('severity', 8); // critica | alta | media | baja
            $table->string('priority', 8);
            $table->string('priority_reason', 255)->nullable();
            $table->string('status', 10)->default('nuevo'); // nuevo | abierto | cerrado (la atención completa llega en S5)
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('location', 500)->nullable(); // dirección web (DAST)
            $table->text('snippet')->nullable(); // nunca un secreto: Gitleaks se guarda oculto
            $table->text('description')->nullable();
            $table->foreignId('first_seen_job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->foreignId('last_seen_job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedSmallInteger('reopened_count')->default(0);
            $table->timestamps();
            $table->unique(['asset_id', 'fingerprint']);
            $table->index(['project_id', 'status', 'priority']);
            $table->index(['cve']);
        });

        Schema::create('finding_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
            $table->foreignId('job_id')->constrained('scan_jobs')->cascadeOnDelete();
            $table->string('engine', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['finding_id', 'job_id']);
        });

        // Inteligencia pública: EPSS (FIRST) y catálogo KEV (CISA). Igual para todas las organizaciones.
        Schema::create('vuln_intel', function (Blueprint $table) {
            $table->string('cve', 30)->primary();
            $table->decimal('epss', 6, 5)->nullable();
            $table->decimal('percentile', 6, 5)->nullable();
            $table->date('epss_date')->nullable();
            $table->boolean('kev')->default(false);
            $table->date('kev_date')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        // Ajustes de toda la instalación (modo sin internet, estado de EPSS y KEV). Los cambia el superadministrador.
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->jsonb('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->nullable();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        foreach (['platform_settings', 'vuln_intel', 'finding_occurrences', 'findings', 'scan_artifacts', 'scan_jobs', 'scan_runners', 'ci_tokens', 'scan_profiles', 'sec_assets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
