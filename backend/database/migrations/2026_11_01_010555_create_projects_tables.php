<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S2 · Proyectos e incidencias: tipos de incidencia, plantillas propias, proyectos y su equipo,
 * flujo de trabajo, etiquetas, componentes, campos, sprints, incidencias, comentarios y actividad.
 * Todas las tablas llevan org_id con seguridad por filas.
 */
return new class extends Migration
{
    private const TABLES = ['issue_types', 'project_templates', 'projects', 'project_members', 'workflow_states', 'workflow_transitions', 'labels', 'components', 'custom_fields', 'sprints', 'issues', 'issue_labels', 'issue_comments', 'activities'];

    public function up(): void
    {
        Schema::create('issue_types', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('key', 30);
            $table->string('name', 40);
            $table->string('color', 7)->default('#2F80D1');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['org_id', 'key']);
        });

        Schema::create('project_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->jsonb('config');
            $table->jsonb('issues')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('key', 10);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('methodology', 10)->default('scrum'); // scrum | kanban | cascada
            $table->string('lifecycle', 10)->default('agil'); // agil | cascada | devops | hibrido
            $table->unsignedSmallInteger('sprint_days')->default(14);
            $table->string('visibility', 12)->default('privado'); // privado | organizacion
            $table->string('status', 12)->default('activo'); // activo | pausado | finalizado | archivado
            $table->string('category', 12)->default('cliente'); // cliente | generico | sin_cliente
            $table->string('client_name', 150)->nullable();
            $table->boolean('require_acceptance')->default(false);
            $table->boolean('apply_delivery_standard')->default(true);
            $table->foreignId('lead_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('issue_seq')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['org_id', 'key']);
        });

        Schema::create('project_members', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
        });

        Schema::create('workflow_states', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('category', 12)->default('pendiente'); // pendiente | en_curso | terminado
            $table->unsignedSmallInteger('wip_limit')->nullable();
            $table->jsonb('allowed_role_keys')->nullable(); // vacío = todos los que pueden editar
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('workflow_transitions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('from_state_id')->nullable()->constrained('workflow_states')->cascadeOnDelete(); // vacío = cualquiera
            $table->foreignId('to_state_id')->constrained('workflow_states')->cascadeOnDelete();
            $table->string('rule', 12); // approval | criteria
            $table->timestamps();
        });

        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('color', 7)->default('#2F80D1');
            $table->timestamps();
            $table->unique(['project_id', 'name']);
        });

        Schema::create('components', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('custom_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('type', 10); // text | number | date | list | checkbox
            $table->jsonb('options')->nullable();
            $table->jsonb('issue_type_keys')->nullable(); // vacío = todos los tipos
            $table->boolean('required')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('sprints', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('goal', 255)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 12)->default('planificado'); // planificado | activo | cerrado
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('issues', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('type_id')->constrained('issue_types')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->jsonb('acceptance_criteria')->nullable(); // [{text, done}]
            $table->foreignId('status_id')->constrained('workflow_states')->restrictOnDelete();
            $table->string('priority', 8)->default('media'); // critica | alta | media | baja
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sprint_id')->nullable()->constrained('sprints')->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('component_id')->nullable()->constrained('components')->nullOnDelete();
            $table->unsignedSmallInteger('points')->nullable();
            $table->date('due_on')->nullable();
            $table->jsonb('custom_values')->nullable();
            $table->double('rank')->default(0);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['project_id', 'number']);
            $table->index(['project_id', 'status_id']);
            $table->index(['assignee_id']);
        });

        Schema::create('issue_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('label_id')->constrained('labels')->cascadeOnDelete();
            $table->unique(['issue_id', 'label_id']);
        });

        Schema::create('issue_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->softDeletes();
        });

        // Actividad del proyecto (lo que ve el equipo). La bitácora de seguridad sigue en audit_logs.
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('summary', 255);
            $table->jsonb('data')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['project_id', 'created_at']);
            $table->index(['issue_id']);
        });

        Schema::table('invitations', function (Blueprint $table) {
            // Invitación hecha desde un proyecto: al aceptarla, la persona entra también al proyecto.
            $table->foreignId('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->foreignId('project_role_id')->nullable()->constrained('roles')->nullOnDelete();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_role_id');
            $table->dropConstrainedForeignId('project_id');
        });
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
