<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S38 (primera versión, 30/11/2026) · Tabla de proveedores de IA para seguridad. La corrección del 01/12 (S38-1) dejó
 * los proveedores en Configuración › IA (ai_providers, uso «revisor»): esta tabla queda sin uso y vacía. Se conserva
 * porque ya existe en producción (las migraciones solo agregan). Ya no copia claves desde ai_providers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_security_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('provider', 30);
            $table->string('model', 100);
            $table->string('base_url', 255)->nullable();
            $table->boolean('is_local')->default(false);
            $table->text('api_key_encrypted')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('role', 100)->nullable();
            $table->timestamps();

            $table->index(['org_id', 'enabled']);
        });

        Rls::enable('ai_security_providers');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_security_providers');
    }
};
