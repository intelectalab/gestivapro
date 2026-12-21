<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** D-CIB-3: huella del hallazgo cuando la IA opinó sobre él, para no pagar otra opinión si no cambió. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_verification_findings', function (Blueprint $table): void {
            $table->string('finding_sha', 64)->nullable();
            $table->index(['finding_id', 'finding_sha']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_verification_findings', function (Blueprint $table): void {
            $table->dropIndex(['finding_id', 'finding_sha']);
            $table->dropColumn('finding_sha');
        });
    }
};
