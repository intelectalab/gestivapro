<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S7b · Automatización: reglas por proyecto, seguidores de incidencias, plantillas de correo,
 * filtros guardados y quién borró cada cosa (para la papelera).
 */
return new class extends Migration
{
    private const TABLES = ['automation_rules', 'issue_followers', 'email_templates', 'saved_filters'];

    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('trigger', 30); // issue_created | issue_status | finding_critical | issue_due_tomorrow
            $table->jsonb('conditions'); // {type_id?, priority?, status_id?}
            $table->jsonb('actions'); // [{type: assign|move|label|notify|create_issue|close_subtasks, ...}]
            $table->boolean('active')->default(true);
            $table->unsignedInteger('runs')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'trigger', 'active']);
        });

        Schema::create('issue_followers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unique(['issue_id', 'user_id']);
        });

        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('key', 30);
            $table->string('subject', 200);
            $table->text('body');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'key']);
        });

        Schema::create('saved_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('shared')->default(false);
            $table->jsonb('query');
            $table->timestamps();
        });

        foreach (['issues', 'projects', 'files', 'doc_pages'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        foreach (['issues', 'projects', 'files', 'doc_pages'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropConstrainedForeignId('deleted_by'));
        }
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
