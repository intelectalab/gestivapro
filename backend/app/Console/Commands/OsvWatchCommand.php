<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Sbom\OsvWatch;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Throwable;

/** Vigilancia diaria del inventario contra OSV (S10-2): crea hallazgos de vulnerabilidades nuevas sin re-escanear. */
class OsvWatchCommand extends Command
{
    protected $signature = 'tfa:osv-watch';

    protected $description = 'Busca vulnerabilidades nuevas para los componentes del inventario (OSV)';

    public function handle(OrgContext $context): int
    {
        if (! OsvWatch::enabled()) {
            $this->line('OSV apagado o modo sin internet: no se consulta.');

            return self::SUCCESS;
        }
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            try {
                $r = $context->runForOrg($orgId, fn () => app(OsvWatch::class)->run());
                $this->line("Organización {$orgId}: {$r['queried']} componentes revisados, {$r['new']} hallazgos nuevos.");
            } catch (Throwable $e) {
                report($e);
                $this->error("Organización {$orgId}: OSV no respondió.");
            }
        }

        return self::SUCCESS;
    }
}
