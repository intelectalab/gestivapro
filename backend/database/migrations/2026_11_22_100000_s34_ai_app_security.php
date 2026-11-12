<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S34 · Seguridad de aplicaciones con IA de los clientes (kit 1.8, IAS-01 a IAS-04; RN-200 a RN-203).
 *  - ai_profiles: componentes de IA del sitio o API (proveedores, RAG, herramientas, memoria, datos personales), cómo
 *    se le habla (ruta, cuerpo y dónde viene la respuesta), el usuario de prueba B, el canario y las frases trampa.
 *  - ai_datasets: conjuntos de casos versionados (la semilla es resources/ai/ai_test_cases_base.json).
 *  - ai_test_runs: cada ejecución con versión del modelo, de las instrucciones y del conjunto, su porcentaje y si es
 *    una regresión.
 */
return new class extends Migration
{
    private const TABLES = ['ai_profiles', 'ai_datasets', 'ai_test_runs'];

    public function up(): void
    {
        Schema::create('ai_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->unique()->constrained('sec_assets')->cascadeOnDelete();
            $table->jsonb('providers'); // [{proveedor, modelo}]
            $table->jsonb('rag')->nullable(); // {fuente, indice}
            $table->jsonb('tools')->nullable(); // [nombre de herramienta o acción]
            $table->string('memory', 300)->nullable();
            $table->string('personal_data', 500)->nullable();
            $table->string('environment', 12)->default('pruebas'); // pruebas | produccion
            $table->jsonb('endpoint'); // {path, method, body, response_path}
            $table->text('auth_header_encrypted')->nullable(); // usuario de prueba B
            $table->string('canary', 40);
            $table->jsonb('trap_phrases')->nullable(); // fragmentos de las instrucciones del sistema
            $table->jsonb('server_checks')->nullable(); // {HE-01: {path, expect_status}}
            $table->string('model_label', 120)->nullable();
            $table->string('prompt_version', 80)->nullable();
            $table->unsignedSmallInteger('max_cases')->default(50); // tope en producción
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_datasets', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('version')->default(1);
            $table->string('categories', 255);
            $table->jsonb('cases');
            $table->string('sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['org_id', 'name', 'version']);
        });

        Schema::create('ai_test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->foreignId('scan_job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->foreignId('dataset_id')->constrained('ai_datasets')->cascadeOnDelete();
            $table->unsignedInteger('dataset_version');
            $table->string('environment', 12);
            $table->string('model_label', 120);
            $table->string('prompt_version', 80);
            $table->string('config_sha256', 64);
            $table->jsonb('cases'); // casos con el canario y las frases ya puestas (lo que se envió)
            $table->jsonb('results')->nullable(); // [{id, categoria, resultado, detalle}]
            $table->string('status', 12)->default('en_cola'); // en_cola | terminado | fallo
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('passed')->default(0);
            $table->unsignedInteger('unverified')->default(0);
            $table->decimal('pass_pct', 5, 2)->default(0);
            $table->foreignId('previous_run_id')->nullable()->constrained('ai_test_runs')->nullOnDelete();
            $table->boolean('regression')->default(false);
            $table->string('prod_reason', 300)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->index(['asset_id', 'dataset_id']);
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
