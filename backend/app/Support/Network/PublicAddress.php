<?php

namespace App\Support\Network;

use Closure;

/**
 * Revisa que una dirección a la que Sello de Software se conecta (webhooks, SMTP propio) sea pública:
 * así nadie puede usar el sistema para llegar a la red interna del servidor (SSRF).
 * En las pruebas se puede cambiar cómo se resuelven los nombres.
 */
class PublicAddress
{
    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /** @param  (Closure(string): list<string>)|null  $resolver */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function isPublicHost(string $host): bool
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []);
        }

        return $ips !== [] && collect($ips)->every(fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
    }

    /** Por qué no se acepta la dirección de un webhook (o null si está bien). */
    public static function webhookProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return 'La dirección debe empezar con https://';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'La dirección no puede llevar usuario ni contraseña.';
        }
        if (isset($parts['port']) && ! in_array((int) $parts['port'], [443, 8443], true)) {
            return 'Usa el puerto 443 (el normal de https).';
        }
        if (! self::isPublicHost($parts['host'])) {
            return 'Esa dirección no es pública (o no existe). Por seguridad no se envían avisos a redes internas.';
        }

        return null;
    }
}
