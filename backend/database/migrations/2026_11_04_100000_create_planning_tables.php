<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S6 · Planificación: fechas y estimación de las incidencias, dependencias, registro de horas y
 * temporizador, capacidad de las personas, objetivos con resultados clave, portafolios y riesgos.
 */
return new class extends Migration
{
    private const TABLES = ['issue_dependencies', 'time_entries', 'timers', 'objectives', 'key_results', 'objective_projects', 'portfolios', 'portfolio_projects', 'risks'];

    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->date('start_on')->nullable();
            $table->decimal('estimate_hours', 6, 2)->nullable();
        });
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('block_closing_blocked')->default(false); // «Impedir cerrar una incidencia bloqueada»
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->unsignedSmallInteger('capacity_hours')->default(40); // por semana
        });
        Schema::table('project_members', function (Blueprint $table) {
            $table->unsignedSmallInteger('capacity_points')->nullable(); // por sprint
        });

        Schema::create('issue_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('blocker_id')->constrained('issues')->cascadeOnDelete(); // esta…
            $table->foreignId('blocked_id')->constrained('issues')->cascadeOnDelete(); // …bloquea a esta
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['blocker_id', 'blocked_id']);
            $table->index(['blocked_id']);
        });

        Schema::create('time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('worked_on');
            $table->unsignedSmallInteger('minutes');
            $table->string('note', 255)->nullable();
            $table->string('source', 12)->default('manual'); // manual | temporizador
            $table->timestamps();
            $table->index(['user_id', 'worked_on']);
            $table->index(['project_id', 'worked_on']);
        });

        Schema::create('timers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->unique(['org_id', 'user_id']);
        });

        Schema::create('objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('description', 1000)->nullable();
            $table->string('period', 10); // 2026-T4
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['org_id', 'period']);
        });

        Schema::create('key_results', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('objective_id')->constrained('objectives')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('kind', 8)->default('manual'); // manual | auto
            $table->string('metric', 20)->nullable(); // issues_done | deliveries_green | critical_in_sla | versions_on_time
            $table->decimal('target', 10, 2)->default(100);
            $table->decimal('current', 10, 2)->default(0); // solo manual
            $table->string('unit', 10)->default('%');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('objective_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('objective_id')->constrained('objectives')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unique(['objective_id', 'project_id']);
        });

        Schema::create('portfolios', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('portfolio_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('portfolio_id')->constrained('portfolios')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unique(['portfolio_id', 'project_id']);
        });

        Schema::create('risks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('probability'); // 1–5
            $table->unsignedTinyInteger('impact'); // 1–5
            $table->string('status', 10)->default('abierto'); // abierto | mitigando | cerrado | ocurrio
            $table->text('mitigation')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finding_id')->nullable()->constrained('findings')->nullOnDelete(); // riesgo sugerido por un hallazgo
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('project_members', fn (Blueprint $t) => $t->dropColumn('capacity_points'));
        Schema::table('memberships', fn (Blueprint $t) => $t->dropColumn('capacity_hours'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('block_closing_blocked'));
        Schema::table('issues', fn (Blueprint $t) => $t->dropColumn(['start_on', 'estimate_hours']));
    }
};
