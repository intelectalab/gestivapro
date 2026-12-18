<?php

namespace App\Support\Security;

use App\Models\SecAsset;
use Illuminate\Support\Facades\Crypt;

/**
 * D-SSH-1 a D-SSH-7 · Revisión de un servidor desde dentro por SSH.
 *  - El acceso (usuario, puerto y llave o contraseña) se guarda cifrado en el activo y solo lo recibe el runner de
 *    servidores mientras dura el trabajo. Nunca root.
 *  - La huella del servidor se confirma la primera vez («Probar conexión»); si cambia, la revisión se detiene.
 *  - En el servidor solo corren comandos fijos y sin privilegios: Lynis (se copia y se borra) y la lectura de la lista
 *    de paquetes del sistema, que Trivy revisa en el runner. Nada se instala ni necesita internet en el servidor.
 * En meta: «ssh» (usuario, puerto y forma, sin secretos), «ssh_host» (huella confirmada) y «ssh_pending» (lo que vio la
 * última prueba de conexión, por confirmar).
 */
class ServerSsh
{
    /** Runner que sabe revisar por SSH. */
    public const RUNNER_VERSION = '1.5.0';

    /** Usuarios que nunca se aceptan: la revisión no necesita privilegios. */
    public const FORBIDDEN_USERS = ['root', 'admin', 'administrator', 'toor'];

