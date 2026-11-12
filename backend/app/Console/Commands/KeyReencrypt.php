<?php

namespace App\Console\Commands;

use App\Support\Ops\KeyRotation;
use Illuminate\Console\Command;

/** S26 (TEC-09): vuelve a cifrar con la clave actual lo que quedó cifrado con una anterior. Se puede repetir. */
class KeyReencrypt extends Command
{
    protected $signature = 'tfa:key-reencrypt';

    protected $description = 'Re-cifra con la clave actual los valores cifrados con una clave anterior';

    public function handle(KeyRotation $rotation): int
    {
        $changed = $rotation->reencrypt();
        $status = $rotation->status();
        $this->info("Re-cifrados: {$changed} · con la clave actual: {$status['current']} · pendientes: {$status['previous']} · ilegibles: {$status['unreadable']}");

        return $status['unreadable'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
