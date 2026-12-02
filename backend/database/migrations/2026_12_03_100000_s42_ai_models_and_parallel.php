<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S42 · Más proveedores y modelos, y varias IA en paralelo.
 *  - Los nombres de proveedor nuevos caben en las columnas de 12 caracteres (la más larga es «openrouter»).
 *  - Precio por millón de tokens (entrada y salida) de cada IA configurada: sale del catálogo y se puede corregir.
 *  - «Quién lo encontró» en las observaciones del análisis con IA y del supervisor de pull requests; el supervisor también
 *    guarda la opinión de las otras IA y el resultado de la votación, como el análisis con IA desde S39.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_providers', 'ai_security_providers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('price_in', 10, 4)->nullable();
                $table->decimal('price_out', 10, 4)->nullable();
            });
        }
        Schema::table('ai_verification_findings', function (Blueprint $table) {
            $table->jsonb('found_by')->nullable(); // [{id|null, name, provider, model}] IA que lo encontraron (modo en paralelo)
        });
        Schema::table('ai_observations', function (Blueprint $table) {
            $table->jsonb('found_by')->nullable();
            $table->jsonb('second_opinion')->nullable();
            $table->string('consensus', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_observations', function (Blueprint $table) {
            $table->dropColumn(['found_by', 'second_opinion', 'consensus']);
        });
        Schema::table('ai_verification_findings', function (Blueprint $table) {
            $table->dropColumn('found_by');
        });
        foreach (['ai_providers', 'ai_security_providers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['price_in', 'price_out']);
            });
        }
    }
};
