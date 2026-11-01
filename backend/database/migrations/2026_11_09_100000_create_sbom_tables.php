<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S10 · Componentes y licencias: inventario vigente de cada activo (desde su último SBOM de la rama
 * principal) y el historial de cambios (agregado, quitado, actualizado).
 */
return new class extends Migration
{
    private const TABLES = ['sbom_components', 'sbom_changes'];

    public function up(): void
    {
        Schema::create('sbom_components', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('version', 100)->nullable();
            $table->string('purl', 500)->nullable(); // pkg:npm/axios@1.6.0
            $table->string('ecosystem', 30)->nullable(); // npm | composer | pypi | maven | golang | …
            $table->string('license', 255)->nullable(); // expresión SPDX tal como vino
            $table->string('license_status', 10)->default('revisar'); // permitida | revisar | prohibida
            $table->foreignId('job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamps();
            $table->unique(['asset_id', 'ecosystem', 'name']);
            $table->index(['project_id', 'license_status']);
            $table->index(['purl']);
        });

        Schema::create('sbom_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->foreignId('job_id')->nullable()->constrained('scan_jobs')->nullOnDelete();
            $table->string('change', 12); // agregado | quitado | actualizado
            $table->string('name', 200);
            $table->string('from_version', 100)->nullable();
            $table->string('to_version', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['asset_id', 'id']);
        });

        // Los hallazgos de licencias usan la categoría «licencia».
        DB::statement('ALTER TABLE findings ALTER COLUMN category TYPE varchar(10)');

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
