<?php

use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S29 · Entregas II y pruebas (kit 1.8: ENT-03, PRU-01, PRU-02, ENT-04).
 *  - delivery_approvals: aprobación independiente atada al commit (un commit nuevo la anula).
 *  - gate_exceptions: excepción de un control de una entrega o de una versión (30 a 90 días).
 *  - acceptance_criteria: cada criterio de aceptación con su propio número (S29-1); se migran los de las incidencias.
 *  - test_cases, test_runs y test_results: casos de prueba, resultados JUnit del CI y ejecuciones manuales con evidencia.
 *  - memberships.github_verified_at: cuenta de GitHub confirmada por el administrador (S28-4).
 */
return new class extends Migration
{
    private const TABLES = ['delivery_approvals', 'gate_exceptions', 'acceptance_criteria', 'test_cases', 'test_runs', 'test_results'];

    public function up(): void
    {
        Schema::create('delivery_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->char('head_sha', 40);
            $table->foreignId('user_id')->constrained('users');
            $table->string('decision', 10); // aprobado | rechazado
            $table->string('reason', 2000)->nullable();
            $table->jsonb('evidence')->nullable(); // controles y huellas del commit al aprobar
            $table->char('evidence_hash', 64)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 30)->nullable(); // commit_nuevo
            $table->timestamp('created_at')->useCurrent();
            $table->index(['delivery_id', 'head_sha']);
        });

        Schema::create('gate_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->cascadeOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('versions')->cascadeOnDelete();
            $table->string('control', 30);
            $table->string('reason', 2000);
            $table->foreignId('owner_id')->constrained('users'); // responsable de la corrección
            $table->string('residual_risk', 10); // bajo | medio | alto
            $table->date('expires_on');
            $table->string('status', 10)->default('vigente'); // vigente | vencida | revocada
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete(); // seguimiento al vencer
            $table->timestamps();
            $table->index(['delivery_id', 'control', 'status']);
        });

        Schema::create('acceptance_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('text', 1000);
            $table->boolean('done')->default(false);
            $table->string('manual_note', 2000)->nullable(); // justificación de verificación manual (quién, cómo, evidencia)
            $table->foreignId('manual_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manual_at')->nullable();
            $table->timestamps();
            $table->index(['issue_id', 'position']);
        });

        Schema::create('test_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('criterion_id')->nullable()->constrained('acceptance_criteria')->nullOnDelete();
            $table->string('title', 255);
            $table->string('kind', 10); // automatica | manual
            $table->string('match_name', 500)->nullable(); // clase::nombre en JUnit
            $table->text('steps')->nullable();
            $table->text('expected')->nullable();
            $table->string('status', 10)->default('aprobado'); // borrador | aprobado
            $table->string('origin', 10)->default('manual'); // manual | ia
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'match_name']);
        });

        Schema::create('test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();
            $table->char('commit_sha', 40)->nullable();
            $table->char('tested_sha', 40)->nullable();
            $table->string('suite', 120)->nullable();
            $table->string('environment', 60)->nullable();
            $table->string('source', 10); // ci | manual
            $table->jsonb('totals')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['project_id', 'commit_sha']);
        });

        Schema::create('test_results', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('test_runs')->cascadeOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('test_cases')->nullOnDelete();
            $table->string('name', 500);
            $table->string('status', 10); // pass | fail | error | skipped
            $table->string('classification', 10)->nullable(); // producto | entorno | inestable
            $table->foreignId('classified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('retried_pass')->default(false);
            $table->string('message', 2000)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->char('evidence_sha256', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['run_id', 'name']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->timestamp('github_verified_at')->nullable();
            $table->foreignId('github_verified_by')->nullable()->constrained('users')->nullOnDelete();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        // S29-1: cada criterio de las incidencias pasa a tener su número (la lista con casillas sigue igual).
        app(OrgContext::class)->runAsSystem(function (): void {
            DB::table('issues')->whereNotNull('acceptance_criteria')->orderBy('id')->chunkById(200, function ($issues): void {
                foreach ($issues as $issue) {
                    $items = json_decode((string) $issue->acceptance_criteria, true);
                    if (! is_array($items)) {
                        continue;
                    }
                    $changed = false;
                    foreach ($items as $i => $item) {
                        if (! is_array($item) || trim((string) ($item['text'] ?? '')) === '' || ! empty($item['cid'])) {
                            continue;
                        }
                        $items[$i]['cid'] = DB::table('acceptance_criteria')->insertGetId(['org_id' => $issue->org_id, 'issue_id' => $issue->id, 'position' => $i, 'text' => mb_substr((string) $item['text'], 0, 1000), 'done' => (bool) ($item['done'] ?? false), 'created_at' => now(), 'updated_at' => now()]);
                        $changed = true;
                    }
                    if ($changed) {
                        DB::table('issues')->where('id', $issue->id)->update(['acceptance_criteria' => json_encode($items, JSON_UNESCAPED_UNICODE)]);
                    }
                }
            });
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('github_verified_by');
            $table->dropColumn('github_verified_at');
        });
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
