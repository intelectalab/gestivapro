<?php

use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S30 · Supervisor IA (kit 1.8: SUP-01, SUP-02, SUP-03, PRU-03, PRU-04).
 *  - ai_providers: proveedor de IA de la organización por uso (asistente, supervisor, pruebas). El del asistente
 *    se migra desde el ajuste «ai» sin pedir la clave otra vez (S30-4).
 *  - ai_evaluations: cada llamada (proveedor, modelo, huella de las instrucciones, commit, tokens y duración).
 *    Entradas y salidas se borran a los 90 días; el registro queda.
 *  - ai_observations: lo que observa el supervisor en un PR, por verificar por una persona.
 *  - test_impact_map: rutas → módulo → suites, para saber qué suites tocan los archivos de un PR.
 *  - deliveries.changed_files y project_delivery_settings.generator_ai / base_suite.
 */
return new class extends Migration
{
    private const TABLES = ['ai_providers', 'ai_evaluations', 'ai_observations', 'test_impact_map'];

    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('usage', 12); // asistente | supervisor | pruebas
            $table->boolean('enabled')->default(false);
            $table->string('provider', 12)->nullable(); // anthropic | openai | google | compatible
            $table->string('model', 100)->nullable();
            $table->string('base_url', 255)->nullable();
            $table->boolean('is_local')->default(false); // modelo propio en la red del cliente (instalación dedicada)
            $table->text('api_key_encrypted')->nullable();
            $table->unsignedInteger('daily_limit')->default(200); // consultas por día (el asistente)
            $table->string('retention_note', 255)->nullable(); // retención declarada por el proveedor
            $table->timestamp('policy_accepted_at')->nullable(); // política de datos aceptada por un administrador
            $table->foreignId('policy_accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'usage']);
        });

        Schema::create('ai_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->cascadeOnDelete();
            $table->string('usage', 12);
            $table->string('provider', 12);
            $table->string('model', 100);
            $table->char('prompt_hash', 64)->nullable();
            $table->char('head_sha', 40)->nullable();
            $table->boolean('independent')->default(true);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status', 10); // ok | error | descartada
            $table->text('input')->nullable();
            $table->jsonb('output')->nullable();
            $table->string('error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('purged_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['org_id', 'created_at']);
            $table->index(['delivery_id', 'head_sha']);
        });

        Schema::create('ai_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('evaluation_id')->constrained('ai_evaluations')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->char('head_sha', 40);
            $table->string('kind', 10); // sospecha | mejora
            $table->string('severity', 8); // critica | alta | media | baja
            $table->string('certainty', 6); // alta | media | baja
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
            $table->index(['delivery_id', 'head_sha', 'status']);
        });

        Schema::create('test_impact_map', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('path_glob', 255);
            $table->string('module', 120);
            $table->jsonb('suites');
            $table->timestamps();
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->jsonb('changed_files')->nullable();
        });
        Schema::table('project_delivery_settings', function (Blueprint $table) {
            $table->string('generator_ai', 120)->nullable(); // con qué IA se programa (independencia del supervisor)
            $table->string('base_suite', 120)->nullable(); // suite que siempre debe correr (PRU-04)
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        // S30-4: el asistente que ya existía pasa a ai_providers, con su misma clave cifrada.
        app(OrgContext::class)->runAsSystem(function (): void {
            foreach (DB::table('org_settings')->where('key', 'ai')->get() as $row) {
                $cfg = json_decode((string) $row->value, true) ?: [];
                DB::table('ai_providers')->insert([
                    'org_id' => $row->org_id, 'usage' => 'asistente', 'enabled' => (bool) ($cfg['enabled'] ?? false), 'provider' => $cfg['provider'] ?? null,
                    'model' => $cfg['model'] ?? null, 'base_url' => $cfg['base_url'] ?? null, 'api_key_encrypted' => $cfg['api_key_encrypted'] ?? null,
                    'daily_limit' => (int) ($cfg['daily_limit'] ?? 200), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('project_delivery_settings', function (Blueprint $table) {
            $table->dropColumn(['generator_ai', 'base_suite']);
        });
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('changed_files');
        });
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
