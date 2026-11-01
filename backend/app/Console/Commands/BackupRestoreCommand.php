<?php

namespace App\Console\Commands;

use App\Models\Backup;
use App\Support\Ops\Backups;
use Illuminate\Console\Command;

/**
 * Restaura una copia sobre la base de la aplicación. Borra los datos actuales: solo por consola,
 * nunca desde la web, y pide escribir el nombre de la base para confirmar.
 */
class BackupRestoreCommand extends Command
{
    protected $signature = 'tfa:backup-restore {id? : Copia a restaurar} {--file= : Archivo .tfabak descargado (en lugar del id)} {--database= : Base de destino (por defecto la de la aplicación)} {--force : No preguntar (para scripts; úsalo con cuidado)}';

    protected $description = 'Restaura una copia de seguridad (borra los datos actuales de la base de destino)';

    public function handle(Backups $backups): int
    {
        $file = $this->option('file');
        $backup = $file ? new Backup : Backup::where('status', 'ok')->find($this->argument('id'));
        if (! $file && ! $backup) {
            $this->error('Indica el id de una copia correcta o --file con un archivo .tfabak.');

            return self::FAILURE;
        }
        $database = $this->option('database') ?: (string) config('backup.connection.database');

        if (! $this->option('force')) {
            $this->warn("Se borrarán todos los datos actuales de la base «{$database}» y se reemplazarán por la copia.");
            $this->warn('Antes de seguir, crea una copia de lo actual: php artisan tfa:backup --manual --note="antes de restaurar"');
            if ($this->ask('Para confirmar, escribe el nombre de la base') !== $database) {
                $this->error('No coincide. No se restauró nada.');

                return self::FAILURE;
            }
        }

        $count = $backups->restoreInto($backup, $database, $file ?: null);
        $this->info("Copia restaurada en «{$database}»: {$count['tables']} tablas y {$count['organizations']} organizaciones.");
        $this->line('Después de restaurar: php artisan migrate --force (por si la copia es de una versión anterior) y php artisan cache:clear');

        return self::SUCCESS;
    }
}
