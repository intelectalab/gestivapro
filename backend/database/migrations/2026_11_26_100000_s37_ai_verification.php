<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S37 · Verificación con IA (D-37-1 a D-37-9).
 *  - ai_verifications: cada corrida, «avance» (B: ¿lo terminado está en el código?) o «completa» (A: revisión del
 *    repositorio por partes con el runner de código). Guarda el alcance, la estimación, el avance y el resultado.
 *  - ai_verification_items: B, un veredicto por incidencia (y sus criterios); A, la cobertura de cada requisito.
 *  - ai_verification_findings: A, las observaciones de seguridad y calidad (se confirman, descartan o convierten).
 * Solo agrega (regla S35-4).
 */
return new class extends Migration
{
    private const TABLES = ['ai_verifications', 'ai_verification_items', 'ai_verification_findings'];

    public function up(): void
    {
        Schema::create('ai_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('kind', 10); // avance | completa
            $table->string('status', 12)->default('en_cola'); // en_cola | corriendo | terminado | fallo | cancelado
            $table->jsonb('scope')->nullable(); // avance: version_id o sprint_id; completa: asset_id y carpetas
            $table->foreignId('scan_job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->unsignedInteger('estimate_tokens')->default(0);
            $table->decimal('estimate_usd', 10, 2)->nullable();
            $table->unsignedInteger('parts_total')->default(0);
            $table->unsignedInteger('parts_done')->default(0);
            $table->unsignedInteger('tokens_used')->default(0);
            $table->jsonb('parts_received')->nullable(); // A: números de parte ya recibidos (una parte no se cobra dos veces)
            $table->boolean('runner_done')->default(false); // A: el runner avisó que terminó de entregar
            $table->char('commit_sha', 40)->nullable();
            $table->jsonb('summary')->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'kind', 'created_at']);
        });

        Schema::create('ai_verification_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('verification_id')->constrained('ai_verifications')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->string('verdict', 14)->default('pendiente'); // pendiente | cumple | parcial | no_visto | sin_codigo | error | cubierto | no_encontrado
            $table->jsonb('criteria')->nullable(); // [{id, text, met, evidence, file, line}]
            $table->text('note')->nullable();
            $table->string('review', 10)->default('pendiente'); // pendiente | revisado | reabierta
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['verification_id', 'issue_id']);
        });

        Schema::create('ai_verification_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('verification_id')->constrained('ai_verifications')->cascadeOnDelete();
            $table->unsignedInteger('part')->default(0);
            $table->string('kind', 10); // sospecha | mejora
            $table->string('severity', 8);
            $table->string('certainty', 6);
            $table->string('requirement', 500)->nullable();
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->text('evidence')->nullable();
            $table->text('reproduction')->nullable();
            $table->text('suggested_test')->nullable();
            $table->string('status', 14)->default('por_verificar'); // por_verificar | confirmada | descartada
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note', 2000)->nullable();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('test_cases')->nullOnDelete();
            $table->timestamps();
            $table->index(['verification_id', 'status']);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
