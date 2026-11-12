<?php

namespace App\Console\Commands;

use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * S26 (TEC-09): rota APP_KEY en el servidor.
 *  1. Si las firmas todavía usan APP_KEY, copia la APP_KEY actual a SIGNING_KEY (las firmas no cambian).
 *  2. Genera una APP_KEY nueva y deja la vieja en APP_PREVIOUS_KEYS (lo cifrado y las sesiones siguen sirviendo).
 *  3. Vuelve a cargar la configuración y re-cifra todo con la clave nueva (tfa:key-reencrypt).
 */
class KeyRotate extends Command
{
    protected $signature = 'tfa:key-rotate {--force : sin pedir confirmación}';

    protected $description = 'Rota la clave de cifrado (APP_KEY) sin perder datos ni firmas';

    public function handle(): int
    {
        $path = base_path('.env');
        if (! is_writable($path)) {
            $this->error('No se puede escribir backend/.env.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Se cambiará APP_KEY. Antes guarda una copia de backend/.env fuera del servidor. ¿Continuar?')) {
            return self::FAILURE;
        }

        $env = (string) file_get_contents($path);
        $old = (string) config('app.key');
        $new = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        $previous = array_values(array_filter([$old, ...(array) config('app.previous_keys')]));

        $env = self::set($env, 'SIGNING_KEY', (string) config('app.signing_key')); // queda igual a la que firmaba hasta hoy
        $env = self::set($env, 'APP_PREVIOUS_KEYS', implode(',', array_unique($previous)));
        $env = self::set($env, 'APP_KEY', $new);
        file_put_contents($path, $env);
        $this->info('Clave nueva guardada en backend/.env (la anterior queda en APP_PREVIOUS_KEYS).');

        // Otro proceso: lee el .env nuevo (si la configuración estaba en caché, se vuelve a armar).
        $php = PHP_BINARY;
        if (app()->configurationIsCached()) {
            (new Process([$php, 'artisan', 'config:cache'], base_path()))->mustRun();
        }
        $re = new Process([$php, 'artisan', 'tfa:key-reencrypt'], base_path());
        $re->setTimeout(3600)->mustRun();
        $this->line(trim($re->getOutput()));

        app(OrgContext::class)->runAsSystem(function (): void {
            DB::table('platform_settings')->updateOrInsert(['key' => 'key_rotation'], ['value' => json_encode(['at' => now()->toIso8601String()]), 'updated_at' => now()]);
            app(AuditLogger::class)->record('platform.key_rotate', 'Rotó la clave de cifrado del sistema (las firmas no cambian)');
        });
        $this->warn('Reinicia PHP-FPM y la cola para que tomen la clave nueva. Guarda la clave nueva fuera del servidor.');

        return self::SUCCESS;
    }

    /** Cambia (o agrega) una línea VARIABLE=valor del .env. */
    public static function set(string $env, string $name, string $value): string
    {
        $line = $name.'='.$value;
        $count = 0;
        $env = preg_replace_callback('/^'.preg_quote($name, '/').'=.*$/m', fn () => $line, $env, 1, $count) ?? $env;

        return $count ? $env : rtrim($env, "\n")."\n".$line."\n";
    }
}
