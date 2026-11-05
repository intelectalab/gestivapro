<?php

namespace App\Support\Ops;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registro de errores de la aplicación (S5 · F4) para Plataforma › Copias y salud.
 * Agrupa por clase, archivo y línea, y guarda un mensaje sin datos: se quitan textos entre comillas,
 * correos, números largos y las consultas SQL. Nunca debe romper nada: si la base está caída, no hace nada.
 */
class ErrorLog
{
    private static bool $writing = false;

    /** Al llegar a 10 veces en el día, un error pasa a ser incidente de la plataforma (S9-3). */
    public const REPEATED = 10;

    public static function capture(Throwable $e): void
    {
        if (self::$writing) {
            return;
        }
        self::$writing = true;
        try {
            $file = Str::after(str_replace('\\', '/', $e->getFile()), str_replace('\\', '/', base_path()).'/');
            $hash = self::hash($e);
            $now = now();
            DB::statement(
                'INSERT INTO error_events (hash, level, class, message, file, line, count, first_at, last_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)
                 ON CONFLICT (hash) DO UPDATE SET count = error_events.count + 1, last_at = EXCLUDED.last_at, message = EXCLUDED.message',
                [$hash, 'error', Str::limit($e::class, 190, ''), self::message($e), Str::limit($file, 255, ''), $e->getLine(), $now, $now],
            );
        } catch (Throwable) {
            // Sin base no se puede registrar; queda el archivo de log diario.
        } finally {
            self::$writing = false;
        }
    }

    /** Código corto que ve la persona cuando algo falla (el mismo que en Errores recientes). */
    public static function reference(Throwable $e): string
    {
        return self::code(self::hash($e));
    }

    public static function code(string $hash): string
    {
        return 'E-'.strtoupper(substr($hash, 0, 6));
    }

    private static function hash(Throwable $e): string
    {
        $file = Str::after(str_replace('\\', '/', $e->getFile()), str_replace('\\', '/', base_path()).'/');

        return sha1($e::class.'|'.$file.'|'.$e->getLine());
    }

    public static function message(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return 'Error de base de datos (SQLSTATE '.($e->errorInfo[0] ?? $e->getCode()).')';
        }
        $message = $e->getMessage();
        $message = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[correo]', $message) ?? '';
        $message = preg_replace('/(["\'«`]).*?(["\'»`])/u', '[texto]', $message) ?? '';
        $message = preg_replace('/\b\d{4,}\b/', '[número]', $message) ?? '';
        $message = preg_replace('/\b[0-9a-f]{20,}\b/i', '[código]', $message) ?? '';

        return Str::limit(trim($message) !== '' ? trim($message) : 'Sin mensaje', 480);
    }
}
