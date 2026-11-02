<?php

namespace App\Support\Mail;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Correo general de la plataforma (decisiones C-1 a C-6 del 02/11/2026): lo configura el superadministrador en
 * Plataforma › Correo y lo usan todos los correos del sistema y las organizaciones que eligen «el correo de la
 * plataforma». Se guarda en platform_settings con la clave cifrada (APP_KEY), que nunca vuelve al navegador.
 * Sin configuración en la pantalla se usa el del .env (C-2), así una instalación nueva puede enviar desde el inicio.
 * El estado (último envío correcto y último error) va aparte, sin cifrar, para no reescribir la clave en cada correo.
 */
class PlatformMail
{
    public const KEY = 'mail_platform';

    public const STATUS = 'mail_platform_status';

    /** Valores que llena el botón «Elastic Email» (como el ERP de cursos). */
    public const ELASTIC = ['host' => 'smtp.elasticemail.com', 'port' => 2525, 'encryption' => 'tls'];

    public const DEFAULTS = ['host' => null, 'port' => 2525, 'encryption' => 'tls', 'username' => null, 'password' => null, 'from_address' => null, 'from_name' => 'Sello de Software'];

    /** @return array<string, mixed> con la clave ya descifrada (solo para el servidor) */
    public static function settings(): array
    {
        $stored = json_decode((string) DB::table('platform_settings')->where('key', self::KEY)->value('value'), true) ?: [];
        $values = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        if (filled($values['password'])) {
            try {
                $values['password'] = Crypt::decryptString((string) $values['password']);
            } catch (Throwable) {
                $values['password'] = null; // cambió APP_KEY: hay que volver a pegar la clave
            }
        }

        return $values;
    }

    /** Hay correo configurado en la pantalla (si no, manda el .env). */
    public static function configured(?array $settings = null): bool
    {
        $s = $settings ?? self::settings();

        return filled($s['host']) && filled($s['from_address']);
    }

    /**
     * Guarda los datos. Una clave vacía conserva la que había.
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(array $values, ?int $userId): void
    {
        $stored = self::merge($values);
        if (filled($stored['password'])) {
            $stored['password'] = Crypt::encryptString((string) $stored['password']);
        }
        DB::table('platform_settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($stored), 'updated_by' => $userId, 'updated_at' => now()]);
    }

    /**
     * Los datos que se probarían o guardarían: lo nuevo sobre lo guardado (la clave vacía conserva la guardada).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function merge(array $values): array
    {
        $current = self::settings();
        foreach ($values as $field => $value) {
            if (! array_key_exists($field, self::DEFAULTS) || ($field === 'password' && blank($value))) {
                continue;
            }
            $current[$field] = $value;
        }

        return $current;
    }

    public static function forget(): void
    {
        DB::table('platform_settings')->where('key', self::KEY)->delete();
    }

    /**
     * Lo que puede ver el navegador: sin la clave (solo si está guardada y sus últimos 4 caracteres), de dónde sale
     * el correo que se usa hoy y el estado.
     *
     * @return array<string, mixed>
     */
    public static function public(): array
    {
        $values = self::settings();
        $secret = (string) ($values['password'] ?? '');
        $values['password'] = $secret === '' ? null : ['saved' => true, 'last4' => mb_substr($secret, -4)];

        return [
            'settings' => $values,
            'source' => self::configured() ? 'pantalla' : 'env',
            'env' => ['host' => config('mail.mailers.smtp.host'), 'from_address' => config('mail.from.address'), 'has_password' => filled(config('mail.mailers.smtp.password'))],
            'status' => self::status(),
        ];
    }

    /**
     * Configuración del transporte SMTP para Mail::build() (prueba) o para el correo por defecto.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    public static function transport(array $s): array
    {
        return [
            'transport' => 'smtp',
            'scheme' => $s['encryption'] === 'ssl' ? 'smtps' : 'smtp',
            'host' => $s['host'],
            'port' => (int) $s['port'],
            'username' => $s['username'] ?: null,
            'password' => $s['password'] ?: null,
            'timeout' => 15,
        ];
    }

    /**
     * Pone el correo de la pantalla como correo por defecto. Se llama al crear el gestor de correo (una vez por
     * proceso; la cola se reinicia cada minuto). Si la base no responde, sigue el del .env.
     */
    public static function apply(): void
    {
        try {
            $s = self::settings();
        } catch (Throwable) {
            return;
        }
        if (! self::configured($s)) {
            return;
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => array_merge((array) config('mail.mailers.smtp'), self::transport($s)),
            'mail.from.address' => $s['from_address'],
            'mail.from.name' => $s['from_name'] ?: config('app.name'),
        ]);
    }

    /** @return array{last_ok_at: ?string, last_error: ?string, last_error_at: ?string} */
    public static function status(): array
    {
        $stored = json_decode((string) DB::table('platform_settings')->where('key', self::STATUS)->value('value'), true) ?: [];

        return array_merge(['last_ok_at' => null, 'last_error' => null, 'last_error_at' => null], $stored);
    }

    public static function recordSent(): void
    {
        self::putStatus(['last_ok_at' => now()->toIso8601String()]);
    }

    public static function recordError(string $message): void
    {
        // Sin correos de personas en el mensaje guardado.
        $clean = mb_substr((string) preg_replace('/\S+@\S+/', '[correo]', $message), 0, 300);
        self::putStatus(['last_error' => $clean, 'last_error_at' => now()->toIso8601String()]);
    }

    /** @param  array<string, string>  $changes */
    private static function putStatus(array $changes): void
    {
        try {
            DB::table('platform_settings')->updateOrInsert(['key' => self::STATUS], ['value' => json_encode(array_merge(self::status(), $changes)), 'updated_at' => now()]);
        } catch (Throwable) {
            // El estado es informativo: nunca debe impedir un envío.
        }
    }
}
