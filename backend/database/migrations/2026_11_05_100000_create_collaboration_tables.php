<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S7a · Colaboración: archivos (con antivirus), páginas de documentación con historial, formularios
 * (públicos o internos) que crean incidencias, equipos y la visibilidad de proyecto «Equipo».
 */
return new class extends Migration
{
    private const TABLES = ['files', 'doc_pages', 'doc_page_versions', 'forms', 'form_submissions', 'teams', 'team_members', 'project_teams'];

    public function up(): void
    {
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('finding_id')->nullable()->constrained('findings')->nullOnDelete();
            $table->string('category', 12)->default('otros'); // diseno | actas | evidencia | auditoria | otros
            $table->string('name', 200);
            $table->string('mime', 100);
            $table->string('kind', 10); // pdf | imagen | office | texto | zip
            $table->unsignedBigInteger('bytes');
            $table->string('sha256', 64);
            $table->string('path', 255);
            $table->string('scan_status', 10)->default('pendiente'); // pendiente | limpio | infectado | error
            $table->string('scan_detail', 255)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->string('source', 12)->default('interno'); // interno | formulario
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['project_id', 'category']);
            $table->index(['scan_status']);
        });

        Schema::create('doc_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('body');
            $table->string('template', 20)->nullable(); // arquitectura | despliegue | pruebas
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('doc_page_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('page_id')->constrained('doc_pages')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 200);
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['page_id', 'version']);
        });

        Schema::create('forms', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('intro', 500)->nullable();
            $table->string('access', 8)->default('interno'); // publico | interno
            $table->foreignId('type_id')->constrained('issue_types')->restrictOnDelete();
            $table->string('token', 48)->unique();
            $table->boolean('active')->default(true);
            $table->jsonb('fields'); // [{key, label, type, required, options}]
            $table->unsignedInteger('submissions')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('form_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('form_id')->constrained('forms')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // interno
            $table->string('ip_hash', 64)->nullable(); // público: solo la huella de la IP
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unique(['team_id', 'user_id']);
        });

        Schema::create('project_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->unique(['project_id', 'team_id']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->string('github_login', 60)->nullable(); // para mostrar commits y PR a nombre de la persona
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        Schema::table('memberships', fn (Blueprint $t) => $t->dropColumn('github_login'));
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