    public const KEY_TYPES = ['ssh-ed25519', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521', 'ssh-rsa'];

    /** Reglas para guardar el acceso. */
    public static function rules(): array
    {
        return [
            'user' => ['required', 'string', 'regex:/^[a-z_][a-z0-9_-]{0,31}$/'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'method' => ['required', 'in:llave,contrasena'],
            'private_key' => ['required_if:method,llave', 'nullable', 'string', 'max:10000'],
            'password' => ['required_if:method,contrasena', 'nullable', 'string', 'min:8', 'max:200'],
        ] + self::confirmRules();
    }

    /** Confirmar que es la persona: el código si tiene segundo factor; si no, la contraseña de su cuenta. */
    public static function confirmRules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:20'],
            'account_password' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** Por qué no sirve una llave (o null si sirve). */
    public static function keyProblem(string $key): ?string
    {
        $key = trim(str_replace("\r\n", "\n", $key));
        if (! preg_match('/^-----BEGIN (OPENSSH|RSA|EC) PRIVATE KEY-----\n[\s\S]+\n-----END \1 PRIVATE KEY-----$/', $key)) {
            return 'Pega la llave privada completa, desde «-----BEGIN … PRIVATE KEY-----» hasta «-----END … PRIVATE KEY-----».';
        }
        if (str_contains($key, 'ENCRYPTED') || str_contains($key, 'Proc-Type: 4,ENCRYPTED')) {
            return 'La llave tiene frase de paso: crea una llave solo para GestivaPro, sin frase (ssh-keygen -t ed25519 -N "").';
        }

        return null;
    }

    /** @param  array{user: string, port?: int|null, method: string, private_key?: string|null, password?: string|null}  $data */
    public static function save(SecAsset $asset, array $data): void
    {
        $secret = ['user' => $data['user'], 'port' => (int) ($data['port'] ?? 22), 'method' => $data['method']]
            + ($data['method'] === 'llave' ? ['private_key' => trim(str_replace("\r\n", "\n", (string) $data['private_key']))."\n"] : ['password' => (string) $data['password']]);
        $meta = (array) ($asset->meta ?? []);
        $meta['ssh'] = ['user' => $secret['user'], 'port' => $secret['port'], 'method' => $secret['method'], 'saved_at' => now()->toIso8601String()];
        $asset->forceFill(['secret_encrypted' => Crypt::encryptString((string) json_encode($secret)), 'meta' => $meta])->save();
    }

    public static function remove(SecAsset $asset): void
    {
        $meta = (array) ($asset->meta ?? []);
        unset($meta['ssh'], $meta['ssh_pending']); // la huella confirmada se conserva: es del servidor, no del acceso
        $asset->forceFill(['secret_encrypted' => null, 'meta' => $meta])->save();
    }

    public static function hasAccess(SecAsset $asset): bool
    {
        return $asset->kind === 'servidor' && $asset->secret_encrypted !== null && isset($asset->meta['ssh']);
    }

    /** @return array<string, mixed>|null el acceso descifrado, solo para el trabajo del runner */
    public static function secret(SecAsset $asset): ?array
    {
        return self::hasAccess($asset) ? json_decode(Crypt::decryptString((string) $asset->secret_encrypted), true) : null;
    }

    /** Por qué no se puede revisar por SSH (o null si se puede). */
    public static function problem(SecAsset $asset): ?string
    {
        return match (true) {
            ! self::hasAccess($asset) => 'Para revisar desde dentro por SSH, guarda el acceso al servidor (Activos › Acceso SSH).',
            empty($asset->meta['ssh_host']['key']) => 'Prueba la conexión SSH y confirma la huella del servidor antes de revisarlo desde dentro.',
            default => null,
        };
    }

    /** Lo que ve la pantalla (sin secretos). @return array<string, mixed>|null */
    public static function row(SecAsset $asset): ?array
    {
        if ($asset->kind !== 'servidor') {
            return null;
        }
        $ssh = (array) ($asset->meta['ssh'] ?? []);
        $host = (array) ($asset->meta['ssh_host'] ?? []);
        $pending = (array) ($asset->meta['ssh_pending'] ?? []);

        return [
            'has' => self::hasAccess($asset),
            'user' => $ssh['user'] ?? null, 'port' => $ssh['port'] ?? 22, 'method' => $ssh['method'] ?? null,
            'fingerprint' => $host['fingerprint'] ?? null, 'confirmed_at' => $host['confirmed_at'] ?? null,
            'pending' => $pending === [] ? null : array_intersect_key($pending, array_flip(['fingerprint', 'key_type', 'connected', 'user', 'os', 'error', 'at', 'changed'])),
        ];
    }

    /**
     * Guarda lo que vio la prueba de conexión del runner. La huella queda por confirmar; si ya había una confirmada y es
     * otra, se marca «changed» (la revisión por SSH sigue detenida hasta que una persona confirme la nueva).
     *
     * @param  array<string, mixed>  $test
     */
    public static function recordTest(SecAsset $asset, array $test): void
    {
        $key = trim((string) ($test['host_key'] ?? ''));
        $parts = explode(' ', $key);
        $valid = count($parts) >= 2 && in_array($parts[0], self::KEY_TYPES, true) && preg_match('/^[A-Za-z0-9+\/]+={0,3}$/', $parts[1]) === 1;
        $fingerprint = $valid ? 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode($parts[1], true), true)), '=') : null;
        $confirmed = $asset->meta['ssh_host']['fingerprint'] ?? null;
        $meta = (array) ($asset->meta ?? []);
        $meta['ssh_pending'] = [
            'key' => $valid ? $parts[0].' '.$parts[1] : null,
            'key_type' => $valid ? $parts[0] : null,
            'fingerprint' => $fingerprint,
            'connected' => (bool) ($test['connected'] ?? false),
            'user' => mb_substr((string) ($test['user'] ?? ''), 0, 40) ?: null,
            'os' => mb_substr((string) ($test['os'] ?? ''), 0, 120) ?: null,
            'error' => mb_substr((string) ($test['error'] ?? ''), 0, 300) ?: ($valid ? null : 'El servidor no entregó una llave de host válida.'),
            'changed' => $confirmed !== null && $fingerprint !== null && $confirmed !== $fingerprint,
            'at' => now()->toIso8601String(),
        ];
        $asset->forceFill(['meta' => $meta])->save();
    }

    /** Confirma la huella que vio la última prueba (debe ser la que la persona tiene en pantalla). */
    public static function confirm(SecAsset $asset, string $fingerprint, string $by): ?string
    {
        $pending = (array) ($asset->meta['ssh_pending'] ?? []);
        if (empty($pending['key']) || ($pending['fingerprint'] ?? null) !== $fingerprint) {
            return 'Esa no es la huella de la última prueba de conexión: vuelve a probar la conexión.';
        }
        if (! ($pending['connected'] ?? false)) {
            return 'La última prueba no pudo entrar al servidor: revisa el acceso y vuelve a probar antes de confirmar.';
        }
        $meta = (array) ($asset->meta ?? []);
        $meta['ssh_host'] = ['key' => $pending['key'], 'fingerprint' => $fingerprint, 'confirmed_at' => now()->toIso8601String(), 'confirmed_by' => $by];
        unset($meta['ssh_pending']);
        $asset->forceFill(['meta' => $meta])->save();

        return null;
    }
}
