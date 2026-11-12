<?php

use App\Support\Audit\AuditChain;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S26 · Operación y confianza.
 *  - TEC-10: la bitácora pasa a ser una cadena de huellas por organización y otra de la plataforma.
 *    Lo anterior queda sellado detrás de un «ancla de inicio» por cadena (no se reescribe nada).
 *  - SEC-16 (resto): verificación del dominio de los sitios y API antes de usar ZAP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('chain_key', 60)->nullable();
            $table->unsignedBigInteger('seq')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();
            $table->unique(['chain_key', 'seq']);
        });

        Schema::table('sec_assets', function (Blueprint $table) {
            $table->string('domain_token', 64)->nullable();
            $table->string('domain_method', 10)->nullable(); // dns | archivo
            $table->timestamp('domain_verified_at')->nullable();
            $table->timestamp('domain_checked_at')->nullable();
            $table->string('domain_error', 255)->nullable();
            $table->date('domain_grace_until')->nullable(); // activos que ya existían: 30 días para verificar
        });

        // Los sitios y API que ya existían tienen 30 días para verificar su dominio.
        DB::table('sec_assets')->whereIn('kind', ['url', 'api'])->update(['domain_grace_until' => now()->addDays(30)->toDateString()]);

        // Ancla de inicio de cada cadena que ya tenía registros.
        $chain = app(AuditChain::class);
        $context = app(OrgContext::class);
        $context->runAsSystem(function () use ($chain): void {
            $groups = DB::table('audit_logs')->selectRaw('org_id, max(id) as up_to, count(*) as n')->groupBy('org_id')->get();
            foreach ($groups as $g) {
                $chain->append([
                    'org_id' => $g->org_id,
                    'user_id' => null,
                    'action' => 'audit.chain_start',
                    'summary' => "Inicio de la bitácora encadenada: {$g->n} registros anteriores quedan sellados",
                    'after' => ['legacy_digest' => AuditChain::legacyDigest($g->org_id, (int) $g->up_to), 'up_to_id' => (int) $g->up_to, 'legacy_rows' => (int) $g->n],
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sec_assets', function (Blueprint $table) {
            $table->dropColumn(['domain_token', 'domain_method', 'domain_verified_at', 'domain_checked_at', 'domain_error', 'domain_grace_until']);
        });
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropUnique(['chain_key', 'seq']);
            $table->dropColumn(['chain_key', 'seq', 'prev_hash', 'hash']);
        });
    }
};
