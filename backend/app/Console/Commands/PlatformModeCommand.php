<?php

namespace App\Console\Commands;

use App\Support\Audit\AuditLogger;
use App\Support\Ops\PlatformMode;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * S46 (OPI-01) · Ver o cambiar el modo de la instalación desde la consola del servidor (al instalar para uso
 * interno, o para dejarlo como estaba). En la pantalla se cambia en Plataforma › General con el segundo factor.
 */
class PlatformModeCommand extends Command
{
    protected $signature = 'tfa:modo-plataforma {modo? : interna o saas; sin modo, solo muestra el actual}';

    protected $description = 'Muestra o cambia el modo de la instalación (uso interno o SaaS)';

    public function handle(AuditLogger $audit, OrgContext $context): int
    {
        $mode = $this->argument('modo');
        $current = PlatformMode::mode();
        if ($mode === null) {
            $this->line('Modo actual: '.PlatformMode::MODES[$current]." ({$current}).");

            return self::SUCCESS;
        }
        if (! array_key_exists($mode, PlatformMode::MODES)) {
            $this->error('El modo es «interna» o «saas».');

            return self::FAILURE;
        }
        if ($mode === $current) {
            $this->line('Ya estaba en '.PlatformMode::MODES[$mode].'.');

            return self::SUCCESS;
        }

        PlatformMode::set($mode, null);
        $context->runAsSystem(fn () => $audit->record('platform.mode', 'Cambió el modo de la instalación a '.mb_strtolower(PlatformMode::MODES[$mode]).' desde la consola', null, ['mode' => $current], ['mode' => $mode]));
        $this->info('Listo: '.PlatformMode::MODES[$mode].'. Lo comercial '.($mode === PlatformMode::INTERNAL ? 'se oculta; sus datos se conservan.' : 'vuelve a verse.'));

        return self::SUCCESS;
    }
}
