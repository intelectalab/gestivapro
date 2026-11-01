<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S9 · Plataforma: incidentes de la instalación (ingresos bloqueados, correos fallidos, runners caídos,
 * salud, errores repetidos) e IP bloqueadas a mano. Son tablas de la plataforma: sin org_id obligatorio
 * ni seguridad por filas (como backups y error_events); solo las ve el superadministrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30); // ip_bloqueada | cuenta_bloqueada | correo_fallido | runner_caido | salud | error_repetido
            $table->string('severity', 8)->default('alerta'); // info | alerta | grave
            $table->string('ip', 45)->nullable();
            $table->uuid('org_id')->nullable(); // sin clave foránea: el incidente se conserva aunque se borre la organización
            $table->string('detail', 500);
            $table->string('dedupe', 64)->unique(); // tipo + dato + día: el mismo incidente suma, no se repite
            $table->unsignedInteger('count')->default(1);
            $table->timestamp('first_at');
            $table->timestamp('last_at');
            $table->index(['last_at']);
        });

        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('cidr', 50); // 190.12.3.4 o 190.12.3.0/24
            $table->string('reason', 255);
            $table->timestamp('until')->nullable(); // null = hasta que se desbloquee
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');
        Schema::dropIfExists('platform_incidents');
    }
};
