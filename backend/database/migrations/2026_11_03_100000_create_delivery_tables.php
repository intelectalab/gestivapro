<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S5: atención de hallazgos (responsable, plazo, decisión, incidencia e historial), Estándar mínimo
 * por versión (evidencias y entregas forzadas) y avisos (campana y correo).
 */
return new class extends Migration
{
    private const TABLES = ['finding_events', 'delivery_checks', 'delivery_overrides', 'notices', 'notice_prefs'];

    public function up(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable(); // plazo de corrección (SLA)
            $table->foreignId('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->text('decision_reason')->nullable(); // falso positivo o riesgo aceptado
            $table->date('decision_expires_on')->nullable(); // solo riesgo aceptado (máximo 365 días)
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('fixed_at')->nullable(); // marcado como corregido (falta que el escaneo lo confirme)
            $table->index(['project_id', 'due_on']);
        });
        DB::statement('ALTER TABLE findings ALTER COLUMN status TYPE varchar(16)');
        // S4 usaba «abierto» para «visto otra vez»; en S5 sigue siendo nuevo hasta que alguien lo atienda.
        DB::table('findings')->where('status', 'abierto')->update(['status' => 'nuevo']);
        DB::statement("UPDATE findings SET due_on = (first_seen_at + (CASE priority WHEN 'critica' THEN 7 WHEN 'alta' THEN 30 WHEN 'media' THEN 90 ELSE 180 END) * interval '1 day')::date WHERE due_on IS NULL");

        Schema::create('finding_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('text', 500);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['finding_id', 'id']);
        });

        // Puntos del Estándar mínimo marcados a mano (con evidencia) para una versión.
        Schema::create('delivery_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('versions')->cascadeOnDelete();
            $table->string('code', 4); // S1…S14, F1…F7
            $table->string('result', 8); // cumple | falla
            $table->text('evidence');
            $table->string('link', 500)->nullable();
            $table->string('file_path', 255)->nullable();
            $table->string('file_name', 150)->nullable();
            $table->string('file_sha256', 64)->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at');
            $table->timestamps();
            $table->unique(['version_id', 'code']);
        });

        Schema::create('delivery_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('versions')->cascadeOnDelete();
            $table->text('reason');
            $table->jsonb('pending'); // puntos y hallazgos que faltaban al forzar
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['version_id']);
        });

        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('subject_key', 80)->nullable(); // para no repetir el mismo aviso (p. ej. finding:12:sla_soon)
            $table->string('title', 255);
            $table->string('link', 255)->nullable();
            $table->foreignId('project_id')->nullable()->constrained('projects')->cascadeOnDelete();
            $table->boolean('urgent')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->boolean('email_skipped')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'read_at']);
            $table->unique(['user_id', 'subject_key']);
        });

        Schema::create('notice_prefs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->jsonb('email_off'); // tipos de aviso que la persona no quiere por correo
            $table->timestamps();
            $table->unique(['org_id', 'user_id']);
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
        Schema::table('findings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assignee_id');
            $table->dropConstrainedForeignId('issue_id');
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['due_on', 'decision_reason', 'decision_expires_on', 'decided_at', 'fixed_at']);
        });
    }
};
