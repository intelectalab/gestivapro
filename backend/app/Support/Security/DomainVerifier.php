<?php

namespace App\Support\Security;

use App\Models\SecAsset;
use App\Support\Network\PublicAddress;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * S26 (SEC-16, resto): antes de usar ZAP, el dueño demuestra que controla el sitio.
 *  - Con un registro DNS TXT en el mismo nombre (cada nombre se verifica aparte: `ejemplo.com` no cubre
 *    `qa.ejemplo.com`), o con el archivo https://NOMBRE/.well-known/gestivapro-verificacion.txt.
 *  - Se vuelve a revisar cada 30 días; si falla, ZAP se bloquea hasta verificar de nuevo.
 *  - Los sitios que ya existían antes de S26 tienen 30 días de gracia (domain_grace_until).
 */
class DomainVerifier
{
    public const RECHECK_DAYS = 30;

    public const WELL_KNOWN = '/.well-known/gestivapro-verificacion.txt';

    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $txtResolver = null;

    /** @param  (Closure(string): list<string>)|null  $resolver  en las pruebas, registros TXT falsos */
    public static function resolveTxtUsing(?Closure $resolver): void
    {
        self::$txtResolver = $resolver;
    }

    public static function newToken(): string
    {
        return 'gestivapro-verificacion='.Str::lower(Str::random(32));
    }

    public static function host(SecAsset $asset): string
    {
        return $asset->kind === 'servidor' ? strtolower(trim((string) $asset->ref, '[]')) : strtolower((string) parse_url($asset->ref, PHP_URL_HOST));
    }

    /** ¿ZAP puede usarse hoy con este activo? */
    public static function allowsScan(SecAsset $asset): bool
    {
        if (! in_array($asset->kind, SecAsset::NEEDS_LETTER, true)) {
            return true;
        }
        $verified = $asset->domain_verified_at !== null && ($asset->domain_checked_at ?? $asset->domain_verified_at)->gt(now()->subDays(self::RECHECK_DAYS + 5));

        return $verified || ($asset->domain_grace_until !== null && ! $asset->domain_grace_until->isPast());
    }

    /** Por qué no (o null si se puede). */
    public static function problem(SecAsset $asset): ?string
    {
        if (self::allowsScan($asset)) {
            return null;
        }

        if ($asset->kind === 'servidor') {
            return $asset->domain_error && $asset->domain_checked_at
                ? 'La verificación del servidor falló ('.$asset->domain_error.'): no se revisa desde fuera hasta verificar de nuevo.'
                : 'Falta verificar que el servidor es tuyo (registro DNS TXT o archivo en /.well-known/): sin eso no se revisa desde fuera.';
        }

        return $asset->domain_error && $asset->domain_checked_at
            ? 'La verificación del dominio falló ('.$asset->domain_error.'): ZAP está bloqueado hasta verificar de nuevo.'
            : 'Falta verificar el dominio del sitio (registro DNS TXT o archivo en /.well-known/): sin eso no se usa ZAP.';
    }

    /**
     * Revisa el dominio ahora y guarda el resultado.
     *
     * @return array{ok: bool, method: string|null, error: string|null}
     */
    public function check(SecAsset $asset): array
    {
        $asset->domain_token ??= self::newToken();
        $host = self::host($asset);
        $result = ['ok' => false, 'method' => null, 'error' => null];

        if ($host === '' || ($internal = PublicAddress::scanTargetProblem($asset->targetUrl())) !== null) {
            $result['error'] = $internal ?? 'la dirección no tiene nombre de servidor';
        } elseif (! filter_var($host, FILTER_VALIDATE_IP) && $this->dnsHasToken($host, $asset->domain_token)) {
            $result = ['ok' => true, 'method' => 'dns', 'error' => null];
        } elseif ($this->fileHasToken($host, $asset->domain_token, $asset->kind === 'servidor')) {
            $result = ['ok' => true, 'method' => 'archivo', 'error' => null];
        } else {
            $result['error'] = 'no se encontró el código ni en el DNS TXT de '.$host.' ni en '.self::WELL_KNOWN;
        }

        $asset->forceFill([
            'domain_checked_at' => now(),
            'domain_error' => $result['error'] ? Str::limit($result['error'], 250) : null,
            'domain_method' => $result['method'] ?? $asset->domain_method,
            'domain_verified_at' => $result['ok'] ? ($asset->domain_verified_at && $asset->domain_error === null ? $asset->domain_verified_at : now()) : null,
        ])->save();

        return $result;
    }

    private function dnsHasToken(string $host, string $token): bool
    {
        $records = self::$txtResolver
            ? (self::$txtResolver)($host)
            : array_map(fn (array $r) => (string) ($r['txt'] ?? implode('', $r['entries'] ?? [])), @dns_get_record($host, DNS_TXT) ?: []);

        return collect($records)->contains(fn (string $txt) => trim($txt, ' "') === $token);
    }

    /**
     * Un servidor puede no tener un certificado a su nombre (o ser una IP): se prueba https sin revisar el certificado y
     * luego http. El código no es secreto: solo demuestra que quien lo puso controla el servidor (D-SRV-4).
     */
    private function fileHasToken(string $host, string $token, bool $server = false): bool
    {
        $target = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$host}]" : $host;
        foreach ($server ? ['https', 'http'] : ['https'] as $scheme) {
            try {
                $response = Http::withOptions(['allow_redirects' => false, 'verify' => ! $server])->timeout(10)->connectTimeout(5)
                    ->withHeaders(['User-Agent' => 'GestivaPro-Verificacion'])->get($scheme.'://'.$target.self::WELL_KNOWN);
                if ($response->successful() && str_contains(substr($response->body(), 0, 1000), $token)) {
                    return true;
                }
            } catch (Throwable) {
                // se prueba la siguiente forma
            }
        }

        return false;
    }
}
