<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes por organización: apariencia (nombre, logo, colores, pantalla de ingreso),
 * etiquetas (cómo se llaman los menús y roles), módulos encendidos, plazos, etc.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('key', 60);
            $table->jsonb('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'key']);
        });

        Rls::enable('org_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('org_settings');
    }
};
