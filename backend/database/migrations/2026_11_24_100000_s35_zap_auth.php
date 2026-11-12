<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S35 (SEC-21, RN-029): ZAP con sesión iniciada. Perfil de acceso por sitio: cómo se inicia sesión (formulario, JSON,
 * cabecera o cookie), el texto que indica sesión activa o cerrada, las rutas excluidas y hasta 3 usuarios de prueba con
 * roles distintos (cifrados; nunca en la bitácora; llegan al runner solo al tomar el trabajo).
 * En producción, con sesión solo se escanea en pasivo; el activo lo autoriza el líder con motivo por 24 horas (S35-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zap_auth_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('asset_id')->unique()->constrained('sec_assets')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->string('method', 10); // form | json | header | cookie
            $table->string('login_url', 500)->nullable();
            $table->text('login_body')->nullable(); // con {%username%} y {%password%}
            $table->string('logged_in_regex', 300)->nullable();
            $table->string('logged_out_regex', 300)->nullable();
            $table->string('check_path', 300)->nullable(); // página que solo se ve con sesión
            $table->jsonb('exclude_paths')->nullable();
            $table->string('environment', 12)->default('pruebas'); // pruebas | produccion
            $table->text('users_encrypted'); // [{role, username, password} | {role, value}]
            $table->string('test_status', 12)->default('sin_probar'); // sin_probar | en_prueba | ok | falla
            $table->text('test_detail')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->timestamp('active_authorized_until')->nullable();
            $table->foreignId('active_authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('active_reason', 300)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Rls::enable('zap_auth_profiles');

        Schema::table('scan_jobs', function (Blueprint $table) {
            $table->boolean('with_session')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('scan_jobs', fn (Blueprint $t) => $t->dropColumn('with_session'));
        Schema::dropIfExists('zap_auth_profiles');
    }
};
