<?php

namespace App\Support\Network;

use Closure;

/**
 * Revisa que una dirección a la que GestivaPro se conecta (webhooks, SMTP propio) sea pública:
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

        return $ips !== [] && collect($ips)->every(fn (string $ip) => self::isPublicIp($ip));
    }

    /**
     * Una IP es pública si no es privada, reservada, local, de enlace local (incluida la metadata de la
     * nube, 169.254.169.254) ni CGNAT (100.64.0.0/10). Las IPv6 que llevan una IPv4 dentro se revisan por esa IPv4.
     */
    public static function isPublicIp(string $ip): bool
    {
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);

            // CGNAT 100.64.0.0/10 y 192.0.0.0/24 (asignaciones especiales).
            return ! (($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000) || ($long & 0xFFFFFF00) === ip2long('192.0.0.0'));
        }
        $lower = strtolower($ip);

        // IPv6: enlace local (fe80::/10), únicas locales (fc00::/7) y NAT64 con IPv4 dentro.
        return ! (str_starts_with($lower, 'fe8') || str_starts_with($lower, 'fe9') || str_starts_with($lower, 'fea') || str_starts_with($lower, 'feb')
            || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd') || str_starts_with($lower, '64:ff9b:'));
    }

    /**
     * S25 (SEC-16, primera parte): por qué no se escanea una dirección web o API (o null si se puede).
     * Se rechaza si es un nombre local o si resuelve a una IP interna. Un nombre que todavía no
     * existe se acepta al registrar; el runner lo vuelve a revisar antes de ZAP.
     */
    public static function scanTargetProblem(string $url, bool $mustResolve = false, bool $resolve = true): ?string
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return 'La dirección no tiene un nombre de servidor.';
        }
        $internal = 'Esa dirección es interna (red privada, la propia máquina o la nube por dentro). Por seguridad solo se escanean sitios públicos.';
        if ($host === 'localhost' || preg_match('/\.(localhost|local|internal|lan|home|intranet|corp)$/', $host) || ! str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)) {
            return $internal;
        }
        if (! $resolve && ! filter_var($host, FILTER_VALIDATE_IP)) {
            return null; // sin consultar el DNS (listados): solo nombres locales e IP escritas
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolver ? (self::$resolver)($host) : self::resolveAll($host));
        if ($ips === []) {
            return $mustResolve ? 'Ese nombre no existe (no se encontró su dirección).' : null;
        }

        return collect($ips)->every(fn (string $ip) => self::isPublicIp($ip)) ? null : $internal;
    }

    /** @return list<string> IPv4 e IPv6 del nombre. */
    private static function resolveAll(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
            if (! empty($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }

        return array_values(array_unique($ips));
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
