<?php

namespace App\Console\Commands;

use App\Support\Ops\Health;
use Illuminate\Console\Command;

/** Chequeo de salud cada 5 minutos; avisa por correo a los superadministradores si algo se cae o se recupera. */
class HealthCommand extends Command
{
    protected $signature = 'tfa:health';

    protected $description = 'Revisa base, cola, disco y copias; avisa si cambia el estado';

    public function handle(Health $health): int
    {
        $state = $health->run();
        foreach ($state['checks'] as $check) {
            $this->line(($check['ok'] ? '[bien] ' : '[FALLA] ').$check['label'].': '.$check['detail']);
        }
        if ($state['notified']) {
            $this->line('Se avisó por correo a los superadministradores.');
        }

        return $state['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
