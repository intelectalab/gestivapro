<?php

use App\Models\Organization;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S50 · Corrección asistida con IA (kit 1.9, COR-01 y COR-02; RN-234, DN-15).
 *  - ai_fix_requests: cada corrección pedida, de qué hallazgo u observación, quién la pidió, con qué IA, la rama y el PR que
 *    abrió, su estado (pedida, pr_abierto, fusionada, cerrada, fallida), los límites medidos y el motivo al cerrarla.
 *  - Permiso de proyecto ai_fix_request para el rol Líder (el Administrador ya los tiene todos).
 * La casilla «Permitir correcciones con IA» va en repositories.options (ai_fix); los límites, en org_settings clave ai_fix.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = ['ai_fix_request'];

    public function up(): void
    {
        Schema::create('ai_fix_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('repository_id')->nullable()->constrained('repositories')->nullOnDelete();
            $table->string('source_kind', 12); // hallazgo | observacion | verificacion
            $table->unsignedBigInteger('source_id');
            $table->foreignId('finding_id')->nullable()->constrained('findings')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('ai_security_providers')->nullOnDelete(); // vacío = el supervisor IA
            $table->string('ai_provider', 30)->nullable();
            $table->string('ai_model', 120)->nullable();
            $table->string('status', 14)->default('pedida'); // pedida | pr_abierto | fusionada | cerrada | fallida
            $table->string('title', 200)->nullable();
            $table->text('summary')->nullable();
            $table->text('risks')->nullable();
            $table->text('test_plan')->nullable();
            $table->json('files')->nullable();
            $table->unsignedInteger('lines_changed')->default(0);
            $table->string('branch', 120)->nullable();
            $table->unsignedInteger('pr_number')->nullable();
            $table->string('pr_url', 300)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->string('error', 500)->nullable();
            $table->string('close_reason', 1000)->nullable();
            $table->boolean('learned')->default(false);
            $table->foreignId('defect_pattern_id')->nullable()->constrained('defect_patterns')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'status', 'created_at']);
            $table->index(['source_kind', 'source_id']);
            $table->index(['repository_id', 'pr_number']);
        });
        Rls::enable('ai_fix_requests');

        app(OrgContext::class)->runAsSystem(function (): void {
            if (! Organization::query()->exists()) {
                return;
            }
            foreach (config('permissions.roles.project') as $key => [, , $permissions]) {
                $wanted = array_intersect(self::NEW_PERMISSIONS, $permissions === '*' ? array_keys(config('permissions.permissions.project')) : $permissions);
                foreach (Role::where('scope', 'project')->where('key', $key)->where('is_system', true)->get() as $role) {
                    foreach ($wanted as $permission) {
                        if (! RolePermission::where('role_id', $role->id)->where('permission', $permission)->exists()) {
                            RolePermission::forceCreate(['org_id' => $role->org_id, 'role_id' => $role->id, 'permission' => $permission]);
                        }
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_fix_requests');
        DB::table('role_permissions')->whereIn('permission', self::NEW_PERMISSIONS)->delete();
    }
};
