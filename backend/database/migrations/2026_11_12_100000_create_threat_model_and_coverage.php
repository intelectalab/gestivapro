<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S13 · Modelo de amenazas (STRIDE) por proyecto y cobertura ampliada: los activos de tipo API
 * (con su definición OpenAPI), app móvil (APK/IPA) y nube guardan aquí sus datos extra; las
 * credenciales (nube, usuario de prueba de la API) van cifradas y nunca vuelven al navegador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sec_assets', function (Blueprint $table) {
            $table->text('secret_encrypted')->nullable(); // credenciales de nube o cabecera de sesión de prueba (cifradas)
            $table->json('meta')->nullable(); // nube: proveedor; API/móvil: nombre del archivo subido
        });

        Schema::create('threat_models', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('project_id')->unique()->constrained('projects')->cascadeOnDelete();
            $table->string('status', 10)->default('borrador'); // borrador | aprobado
            $table->foreignId('doc_page_id')->nullable()->constrained('doc_pages')->nullOnDelete(); // diagrama en Documentación
            $table->text('scope')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('threats', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('model_id')->constrained('threat_models')->cascadeOnDelete();
            $table->char('category', 1); // S T R I D E
            $table->string('threat', 500);
            $table->string('control', 1000)->nullable();
            $table->string('residual', 5)->default('media'); // baja | media | alta
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Rls::enable('threat_models');
        Rls::enable('threats');
    }

    public function down(): void
    {
        Schema::dropIfExists('threats');
        Schema::dropIfExists('threat_models');
        Schema::table('sec_assets', function (Blueprint $table) {
            $table->dropColumn(['secret_encrypted', 'meta']);
        });
    }
};
