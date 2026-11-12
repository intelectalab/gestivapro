<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión de seguridad final (S26–S35): la revisión de diseño queda atada al commit que se aprobó; un commit nuevo pide
 * volver a aprobarla (como la aprobación del expediente).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_reviews', function (Blueprint $table) {
            $table->string('head_sha', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('design_reviews', fn (Blueprint $t) => $t->dropColumn('head_sha'));
    }
};
