<?php

use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Tenancy\OrgContext;
use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S32 y S33 · Cronograma profesional (kit 1.8: GAN-01 a GAN-06). DT-12: las fechas siguen en las incidencias (así
 * Lista, Tablero, Calendario y Gantt muestran lo mismo); las dependencias ganan tipo y desfase (las de antes pasan a FS+0).
 *  - work_calendars: calendario laboral de la organización (y, si se quiere, de un proyecto). País Perú de fábrica (S32-3).
 *  - issues: row_version (control de versión al cambiar fechas, S32-4), fecha fijada, hito y avance.
 *  - gantt_baselines e items (GAN-05), gantt_views (GAN-06) y projects.gantt_reschedule (S33-1).
 *  - Permisos nuevos: calendar_manage y plan_baseline.
 */
return new class extends Migration
{
    private const TABLES = ['work_calendars', 'gantt_baselines', 'gantt_baseline_items', 'gantt_views'];

    private const NEW_PERMISSIONS = ['calendar_manage', 'plan_baseline'];

    public function up(): void
    {
        Schema::table('issue_dependencies', function (Blueprint $table) {
            $table->string('link_type', 2)->default('FS'); // FS | SS | FF | SF
            $table->smallInteger('lag_days')->default(0); // días hábiles; puede ser negativo
        });

        Schema::table('issues', function (Blueprint $table) {
            $table->unsignedInteger('row_version')->default(1);
            $table->boolean('date_locked')->default(false);
            $table->boolean('is_milestone')->default(false);
            $table->unsignedTinyInteger('progress')->nullable(); // avance % (si no, se calcula)
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->string('gantt_reschedule', 10)->default('avisar'); // avisar | automatico | nada
        });

        Schema::create('work_calendars', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->unique()->constrained('projects')->cascadeOnDelete(); // nulo = el de la organización
            $table->string('country', 2)->default('PE');
            $table->jsonb('workdays'); // [1..7], lunes = 1
            $table->jsonb('extra_holidays')->nullable(); // [{date, name}]
            $table->jsonb('working_days')->nullable(); // días que se trabajan aunque sean feriados [date]
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('gantt_baselines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignId('version_id')->nullable()->constrained('versions')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('gantt_baseline_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('baseline_id')->constrained('gantt_baselines')->cascadeOnDelete();
            $table->unsignedBigInteger('issue_id'); // sin clave foránea: una tarea borrada sigue en la línea base («ya no está en el plan»)
            $table->string('title', 255);
            $table->date('start_on')->nullable();
            $table->date('due_on')->nullable();
            $table->index(['baseline_id', 'issue_id']);
        });

        Schema::create('gantt_views', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->boolean('shared')->default(false);
            $table->jsonb('config');
            $table->timestamps();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        app(OrgContext::class)->runAsSystem(function (): void {
            foreach (config('permissions.roles.project') as $key => [, , $permissions]) {
                $wanted = array_intersect(self::NEW_PERMISSIONS, $permissions === '*' ? array_keys(config('permissions.permissions.project')) : $permissions);
                foreach (Role::where('scope', 'project')->where('key', $key)->where('is_system', true)->get() as $role) {
                    foreach ($wanted as $permission) {
                        if (! RolePermission::where('role_id', $role->id)->where('permission', $permission)->exists()) {
                            RolePermission::forceCreate(['org_id' => $role->org_id, 'role_id' => $role->id, 'permission' => $permission]);
                        }
                    }
                }
            }
        });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('gantt_reschedule'));
        Schema::table('issues', fn (Blueprint $t) => $t->dropColumn(['row_version', 'date_locked', 'is_milestone', 'progress']));
        Schema::table('issue_dependencies', fn (Blueprint $t) => $t->dropColumn(['link_type', 'lag_days']));
    }
};
