<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S49 · Perfiles de evaluación con IA y su programación por proyecto (kit 1.9, IAJ-02; DT-21 con su valor «mientras tanto»).
 *  - ai_eval_profiles: perfiles de la organización (tipo de análisis, IA principal, otras IA, modo y enfoque). «preset»
 *    marca los de fábrica (rapida | auditoria); «ai_count» limita cuántas IA corren (Auditoría: 3).
 *  - ai_eval_schedules: cuándo corre un perfil en un proyecto (manual | diaria | semanal), con el resultado de la última vez.
 *  - ai_verifications.profile_id / schedule_id: historial de corridas por perfil con su costo real.
 * CAR-02 no necesita tablas: los avisos de la cartera se dan una vez por hecho con la clave de cada aviso (notices.subject_key).
 */
return new class extends Migration
{
    private const TABLES = ['ai_eval_profiles', 'ai_eval_schedules'];

    public function up(): void
    {
        Schema::create('ai_eval_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 12); // kit | completa | hallazgos | pantallas
            $table->foreignId('main_reviewer_id')->nullable()->constrained('ai_security_providers')->nullOnDelete(); // vacío = el supervisor IA
            $table->json('reviewer_ids')->nullable();
            $table->string('mode', 10)->default('revision'); // revision | paralelo
            $table->unsignedTinyInteger('ai_count')->nullable();
            $table->text('note')->nullable();
            $table->string('preset', 12)->nullable(); // rapida | auditoria
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['org_id', 'name']);
        });

        Schema::create('ai_eval_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained('ai_eval_profiles')->cascadeOnDelete();
            $table->string('frequency', 8)->default('manual'); // manual | diaria | semanal
            $table->unsignedTinyInteger('weekday')->nullable(); // 1 lunes … 7 domingo
            $table->string('time', 5)->default('02:00'); // hora de Lima
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 16)->nullable(); // iniciada | tope | error
            $table->string('last_message', 500)->nullable();
            $table->foreignId('last_verification_id')->nullable()->constrained('ai_verifications')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'profile_id']);
            $table->index(['frequency', 'next_run_at']);
        });

        Schema::table('ai_verifications', function (Blueprint $table) {
            $table->foreignId('profile_id')->nullable()->constrained('ai_eval_profiles')->nullOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('ai_eval_schedules')->nullOnDelete();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }
    }

    public function down(): void
    {
        Schema::table('ai_verifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('schedule_id');
            $table->dropConstrainedForeignId('profile_id');
        });
        Schema::dropIfExists('ai_eval_schedules');
        Schema::dropIfExists('ai_eval_profiles');
    }
};
