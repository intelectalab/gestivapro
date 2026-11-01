<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S5 · Copias de seguridad y registro de errores. Son de toda la instalación (no de una organización):
 * sin org_id ni seguridad por filas, y solo el superadministrador las ve.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->string('file', 190)->nullable(); // ruta dentro del disco local (cifrada); null si falló
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('sha256', 64)->nullable(); // del archivo cifrado
            $table->string('origin', 10); // automatica | manual
            $table->boolean('weekly')->default(false);
            $table->string('note', 200)->nullable();
            $table->string('status', 6); // ok | fallo
            $table->string('error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('restore_tested_at')->nullable();
            $table->boolean('restore_ok')->nullable();
            $table->string('restore_detail', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['status', 'created_at']);
        });

        Schema::create('error_events', function (Blueprint $table) {
            $table->id();
            $table->string('hash', 40)->unique(); // clase + archivo + línea
            $table->string('level', 10)->default('error');
            $table->string('class', 190);
            $table->string('message', 500);
            $table->string('file', 255)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->timestamp('first_at');
            $table->timestamp('last_at');
            $table->index('last_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_events');
        Schema::dropIfExists('backups');
    }
};
