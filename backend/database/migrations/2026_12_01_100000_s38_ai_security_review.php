<?php

use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S38 (corrección del 01/12/2026) · Revisión de hallazgos con IA y verificación cruzada.
 *  - ai_verification_findings: a qué hallazgo se refiere la observación (modo «hallazgos»), qué dijo la IA de él,
 *    la segunda opinión del revisor y el consenso. Nada de esto cambia el hallazgo: lo decide una persona.
 *  - ai_security_providers queda sin uso (S38-1): se vacía, porque la primera versión copió ahí claves de API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_verification_findings', function (Blueprint $table) {
            $table->foreignId('finding_id')->nullable()->constrained('findings')->nullOnDelete();
            $table->string('ai_verdict', 14)->nullable(); // real | falso_positivo | dudoso
            $table->jsonb('second_opinion')->nullable(); // {provider, model, verdict: confirma|rechaza, evidence}
            $table->string('consensus', 12)->nullable(); // confirmada | rechazada | sin_revisar
        });

        if (Schema::hasTable('ai_security_providers')) {
            app(OrgContext::class)->runAsSystem(fn () => DB::table('ai_security_providers')->delete());
        }
    }

    public function down(): void
    {
        Schema::table('ai_verification_findings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finding_id');
            $table->dropColumn(['ai_verdict', 'second_opinion', 'consensus']);
        });
    }
};
