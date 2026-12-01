<?php

namespace App\Support\Ops;

use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * S26 (TEC-09): rotar la clave de cifrado (APP_KEY).
 *  - Las firmas (despliegues, códigos de recuperación y de ingreso, formularios públicos, registro y la
 *    clave de las copias sin BACKUP_KEY) usan SIGNING_KEY, que nunca se rota (decisión S26-1).
 *  - Al rotar, la clave vieja pasa a APP_PREVIOUS_KEYS: lo cifrado y las sesiones se siguen leyendo.
 *  - Después se vuelve a cifrar todo con la clave nueva, por lotes. Cada valor cifrado se reconoce por su forma.
 */
class KeyRotation
{
    /** Columnas cifradas una por una. */
    public const COLUMNS = [
        ['repositories', 'token_encrypted'],
        ['repositories', 'hook_secret_encrypted'],
        ['user_mfa', 'secret_encrypted', 'user_id'],
        ['webhooks', 'secret_encrypted'],
        ['sec_assets', 'secret_encrypted'],
        ['ai_providers', 'api_key_encrypted'], // S30
        ['ai_security_providers', 'api_key_encrypted'], // S38 (tabla sin uso desde la corrección del 01/12; se cubre igual)
        ['ai_profiles', 'auth_header_encrypted'], // S34
        ['zap_auth_profiles', 'users_encrypted'], // S35
    ];

    /** Tablas de ajustes en JSON con valores cifrados adentro. */
    public const JSON_TABLES = ['org_settings', 'platform_settings'];

    public function __construct(private readonly OrgContext $context) {}

    /** ¿Las firmas ya usan una clave propia, distinta de la de cifrado? */
    public static function signingKeyIsSeparate(): bool
    {
        return (string) config('app.signing_key') !== (string) config('app.key');
    }

    /**
     * Cuenta los valores cifrados: con la clave actual, con una anterior y los que no se pueden leer.
     *
     * @return array{current: int, previous: int, unreadable: int}
     */
    public function status(): array
    {
        $counts = ['current' => 0, 'previous' => 0, 'unreadable' => 0];
        $this->walk(function (string $value) use (&$counts): ?string {
            $counts[$this->state($value)]++;

            return null;
        });

        return $counts;
    }

    /** Vuelve a cifrar con la clave actual lo que esté cifrado con una anterior. Devuelve cuántos cambió. */
    public function reencrypt(): int
    {
        $changed = 0;
        $this->walk(function (string $value) use (&$changed): ?string {
            if ($this->state($value) !== 'previous') {
                return null;
            }
            $changed++;

            return $this->current()->encryptString(app('encrypter')->decryptString($value));
        });

        return $changed;
    }

    /** current | previous | unreadable */
    private function state(string $value): string
    {
        try {
            $this->current()->decryptString($value);

            return 'current';
        } catch (DecryptException) {
            try {
                app('encrypter')->decryptString($value); // prueba también las claves anteriores

                return 'previous';
            } catch (DecryptException) {
                return 'unreadable';
            }
        }
    }

    private function current(): Encrypter
    {
        $key = (string) config('app.key');
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;

        return new Encrypter($raw, (string) config('app.cipher'));
    }

    /** ¿Tiene la forma de un valor cifrado por Laravel (iv, value, mac)? */
    public static function looksEncrypted(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) < 40) {
            return false;
        }
        $json = json_decode((string) base64_decode($value, true), true);

        return is_array($json) && isset($json['iv'], $json['value'], $json['mac']);
    }

    /**
     * Recorre cada valor cifrado. Si $fn devuelve un texto, ese valor se reemplaza.
     *
     * @param  callable(string): ?string  $fn
     */
    private function walk(callable $fn): void
    {
        $this->context->runAsSystem(function () use ($fn): void {
            foreach (self::COLUMNS as $target) {
                [$table, $column] = $target;
                $pk = $target[2] ?? 'id';
                DB::table($table)->whereNotNull($column)->orderBy($pk)->chunkById(200, function ($rows) use ($table, $column, $pk, $fn): void {
                    foreach ($rows as $row) {
                        if (self::looksEncrypted($row->{$column}) && ($new = $fn($row->{$column})) !== null) {
                            DB::table($table)->where($pk, $row->{$pk})->update([$column => $new]);
                        }
                    }
                }, $pk);
            }
            foreach (self::JSON_TABLES as $table) {
                $pk = $table === 'platform_settings' ? 'key' : 'id';
                foreach (DB::table($table)->get([$pk, 'value']) as $row) {
                    $data = json_decode((string) $row->value, true);
                    if (! is_array($data)) {
                        continue;
                    }
                    $dirty = false;
                    array_walk_recursive($data, function (&$v) use ($fn, &$dirty): void {
                        if (self::looksEncrypted($v) && ($new = $fn($v)) !== null) {
                            $v = $new;
                            $dirty = true;
                        }
                    });
                    if ($dirty) {
                        DB::table($table)->where($pk, $row->{$pk})->update(['value' => json_encode($data)]);
                    }
                }
            }
        });
    }
}
