<?php

namespace App\Console\Commands;

use App\Models\Backup;
use App\Support\Ops\Backups;
use Illuminate\Console\Command;

/** Prueba que la última copia se puede restaurar, en una base temporal (cada domingo a las 04:00). */
class BackupVerifyCommand extends Command
{
    protected $signature = 'tfa:backup-verify {id? : Copia a probar (por defecto la última correcta)}';

    protected $description = 'Restaura una copia en la base temporal para comprobar que sirve';

    public function handle(Backups $backups): int
    {
        $query = Backup::where('status', 'ok');
        $backup = $this->argument('id') ? $query->find($this->argument('id')) : $query->latest('created_at')->first();
        if (! $backup) {
            $this->error('No hay una copia correcta para probar.');

            return self::FAILURE;
        }
        $backups->verify($backup);
        $backup->restore_ok ? $this->info($backup->restore_detail) : $this->error('La prueba falló: '.$backup->restore_detail);

        return $backup->restore_ok ? self::SUCCESS : self::FAILURE;
    }
}
