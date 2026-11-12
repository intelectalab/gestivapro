<?php

use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S34b · Errores recurrentes y arquitectura (kit 1.8, LEC-01 a LEC-03 y ARQ-01; RN-169, RN-210, RN-211).
 *  - defect_patterns y defect_occurrences: biblioteca de defectos de la organización y cada reincidencia.
 *  - org_rules: reglas Opengrep propias con casos positivos y negativos; el runner las prueba antes de activarlas.
 *  - sensitive_paths y design_reviews: rutas que exigen revisión de diseño cuando un PR las toca.
 *  - api_contract_checks: resultado de oasdiff (cambios incompatibles del OpenAPI) que envía el CI.
 *  - Permisos nuevos: ai_appsec (S34) y defect_manage.
 */
return new class extends Migration
{
    private const TABLES = ['defect_patterns', 'defect_occurrences', 'org_rules', 'sensitive_paths', 'design_reviews', 'api_contract_checks'];

    private const NEW_PERMISSIONS = ['ai_appsec', 'defect_manage'];

    public function up(): void
    {
        Schema::create('defect_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('root_cause');
            $table->text('pattern');
            $table->string('technology', 60)->nullable();
            $table->string('impact', 8)->default('media'); // critica | alta | media | baja
            $table->text('fix')->nullable();
            $table->text('regression_test')->nullable();
            $table->text('lesson')->nullable();
            $table->string('source_kind', 12); // hallazgo | defecto | supervisor | manual
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('source_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('status', 10)->default('borrador'); // borrador | curada
            $table->foreignId('curated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('curated_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('defect_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('pattern_id')->constrained('defect_patterns')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('finding_id')->nullable();
            $table->unsignedBigInteger('issue_id')->nullable();
            $table->unsignedBigInteger('delivery_id')->nullable();
            $table->string('technology', 60)->nullable();
            $table->timestamp('detected_at')->useCurrent();
            $table->unique(['pattern_id', 'finding_id']);
            $table->index(['org_id', 'detected_at']);
        });

        Schema::create('org_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('pattern_id')->nullable()->constrained('defect_patterns')->nullOnDelete();
            $table->string('engine', 12)->default('opengrep');
            $table->string('rule_id', 120); // gp-org-<n>
            $table->unsignedInteger('version')->default(1);
            $table->string('language', 30);
            $table->text('body'); // YAML de la regla
            $table->jsonb('positive_cases');
            $table->jsonb('negative_cases');
            $table->string('test_status', 12)->default('sin_probar'); // sin_probar | en_prueba | ok | falla
            $table->text('test_detail')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->string('status', 10)->default('borrador'); // borrador | activa | retirada
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'rule_id', 'version']);
        });

        Schema::create('sensitive_paths', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('path_glob', 255);
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('design_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->text('threats');
            $table->text('data');
            $table->text('permissions');
            $table->text('migration');
            $table->text('rollback');
            $table->string('status', 10)->default('pendiente'); // pendiente | aprobada | rechazada
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_contract_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('commit_sha', 40);
            $table->unsignedInteger('pr_number')->nullable();
            $table->unsignedInteger('breaking')->default(0);
            $table->jsonb('changes'); // [{id, text, level, operation, path}]
            $table->unsignedBigInteger('ci_token_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['project_id', 'commit_sha']);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        app(OrgContext::class)->runAsSystem(function (): void {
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
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
