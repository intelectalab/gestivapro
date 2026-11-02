<?php

namespace App\Support\Ops;

use App\Models\Backup;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Copias de seguridad de la base (S5 · F3):
 *  - crear: pg_dump del esquema de la aplicación → se cifra → se guarda fuera de la carpeta pública;
 *  - retención: las automáticas de los últimos 14 días, 8 semanales y las 10 manuales más recientes;
 *  - verificar: se restaura la copia en una base temporal y se cuentan tablas y filas;
 *  - restaurar: solo por consola (tfa:backup-restore), nunca desde la web.
 */
class Backups
{
    public function create(string $origin, ?int $userId = null, ?string $note = null): Backup
    {
        $backup = new Backup(['origin' => $origin, 'weekly' => $origin === 'automatica' && now()->isSunday(), 'note' => $note, 'created_by' => $userId, 'status' => 'fallo']);
        $backup->created_at = now();
        $plain = $this->tempFile('dump');

        try {
            $this->run($this->command('dump_command'), null, $plain);
            if (filesize($plain) === 0) {
                throw new RuntimeException('pg_dump no devolvió datos.');
            }
            $relative = trim((string) config('backup.path'), '/').'/'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.tfabak';
            $disk = Storage::disk('local');
            $disk->makeDirectory(dirname($relative));
            BackupCipher::fromConfig()->encryptFile($plain, $disk->path($relative));
            $backup->fill(['file' => $relative, 'bytes' => (int) filesize($disk->path($relative)), 'sha256' => hash_file('sha256', $disk->path($relative)), 'status' => 'ok']);
        } catch (Throwable $e) {
            report($e);
            $backup->error = Str::limit($this->clean($e->getMessage()), 490, '');
        } finally {
            @unlink($plain);
        }
        $backup->save();

        if ($backup->status === 'ok') {
            $this->prune();
        }

        return $backup;
    }

    /** Borra las copias que ya no hay que guardar (archivo y registro). */
    public function prune(): int
    {
        $keep = config('backup.keep');
        $ok = Backup::where('status', 'ok')->orderByDesc('created_at')->orderByDesc('id')->get();
        $automatic = $ok->where('origin', 'automatica');
        $keepIds = $automatic->take($keep['daily'])->pluck('id')
            ->merge($automatic->where('weekly', true)->take($keep['weekly'])->pluck('id'))
            ->merge($ok->where('origin', 'manual')->take($keep['manual'])->pluck('id'));

        $removed = 0;
        foreach ($ok->whereNotIn('id', $keepIds->all()) as $old) {
            $this->delete($old);
            $removed++;
        }
        // Los intentos fallidos se guardan 30 días para el historial.
        Backup::where('status', 'fallo')->where('created_at', '<', now()->subDays(30))->delete();

        return $removed;
    }

    /** Restaura la copia en la base temporal y revisa que tenga las tablas y los datos. */
    public function verify(Backup $backup): Backup
    {
        $database = (string) config('backup.verify_database');
        try {
            $count = $this->restoreInto($backup, $database, privileges: false);
            $backup->fill(['restore_ok' => true, 'restore_detail' => "Se restauró en «{$database}»: {$count['tables']} tablas y {$count['organizations']} organizaciones."]);
        } catch (Throwable $e) {
            report($e);
            $backup->fill(['restore_ok' => false, 'restore_detail' => Str::limit($this->clean($e->getMessage()), 490, '')]);
        }
        // La base de prueba no se queda con una segunda copia de los datos.
        try {
            $this->run($this->command('psql_command', $database), 'DROP SCHEMA IF EXISTS '.$this->schema().' CASCADE;', null);
        } catch (Throwable $e) {
            report($e);
        }
        $backup->restore_tested_at = now();
        $backup->save();

        return $backup;
    }

