<?php

use App\Support\Audits\Catalog;
use Illuminate\Database\Migrations\Migration;

/**
 * Datos de fábrica de S11: las 9 normas del catálogo y los requisitos de ASVS 5.0 (JSON oficial).
 */
return new class extends Migration
{
    public function up(): void
    {
        app(Catalog::class)->syncFactory();
    }

    public function down(): void
    {
        // Las tablas se quitan en la migración anterior.
    }
};
