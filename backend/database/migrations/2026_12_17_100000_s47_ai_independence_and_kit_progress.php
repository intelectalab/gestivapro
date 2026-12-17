<?php

use App\Support\Ai\Independence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S47 · Junta de IA y avance del kit (kit 1.9, IAJ-01, KIT-04, KIT-05; RN-232, RN-233).
 *  - project_delivery_settings.generator_providers: proveedores con los que programa el equipo (lista). Se llena desde
 *    el texto libre de S30 (generator_ai, que se conserva) y lo que no se reconoce queda en generator_note para revisar.
 *  - repo_commits.ai_coauthors: IA que firma el commit como coautora (líneas Co-Authored-By).
 *  - ai_verification_items: revisión «De acuerdo»/«No de acuerdo» de la persona y la huella de los archivos con que
 *    se juzgó la historia (para reusar el veredicto si no cambiaron).
 *  - ai_verifications.kind admite «kit» (cabe en 10 caracteres) y el veredicto «sin_evidencia» (cabe en 14).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_delivery_settings', function (Blueprint $table) {
            $table->jsonb('generator_providers')->nullable();
            $table->string('generator_note', 120)->nullable();
        });
        Schema::table('repo_commits', function (Blueprint $table) {
            $table->jsonb('ai_coauthors')->nullable();
        });
        Schema::table('ai_verification_items', function (Blueprint $table) {
            $table->string('agreement', 12)->nullable(); // de_acuerdo | desacuerdo
            $table->string('agreement_note', 2000)->nullable();
            $table->foreignId('agreement_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('agreement_at')->nullable();
            $table->char('evidence_hash', 64)->nullable();
            $table->jsonb('evidence_files')->nullable(); // [{path, source}]
            $table->string('missing', 1000)->nullable();
            $table->boolean('reused')->default(false);
        });

        // El texto libre de S30 pasa a la lista (sin RLS en la migración: corre como dueño de la base).
        foreach (DB::table('project_delivery_settings')->whereNotNull('generator_ai')->where('generator_ai', '!=', '')->get(['id', 'generator_ai']) as $row) {
            $parsed = Independence::fromText($row->generator_ai);
            DB::table('project_delivery_settings')->where('id', $row->id)->update([
                'generator_providers' => json_encode($parsed['providers']),
                'generator_note' => $parsed['unknown'] !== '' ? mb_substr($row->generator_ai, 0, 120) : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_verification_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('agreement_by'));
        Schema::table('ai_verification_items', fn (Blueprint $table) => $table->dropColumn(['agreement', 'agreement_note', 'agreement_at', 'evidence_hash', 'evidence_files', 'missing', 'reused']));
        Schema::table('repo_commits', fn (Blueprint $table) => $table->dropColumn('ai_coauthors'));
        Schema::table('project_delivery_settings', fn (Blueprint $table) => $table->dropColumn(['generator_providers', 'generator_note']));
    }
};
