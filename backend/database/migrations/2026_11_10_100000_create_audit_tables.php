<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S11 · Auditorías: catálogo de normas y controles (las de fábrica son de todos, org_id nulo; las
 * propias, de cada organización), la auditoría con su alcance, la evaluación de cada control, los
 * hallazgos que entran al informe (incluido el pentest manual), los comentarios con el cliente y los
 * informes emitidos, que no se cambian ni se borran (una corrección es una versión nueva).
 */
return new class extends Migration
{
    private const TABLES = ['audits', 'audit_standard_scopes', 'audit_results', 'audit_findings', 'audit_comments', 'audit_reports'];

    public function up(): void
    {
        Schema::create('audit_standards', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->nullable()->constrained('organizations')->cascadeOnDelete(); // nulo = de fábrica
            $table->string('code', 20);
            $table->string('name', 255);
            $table->string('version', 30)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->string('attribution', 500)->nullable(); // licencia del texto de los controles, si la tiene
            $table->string('dimension', 15)->default('seguridad'); // seguridad | calidad | dependencias | procesos | cumplimiento
            $table->boolean('has_levels')->default(false); // ASVS: nivel 1, 2 o 3
            $table->timestamps();
        });

        Schema::create('audit_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('standard_id')->constrained('audit_standards')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('chapter', 150)->nullable();
            $table->text('title');
            $table->unsignedTinyInteger('level')->nullable(); // nivel mínimo en que se exige (ASVS)
            $table->string('dimension', 15)->nullable(); // si es distinta de la de la norma
            $table->unsignedInteger('sort')->default(0);
            $table->unique(['standard_id', 'code']);
        });

        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('code', 20); // AUD-2026-008
            $table->string('title', 200);
            $table->string('client_name', 200);
            $table->string('provider_name', 200)->nullable();
            $table->foreignId('auditor_id')->constrained('users');
            $table->foreignId('reviewer_id')->constrained('users');
            $table->string('status', 15)->default('planificada'); // planificada | en_ejecucion | en_revision | emitida | revocada
            $table->json('asset_ids')->nullable();
            $table->foreignId('version_id')->nullable()->constrained('versions')->nullOnDelete();
            $table->text('scope')->nullable();
            $table->text('out_of_scope')->nullable();
            $table->boolean('visible_to_client')->default(false);
            $table->text('summary')->nullable(); // resumen ejecutivo
            $table->text('review_note')->nullable(); // lo que pidió corregir el revisor
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['org_id', 'code']);
            $table->index(['project_id', 'status']);
        });

        Schema::create('audit_standard_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('standard_id')->constrained('audit_standards')->cascadeOnDelete();
            $table->unsignedTinyInteger('level')->nullable();
            $table->unique(['audit_id', 'standard_id']);
        });

        Schema::create('audit_results', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('control_id')->constrained('audit_controls')->cascadeOnDelete();
            $table->string('result', 10); // cumple | parcial | no_cumple | no_aplica
            $table->text('evidence')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('evaluated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('evaluated_at');
            $table->unique(['audit_id', 'control_id']);
        });

        Schema::create('audit_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
            $table->boolean('included')->default(true);
            $table->boolean('pentest')->default(false); // cargado a mano por el auditor
            $table->string('retest', 12)->nullable(); // no_iniciado | pendiente | corregido | no_corregido
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['audit_id', 'finding_id']);
        });

        Schema::create('audit_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 150);
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['audit_id', 'id']);
        });

        Schema::create('audit_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('audits')->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('token', 64)->unique(); // enlace del QR
            $table->string('sha256', 64);
            $table->string('path', 255); // fuera de public
            $table->json('snapshot'); // lo que muestra la página pública y el portal
            $table->string('score_label', 30);
            $table->decimal('score', 5, 1);
            $table->string('verdict', 20); // aprobado | observaciones | no_aprobado
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issued_by_name', 150);
            $table->timestamp('issued_at');
            $table->date('valid_until');
            $table->string('status', 12)->default('vigente'); // vigente | reemplazado | revocado
            $table->timestamp('revoked_at')->nullable();
            $table->text('revoke_reason')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['audit_id', 'version']);
        });

        Rls::enableShared('audit_standards');
        Rls::enableShared('audit_controls');
        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // S11-4: el informe emitido no se borra ni se cambia; solo pasa a reemplazado o revocado.
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_reports_locked() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Un informe de auditoría emitido no se borra';
                    END IF;
                    IF (NEW.org_id, NEW.audit_id, NEW.version, NEW.token, NEW.sha256, NEW.path, NEW.snapshot::text, NEW.score, NEW.verdict, NEW.issued_by_name, NEW.issued_at, NEW.valid_until)
                       IS DISTINCT FROM
                       (OLD.org_id, OLD.audit_id, OLD.version, OLD.token, OLD.sha256, OLD.path, OLD.snapshot::text, OLD.score, OLD.verdict, OLD.issued_by_name, OLD.issued_at, OLD.valid_until) THEN
                        RAISE EXCEPTION 'Un informe de auditoría emitido no se cambia: una corrección es una versión nueva';
                    END IF;
                    IF OLD.status = 'revocado' AND NEW.status <> 'revocado' THEN
                        RAISE EXCEPTION 'Un informe revocado no vuelve a estar vigente';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);
            DB::statement('CREATE TRIGGER audit_reports_no_change BEFORE UPDATE OR DELETE ON audit_reports FOR EACH ROW EXECUTE FUNCTION audit_reports_locked()');
            DB::statement('CREATE UNIQUE INDEX audit_standards_code_global ON audit_standards (code) WHERE org_id IS NULL');
            DB::statement('CREATE UNIQUE INDEX audit_standards_code_org ON audit_standards (org_id, code) WHERE org_id IS NOT NULL');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS audit_reports_no_change ON audit_reports');
            DB::statement('DROP FUNCTION IF EXISTS audit_reports_locked()');
        }
        foreach (['audit_reports', 'audit_comments', 'audit_findings', 'audit_results', 'audit_standard_scopes', 'audits', 'audit_controls', 'audit_standards'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
