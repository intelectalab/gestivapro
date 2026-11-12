<?php

use App\Models\Organization;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S28 · Entregas I (kit 1.8: ENT-01, ENT-02).
 *  - deliveries: el expediente de un pull request (o de un commit de rama sin PR), con su commit cabeza.
 *  - delivery_commits: cada commit que recibió (historial: nunca se borra).
 *  - delivery_tasks: incidencias que cierra el expediente.
 *  - delivery_controls: resultado de cada control para cada commit.
 *  - project_delivery_settings: compuerta encendida o no y nivel de riesgo del proyecto.
 *  - delivery_gate_profiles: controles obligatorios por nivel (de la organización).
 * También los permisos y roles nuevos (Director técnico y Seguridad) para las organizaciones que ya existen.
 */
return new class extends Migration
{
    private const NEW_PERMISSIONS = ['delivery_lead_all', 'delivery_policy', 'delivery_approve', 'delivery_exception', 'delivery_exception_critical', 'test_manage', 'ai_supervisor', 'pentest_prep'];

    private const TABLES = ['deliveries', 'delivery_commits', 'delivery_tasks', 'delivery_controls', 'project_delivery_settings', 'delivery_gate_profiles'];

    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->string('delivery_key', 200); // pr:<activo>:<n> o sha:<activo>:<rama>:<commit>
            $table->unsignedInteger('pr_number')->nullable();
            $table->string('title', 255)->nullable();
            $table->string('source_branch', 250)->nullable();
            $table->string('target_branch', 250)->nullable();
            $table->char('head_sha', 40)->nullable();
            $table->char('tested_sha', 40)->nullable();
            $table->jsonb('author_logins')->nullable();
            $table->string('state', 20)->default('abierto');
            $table->string('state_before_block', 20)->nullable();
            $table->string('block_reason', 500)->nullable();
            $table->string('gate', 10)->default('pending'); // pass | fail | pending (para el commit vigente)
            $table->boolean('merged_without_approval')->default(false);
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamps();
            $table->unique(['org_id', 'delivery_key']);
            $table->index(['project_id', 'state']);
        });

        Schema::create('delivery_commits', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->char('head_sha', 40);
            $table->char('tested_sha', 40)->nullable();
            $table->string('source', 20); // escaneo | pruebas | github
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['delivery_id', 'head_sha']);
        });

        Schema::create('delivery_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->string('linked_by', 10)->default('auto'); // auto | manual
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['delivery_id', 'issue_id']);
        });

        Schema::create('delivery_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->char('head_sha', 40);
            $table->string('control', 30);
            $table->string('result', 10); // pass | fail | pending | cancelled | skipped | na | exception
            $table->string('detail', 500)->nullable();
            $table->jsonb('evidence')->nullable();
            $table->boolean('manual')->default(false);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 1000)->nullable();
            $table->timestamps();
            $table->unique(['delivery_id', 'head_sha', 'control']);
        });

        Schema::create('project_delivery_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->unique()->constrained('projects')->cascadeOnDelete();
            $table->boolean('gate_enabled')->default(false);
            $table->string('risk_level', 10)->default('medio'); // bajo | medio | alto | critico
            $table->jsonb('sensitive_paths')->nullable(); // S34 (ARQ-01)
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('delivery_gate_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('risk_level', 10);
            $table->string('control', 30);
            $table->boolean('required');
            $table->timestamps();
            $table->unique(['org_id', 'risk_level', 'control']);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        // Permisos y roles nuevos para las organizaciones que ya existen.
        $context = app(OrgContext::class);
        $context->runAsSystem(function (): void {
            foreach (Organization::all() as $org) {
                app(ProvisionOrganization::class)->syncFactoryData($org); // crea Director técnico y Seguridad
            }
            foreach (['org', 'project'] as $scope) {
                foreach (config("permissions.roles.$scope") as $key => [, , $permissions]) {
                    // Solo los permisos nuevos de S28: no se toca lo que cada organización ya quitó o agregó.
                    $wanted = array_intersect(self::NEW_PERMISSIONS, $permissions === '*' ? array_keys(config("permissions.permissions.$scope")) : $permissions);
                    foreach (Role::where('scope', $scope)->where('key', $key)->where('is_system', true)->get() as $role) {
                        foreach ($wanted as $permission) {
                            if (! RolePermission::where('role_id', $role->id)->where('permission', $permission)->exists()) {
                                RolePermission::forceCreate(['org_id' => $role->org_id, 'role_id' => $role->id, 'permission' => $permission]);
                            }
                        }
                    }
                }
            }
        });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('role_permissions')->whereIn('permission', self::NEW_PERMISSIONS)->delete();
    }
};