    /**
     * Restaura una copia en la base indicada: borra su esquema de la aplicación y la copia lo vuelve a crear.
     * La prueba de restauración va sin permisos (--no-privileges): en producción las tablas son de tfa_migrate
     * y el usuario de la aplicación no puede volver a dar sus permisos; para revisar tablas y datos no hacen falta.
     *
     * @return array{tables: int, organizations: int}
     */
    public function restoreInto(Backup $backup, string $database, ?string $file = null, bool $privileges = true): array
    {
        $plain = $this->decrypt($file ?? $this->path($backup));
        try {
            $schema = $this->schema();
            $this->run($this->command('psql_command', $database), "DROP SCHEMA IF EXISTS {$schema} CASCADE;", null);
            $restore = $this->command('restore_command', $database);
            if (! $privileges) {
                $restore[] = '--no-privileges';
            }
            $this->run($restore, $plain, null, true);

            $out = $this->run($this->command('psql_command', $database), "SET app.bypass_rls = 'on'; SELECT (SELECT count(*) FROM information_schema.tables WHERE table_schema = '{$schema}') || ' ' || (SELECT count(*) FROM {$schema}.organizations);", null);
            [$tables, $organizations] = array_map('intval', preg_split('/\s+/', trim(Str::afterLast(trim($out), "\n"))) + [0, 0]);
            if ($tables === 0) {
                throw new RuntimeException('La copia se restauró sin tablas.');
            }

            return ['tables' => $tables, 'organizations' => $organizations];
        } finally {
            @unlink($plain);
        }
    }

    /** Descifra la copia a un archivo temporal (lo borra quien lo pide). */
    public function decrypt(string $encrypted): string
    {
        if (! is_file($encrypted)) {
            throw new RuntimeException('No se encontró el archivo de la copia.');
        }
        $plain = $this->tempFile('restore');
        BackupCipher::fromConfig()->decryptFile($encrypted, $plain);

        return $plain;
    }

    public function path(Backup $backup): string
    {
        if (! $backup->file || $backup->status !== 'ok') {
            throw new RuntimeException('Esa copia no tiene archivo.');
        }

        return Storage::disk('local')->path($backup->file);
    }

    public function delete(Backup $backup): void
    {
        if ($backup->file) {
            Storage::disk('local')->delete($backup->file);
        }
        $backup->delete();
    }

    /**
     * Arma el comando: texto con marcadores separado por espacios (o una lista ya separada).
     *
     * @return list<string>
     */
    public function command(string $key, ?string $database = null): array
    {
        $template = config("backup.$key");
        $parts = is_array($template) ? $template : preg_split('/\s+/', trim((string) $template));
        $c = config('backup.connection');
        $values = ['{host}' => $c['host'], '{port}' => (string) $c['port'], '{user}' => $c['user'], '{db}' => $database ?? $c['database'], '{schema}' => $this->schema()];

        return array_values(array_map(fn ($part) => strtr((string) $part, $values), array_filter($parts, fn ($p) => $p !== '')));
    }

    private function schema(): string
    {
        $schema = (string) config('backup.connection.schema');
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $schema) !== 1) {
            throw new RuntimeException('Nombre de esquema no válido.');
        }

        return $schema;
    }

    /**
     * Ejecuta un comando de PostgreSQL. La contraseña va en PGPASSWORD (nunca en la línea de comandos)
     * y app.bypass_rls permite leer y escribir todas las organizaciones (la copia es de toda la base).
     *
     * @param  list<string>  $command
     */
    private function run(array $command, ?string $input, ?string $outputFile, bool $inputIsFile = false): string
    {
        $process = new Process($command, base_path(), ['PGPASSWORD' => (string) config('backup.connection.password'), 'PGOPTIONS' => '-c app.bypass_rls=on'], null, config('backup.timeout'));
        $inputHandle = null;
        if ($input !== null) {
            $inputHandle = $inputIsFile ? fopen($input, 'rb') : null;
            $process->setInput($inputHandle ?? $input);
        }

        $out = $outputFile ? fopen($outputFile, 'wb') : null;
        $buffer = '';
        $errors = '';
        $process->run(function (string $type, string $data) use ($out, &$buffer, &$errors): void {
            if ($type === Process::ERR) {
                $errors .= $data;
            } elseif ($out) {
                fwrite($out, $data);
            } else {
                $buffer .= $data;
            }
        });
        if ($out) {
            fclose($out);
        }
        if (is_resource($inputHandle)) {
            fclose($inputHandle);
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException(trim($errors) !== '' ? trim($errors) : "El comando terminó con el código {$process->getExitCode()}.");
        }

        return $buffer;
    }

    /** Quita de un mensaje de error cualquier cosa que parezca una contraseña. */
    private function clean(string $message): string
    {
        $password = (string) config('backup.connection.password');

        return $password !== '' ? str_replace($password, '***', $message) : $message;
    }

    private function tempFile(string $prefix): string
    {
        $dir = storage_path('app/private/backups-tmp');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir.'/'.$prefix.'-'.Str::random(16);
    }
}
