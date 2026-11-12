<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S33 · Pantallas (kit 1.8, UX-02): el Dashboard recuerda qué bloques ve cada persona y en qué orden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->jsonb('dashboard_prefs')->nullable(); // {order: [...], hidden: [...], period: '30'}
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('dashboard_prefs'));
    }
};
