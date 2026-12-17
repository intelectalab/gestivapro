<?php

namespace App\Console\Commands;

use App\Support\Ops\Operation;
use Illuminate\Console\Command;

/** S51 (OPI-02) · Cada hora: si hay trabajos atrasados más de 1 hora, avisa al superadministrador (una vez por día). */
class OperationCheck extends Command
{
    protected $signature = 'tfa:operacion-revisar';

    protected $description = 'Avisa al superadministrador si hay trabajos atrasados en las colas';

    public function handle(Operation $operation): int
    {
        $sent = $operation->alert();
        $this->line("Avisos de operación: {$sent}.");

        return self::SUCCESS;
    }
}
