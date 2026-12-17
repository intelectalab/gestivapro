<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S48 · Tope de IA por proyecto y consultas a una persona (kit 1.9, IAJ-03 y AYU-03; RN-235).
 *  - projects.ai_monthly_tokens: tope propio del mes (vacío = sin tope propio).
 *  - ai_verifications.status admite «en_tope» (detenida por el tope del proyecto; se reanuda).
 *  - help_queries y help_query_messages: consultas a los responsables y su hilo. «missing_help» = falta en la ayuda.
 */
return new class extends Migration
{
    private const TABLES = ['help_queries', 'help_query_messages'];

    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('ai_monthly_tokens')->nullable();
        });

        Schema::create('help_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('subject', 200);
            $table->string('screen_path', 300)->nullable();
            $table->string('screen_title', 200)->nullable();
            $table->string('status', 12)->default('pendiente'); // pendiente | respondida | cerrada
            $table->boolean('missing_help')->default(false);
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['org_id', 'status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('help_query_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('query_id')->constrained('help_queries')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 12); // pregunta | respuesta | ayuda (lo que dijo la ayuda antes de preguntar)
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['query_id', 'id']);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('help_query_messages');
        Schema::dropIfExists('help_queries');
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('ai_monthly_tokens'));
    }
};
