<?php

namespace App\Console\Commands;

use App\Support\Security\IntelSync;
use Illuminate\Console\Command;

/** Descarga EPSS y el catálogo KEV (una vez al día). En modo sin internet no hace nada. */
class IntelSyncCommand extends Command
{
    protected $signature = 'tfa:intel-sync';

    protected $description = 'Actualiza EPSS y el catálogo KEV de CISA';

    public function handle(IntelSync $intel): int
    {
        foreach ($intel->sync() as $source => $result) {
            $this->line(strtoupper($source).": {$result}");
        }

        return self::SUCCESS;
    }
}
