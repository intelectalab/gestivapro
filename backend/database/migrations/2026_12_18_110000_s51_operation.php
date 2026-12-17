<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S51 · Operación interna (kit 1.9, OPI-02).
 *  - ai_eval_schedules.pending_since: hora original de una corrida programada que espera turno (la ventana nocturna termina
 *    a las 06:00 de Lima; las de otra hora esperan hasta 4 horas).
 * Los trabajadores de la cola «ia» (ia_cola_trabajadores) van en platform_settings, que ya existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_eval_schedules', function (Blueprint $table) {
            $table->timestamp('pending_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_eval_schedules', function (Blueprint $table) {
            $table->dropColumn('pending_since');
        });
    }
};
