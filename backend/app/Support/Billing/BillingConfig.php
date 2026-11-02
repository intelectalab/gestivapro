<?php

namespace App\Support\Billing;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cuentas de cobro y facturación de la plataforma (decisiones del 01/11/2026, como las pasarelas de
 * plataforma del ERP de cursos): las conecta el superadministrador en Plataforma › Negocio y planes ›
 * Cobros y facturación. Se guardan en platform_settings con las claves cifradas (APP_KEY) y nunca vuelven
 * al navegador: solo «guardada» y los últimos 4 caracteres. Cada instalación (SaaS o dedicada) tiene las suyas.
 *
 *  - mercadopago: activa, access_token, public_key, webhook_secret y la cuenta que respondió Mercado Pago.
 *  - mifact: activa (apagada de fábrica), token, dirección del servicio, emisor y series.
 */
class BillingConfig
{
    public const MP = 'billing_mercadopago';

    public const MIFACT = 'billing_mifact';

    /** Campos que se guardan cifrados. */
    public const SECRETS = ['access_token', 'webhook_secret', 'token'];

    public const MP_DEFAULTS = ['enabled' => false, 'access_token' => null, 'public_key' => null, 'webhook_secret' => null, 'account' => null, 'transfer_instructions' => ''];

    public const MIFACT_DEFAULTS = [
        'enabled' => false,
        'token' => null,
        'base_url' => 'https://demo.mifact.net.pe/api/invoiceService.svc/',
        'issuer_ruc' => null, 'issuer_name' => null, 'issuer_trade_name' => 'Sello de Software', 'issuer_address' => null, 'issuer_ubigeo' => '150101',
        'series_factura' => 'F001', 'series_boleta' => 'B001', 'series_nota_factura' => 'FC01', 'series_nota_boleta' => 'BC01',
        'first_number' => 1,
    ];

    /** @return array<string, mixed> con las claves ya descifradas (solo para el servidor) */
    public static function mercadoPago(): array
    {
        return self::read(self::MP, self::MP_DEFAULTS);
    }

    /** @return array<string, mixed> */
    public static function mifact(): array
    {
        return self::read(self::MIFACT, self::MIFACT_DEFAULTS);
    }

    public static function paymentsOn(): bool
    {
        $mp = self::mercadoPago();

        return (bool) $mp['enabled'] && filled($mp['access_token']);
    }

    /** Facturación electrónica activa: solo entonces se crean y numeran comprobantes. */
    public static function invoicingOn(): bool
    {
        $m = self::mifact();

        return (bool) $m['enabled'] && filled($m['token']) && filled($m['issuer_ruc']);
    }

    /**
     * Guarda los cambios. Un secreto vacío o nulo conserva el que había (como «Déjelo vacío para conservarlo»).
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(string $key, array $values, ?int $userId): void
    {
        $defaults = $key === self::MP ? self::MP_DEFAULTS : self::MIFACT_DEFAULTS;
        $current = self::read($key, $defaults);
        foreach ($values as $field => $value) {
            if (! array_key_exists($field, $defaults)) {
                continue;
            }
            if (in_array($field, self::SECRETS, true) && ($value === null || $value === '')) {
                continue;
            }
            $current[$field] = $value;
        }
        $stored = $current;
        foreach (self::SECRETS as $field) {
            if (array_key_exists($field, $stored) && filled($stored[$field])) {
                $stored[$field] = Crypt::encryptString((string) $stored[$field]);
            }
        }
        DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($stored), 'updated_by' => $userId, 'updated_at' => now()]);
    }

    public static function forget(string $key): void
    {
        DB::table('platform_settings')->where('key', $key)->delete();
    }

    /**
     * Lo que puede ver el navegador: sin claves, solo si están guardadas y sus últimos 4 caracteres.
     *
     * @return array<string, mixed>
     */
    public static function public(string $key): array
    {
        $values = $key === self::MP ? self::mercadoPago() : self::mifact();
        foreach (self::SECRETS as $field) {
            if (array_key_exists($field, $values)) {
                $secret = (string) ($values[$field] ?? '');
                $values[$field] = $secret === '' ? null : ['saved' => true, 'last4' => mb_substr($secret, -4)];
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function read(string $key, array $defaults): array
    {
        $stored = json_decode((string) DB::table('platform_settings')->where('key', $key)->value('value'), true) ?: [];
        $values = array_merge($defaults, array_intersect_key($stored, $defaults));
        foreach (self::SECRETS as $field) {
            if (array_key_exists($field, $values) && filled($values[$field])) {
                try {
                    $values[$field] = Crypt::decryptString((string) $values[$field]);
                } catch (Throwable) {
                    $values[$field] = null; // cambió APP_KEY: hay que volver a pegar la clave
                }
            }
        }

        return $values;
    }
}
