<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S25 · Correcciones de escaneo.
 *  - Escaneos de rama y de pull request (SEC-17): no tocan los hallazgos de la rama principal;
 *    guardan su número de PR, la rama de origen y la comparación con la rama principal.
 *  - Retención del fragmento de código (SEC-20): cuándo se borró por antigüedad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scan_jobs', function (Blueprint $table) {
            $table->string('scope', 10)->default('principal'); // principal | rama
            $table->unsignedInteger('pr_number')->nullable();
            $table->string('source_branch', 250)->nullable();
            $table->jsonb('branch_diff')->nullable(); // solo escaneos de rama: nuevos y ya no vistos respecto a la principal
        });

        Schema::table('findings', function (Blueprint $table) {
            $table->timestamp('snippet_purged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('scan_jobs', function (Blueprint $table) {
            $table->dropColumn(['scope', 'pr_number', 'source_branch', 'branch_diff']);
        });
        Schema::table('findings', function (Blueprint $table) {
            $table->dropColumn('snippet_purged_at');
        });
    }
};
