<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S3 · Código y ciclo de vida: repositorio de GitHub y lo que se lee de él (commits, PR, CI, releases),
 * vínculos con incidencias, versiones, entornos y despliegues (firmados), fases y puertas, requisitos
 * y webhooks de salida. Todas las tablas llevan org_id con seguridad por filas.
 * Del código solo se guardan datos (título, autor, fecha, tamaño, resultado), nunca el código.
 */
return new class extends Migration
{
    private const TABLES = ['repositories', 'repo_commits', 'repo_pull_requests', 'ci_runs', 'versions', 'repo_releases', 'issue_code_links', 'environments', 'deployments', 'lifecycle_phases', 'lifecycle_gates', 'issue_requirements', 'webhooks'];

    public function up(): void
    {
        Schema::create('repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->unique()->constrained('projects')->cascadeOnDelete();
            $table->string('provider', 10)->default('github');
            $table->string('owner', 100);
            $table->string('name', 100);
            $table->string('default_branch', 120)->default('main');
            $table->text('token_encrypted')->nullable();
            $table->string('token_hint', 8)->nullable(); // últimos 4 caracteres, para reconocerlo
            $table->boolean('token_can_write')->default(false);
            $table->string('hook_token', 64)->unique(); // parte pública de la dirección del webhook entrante
            $table->text('hook_secret_encrypted')->nullable();
            $table->jsonb('options')->nullable(); // {branch_state_id, pr_open_state_id, pr_merged_state_id}
            $table->unsignedSmallInteger('large_pr_lines')->default(400);
            $table->boolean('sync_enabled')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_error', 255)->nullable();
            $table->timestamp('last_hook_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('repo_commits', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained('repositories')->cascadeOnDelete();
            $table->string('sha', 40);
            $table->string('message', 255);
            $table->string('author_name', 120)->nullable();
            $table->string('author_login', 100)->nullable();
            $table->timestamp('committed_at');
            $table->string('url', 255)->nullable();
            $table->unique(['repository_id', 'sha']);
            $table->index(['repository_id', 'committed_at']);
        });

        Schema::create('repo_pull_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained('repositories')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('title', 255);
            $table->string('author_login', 100)->nullable();
            $table->string('author_name', 120)->nullable();
            $table->string('state', 10); // abierto | fusionado | cerrado
            $table->string('head_branch', 255)->nullable();
            $table->string('head_sha', 40)->nullable();
            $table->unsignedInteger('additions')->default(0);
            $table->unsignedInteger('deletions')->default(0);
            $table->string('review_state', 12)->default('sin_revision'); // sin_revision | pendiente | aprobada | cambios
            $table->jsonb('reviews')->nullable(); // [{login, state, at}]
            $table->string('url', 255)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('remote_updated_at')->nullable();
            $table->unique(['repository_id', 'number']);
        });

        Schema::create('ci_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained('repositories')->cascadeOnDelete();
            $table->unsignedBigInteger('external_id');
            $table->unsignedInteger('number');
            $table->string('name', 150)->nullable();
            $table->string('branch', 255)->nullable();
            $table->string('head_sha', 40)->nullable();
            $table->string('result', 12); // en_curso | correcto | falla | cancelado
            $table->string('summary', 150)->nullable();
            $table->jsonb('steps')->nullable(); // nombres de los trabajos
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('url', 255)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->unique(['repository_id', 'external_id']);
            $table->index(['repository_id', 'started_at']);
        });

        Schema::create('versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('description', 500)->nullable();
            $table->date('release_on')->nullable();
            $table->string('status', 12)->default('planificada'); // planificada | en_curso | liberada | cancelada
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'name']);
        });

        Schema::table('issues', function (Blueprint $table) {
            $table->foreignId('version_id')->nullable()->constrained('versions')->nullOnDelete();
        });

        Schema::create('repo_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained('repositories')->cascadeOnDelete();
            $table->unsignedBigInteger('external_id')->nullable();
            $table->string('tag', 100);
            $table->string('name', 150)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('url', 255)->nullable();
            $table->foreignId('version_id')->nullable()->constrained('versions')->nullOnDelete();
            $table->boolean('version_manual')->default(false); // la versión la eligió una persona: la sincronización no la cambia
            $table->unique(['repository_id', 'tag']);
        });

        // Commits y PR que mencionan la clave de una incidencia (PCL-87) en la rama, el mensaje o el título.
        Schema::create('issue_code_links', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('commit_id')->nullable()->constrained('repo_commits')->cascadeOnDelete();
            $table->foreignId('pull_request_id')->nullable()->constrained('repo_pull_requests')->cascadeOnDelete();
            $table->unique(['issue_id', 'commit_id']);
            $table->unique(['issue_id', 'pull_request_id']);
        });

        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('kind', 12)->default('otro'); // desarrollo | staging | produccion | otro
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['project_id', 'name']);
        });

        // Lo que se instaló en cada entorno. Sello de Software registra; no despliega.
        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained('environments')->restrictOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('versions')->nullOnDelete();
            $table->string('version_label', 60);
            $table->string('commit_sha', 40)->nullable();
            $table->string('artifact_sha256', 64)->nullable();
            $table->string('source', 10)->default('manual'); // manual | github | ci
            $table->string('external_id', 60)->nullable();
            $table->string('status', 10)->default('correcto'); // correcto | fallido | revertido
            $table->string('notes', 500)->nullable();
            $table->boolean('mfa_confirmed')->default(false);
            $table->foreignId('deployed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deployed_by_name', 120)->nullable();
            $table->timestamp('deployed_at');
            $table->string('signature', 64)->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'source', 'external_id']);
            $table->index(['environment_id', 'deployed_at']);
        });

        Schema::create('lifecycle_phases', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('status', 10)->default('pendiente'); // pendiente | en_curso | aprobada
            $table->timestamp('started_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('forced')->default(false);
            $table->timestamps();
        });

        Schema::create('lifecycle_gates', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('phase_id')->constrained('lifecycle_phases')->cascadeOnDelete();
            $table->string('kind', 10); // manual | auto | security
            $table->string('check_key', 30)->nullable();
            $table->string('name', 120);
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('lifecycle_block')->default(true); // bloquear el avance si una puerta falla
        });

        // «Cubre el requisito»: una incidencia puede cubrir varios requisitos (incidencias de tipo Requisito).
        Schema::create('issue_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('requirement_id')->constrained('issues')->cascadeOnDelete();
            $table->unique(['issue_id', 'requirement_id']);
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('url', 500);
            $table->string('format', 10)->default('generico'); // generico | slack
            $table->text('secret_encrypted');
            $table->jsonb('events');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Un despliegue registrado no se borra ni se cambia lo firmado; solo su estado (fallido o revertido).
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION deployments_signed_fields() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Un despliegue registrado no se borra';
                    END IF;
                    IF (NEW.org_id, NEW.project_id, NEW.environment_id, NEW.version_label, NEW.commit_sha, NEW.artifact_sha256, NEW.source, NEW.deployed_by, NEW.deployed_at, NEW.mfa_confirmed, NEW.signature)
                       IS DISTINCT FROM
                       (OLD.org_id, OLD.project_id, OLD.environment_id, OLD.version_label, OLD.commit_sha, OLD.artifact_sha256, OLD.source, OLD.deployed_by, OLD.deployed_at, OLD.mfa_confirmed, OLD.signature) THEN
                        RAISE EXCEPTION 'Lo firmado de un despliegue no se modifica';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
            SQL);
            DB::statement('CREATE TRIGGER deployments_no_change BEFORE UPDATE OR DELETE ON deployments FOR EACH ROW EXECUTE FUNCTION deployments_signed_fields()');
        }
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('lifecycle_block'));
        Schema::table('issues', fn (Blueprint $table) => $table->dropConstrainedForeignId('version_id'));
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS deployments_signed_fields()');
        }
    }
};
