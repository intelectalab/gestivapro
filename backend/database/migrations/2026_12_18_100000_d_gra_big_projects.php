<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D-GRA-1 a D-GRA-5 · Revisión de proyectos grandes.
 *  - ai_verification_parts: cada parte de una revisión del código (qué archivos trae con su huella de git, nunca el
 *    contenido) y, en modo económico, el lote del proveedor que se está esperando.
 *  - ai_reviewed_files: última versión revisada de cada archivo, para revisar después solo lo que cambió.
 *  - ai_evaluations.economic: la consulta se cobró a mitad de precio.
 */
return new class extends Migration
{
    private const TABLES = ['ai_verification_parts', 'ai_reviewed_files'];

    public function up(): void
    {
        Schema::create('ai_verification_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('verification_id')->constrained('ai_verifications')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('status', 12)->default('pendiente'); // pendiente | enviada | recogida | ok | error
            $table->json('files'); // [{path, sha, piece, pieces}]
            $table->string('batch_id', 100)->nullable();
            $table->boolean('batch_deleted')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['verification_id', 'number']);
            $table->index(['status', 'submitted_at']);
        });

        Schema::create('ai_reviewed_files', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('sec_assets')->cascadeOnDelete();
            $table->string('focus', 10); // codigo | pantallas
            $table->string('path', 500);
            $table->string('sha', 40);
            $table->foreignId('verification_id')->nullable()->constrained('ai_verifications')->nullOnDelete();
            $table->timestamp('reviewed_at');
            $table->unique(['asset_id', 'focus', 'path']);
        });

        Schema::table('ai_evaluations', function (Blueprint $table) {
            $table->boolean('economic')->default(false);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        Schema::table('ai_evaluations', fn (Blueprint $table) => $table->dropColumn('economic'));
        Schema::dropIfExists('ai_reviewed_files');
        Schema::dropIfExists('ai_verification_parts');
    }
};
