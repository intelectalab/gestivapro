<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S46 · Kits de uso interno (kit 1.9, KIT-01 a KIT-03; RN-230, RN-231).
 *  - issues.kit_code: código de la historia del kit (ENT-01), único por proyecto cuando existe.
 *  - issues.kit_status (vigente | retirada) y kit_needs_review: historias que ya no vienen y las terminadas cuyos
 *    criterios cambiaron. Nada se borra.
 *  - acceptance_criteria.retired_at: un criterio que ya no viene pero tiene casos de prueba se retira, no se borra.
 *  - kit_imports: cada importación con su archivo, sha256, versión del kit, conteos e informe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->string('kit_code', 40)->nullable();
            $table->string('kit_status', 10)->nullable(); // vigente | retirada
            $table->boolean('kit_needs_review')->default(false);
        });
        DB::statement('CREATE UNIQUE INDEX issues_project_kit_code_unique ON issues (project_id, kit_code) WHERE kit_code IS NOT NULL');

        Schema::table('acceptance_criteria', function (Blueprint $table) {
            $table->timestamp('retired_at')->nullable();
        });

        Schema::create('kit_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_name', 200);
            $table->char('sha256', 64);
            $table->string('kit_version', 40);
            $table->jsonb('counts'); // {epicas, historias, creadas, actualizadas, sin_cambios, retiradas, criterios, dependencias}
            $table->jsonb('report')->nullable(); // [{code, action, changes}]
            $table->timestamp('created_at')->useCurrent();
            $table->index(['project_id', 'created_at']);
        });
        Rls::enable('kit_imports');
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_imports');
        Schema::table('acceptance_criteria', fn (Blueprint $table) => $table->dropColumn('retired_at'));
        DB::statement('DROP INDEX IF EXISTS issues_project_kit_code_unique');
        Schema::table('issues', fn (Blueprint $table) => $table->dropColumn(['kit_code', 'kit_status', 'kit_needs_review']));
    }
};
