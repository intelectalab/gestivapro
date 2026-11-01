<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S1 · Acceso: roles en dos niveles, invitaciones, segundo factor, intentos de ingreso
 * y códigos de ingreso por correo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            // org = rol en la organización (Administrador, Área de revisión, Usuario); project = rol dentro de un proyecto
            $table->string('scope', 10)->default('org')->after('key');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('theme', 10)->default('auto')->after('mfa_required');
            $table->timestamp('password_changed_at')->nullable()->after('password');
        });

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('email');
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['org_id', 'email']);
        });
        Rls::enable('invitations');

        // Segundo factor: la clave TOTP va cifrada y los códigos de recuperación, con hash.
        Schema::create('user_mfa', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->text('secret_encrypted');
            $table->jsonb('recovery_codes')->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('last_used_step')->nullable();
        });

        Schema::create('login_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->boolean('success');
            $table->string('reason', 40)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['email', 'created_at']);
        });

        Schema::create('email_login_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_login_codes');
        Schema::dropIfExists('login_attempts');
        Schema::dropIfExists('user_mfa');
        Schema::dropIfExists('invitations');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['theme', 'password_changed_at']));
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('scope'));
    }
};
