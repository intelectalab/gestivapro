<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S8 · Dashboards y reportes: dashboards de cada persona (compartibles en solo lectura), reportes
 * programados por correo y la foto diaria de cada sprint activo (para el burndown real).
 */
return new class extends Migration
{
    private const TABLES = ['dashboards', 'report_schedules', 'sprint_snapshots'];

    public function up(): void
    {
        Schema::create('dashboards', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('shared')->default(false);
            $table->jsonb('widgets'); // [{type, projects: [KEY…]}]
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('report', 20);
            $table->jsonb('filters');
            $table->string('frequency', 8); // semanal | mensual
            $table->timestamp('last_sent_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('sprint_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('sprint_id')->constrained('sprints')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('total_points');
            $table->unsignedInteger('done_points');
            $table->unsignedInteger('issues');
            $table->unique(['sprint_id', 'day']);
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
    }
};
