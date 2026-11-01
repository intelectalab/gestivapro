<?php

namespace App\Console\Commands;

use App\Support\Ops\Backups;
use Illuminate\Console\Command;

/** Copia de seguridad cifrada de la base (automática todos los días a las 02:00). */
class BackupCommand extends Command
{
    protected $signature = 'tfa:backup {--manual : Marca la copia como manual (no automática)} {--note= : Nota para reconocerla, por ejemplo «antes de actualizar»}';

    protected $description = 'Crea una copia de seguridad cifrada de la base';

    public function handle(Backups $backups): int
    {
        $backup = $backups->create($this->option('manual') ? 'manual' : 'automatica', null, $this->option('note') ?: null);
        if ($backup->status !== 'ok') {
            $this->error('La copia falló: '.$backup->error);

            return self::FAILURE;
        }
        $this->info('Copia creada: '.$backup->file.' ('.round($backup->bytes / 1048576, 2).' MB)');

        return self::SUCCESS;
    }
}
