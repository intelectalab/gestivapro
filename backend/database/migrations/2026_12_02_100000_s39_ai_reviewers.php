<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S39-1 · IA revisoras: la tabla ai_security_providers (vacía desde S38) pasa a guardar las IA revisoras que registra el
 * Administrador. Se agregan la política de datos aceptada (quién y cuándo) y la retención declarada por el proveedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_security_providers', function (Blueprint $table) {
            $table->string('retention_note', 255)->nullable();
            $table->timestamp('policy_accepted_at')->nullable();
            $table->foreignId('policy_accepted_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_security_providers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('policy_accepted_by');
            $table->dropColumn(['retention_note', 'policy_accepted_at']);
        });
    }
};
