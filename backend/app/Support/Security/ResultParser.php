<?php

namespace App\Support\Security;

use Illuminate\Support\Str;

/**
 * Lee los archivos de resultados de los motores y los convierte en hallazgos con la misma forma:
 *  - SARIF 2.1 (Opengrep/Semgrep, Gitleaks, Trivy y otros);
 *  - JSON de Trivy y JSON de ZAP;
 *  - CycloneDX y SPDX (inventario de componentes): se guardan y se cuentan; se muestran en S10.
 * Nunca guarda un secreto: lo que encuentra Gitleaks (o el escáner de secretos de Trivy) queda oculto.
 */
class ResultParser
{
    public const FORMATS = ['sarif', 'trivy', 'zap', 'cyclonedx', 'spdx'];

    private const SEVERITY_WORDS = ['critical' => 'critica', 'high' => 'alta', 'medium' => 'media', 'moderate' => 'media', 'low' => 'baja', 'info' => 'baja', 'informational' => 'baja', 'unknown' => 'baja', 'negligible' => 'baja'];

    /**
     * Reconoce el formato por su contenido (no por el nombre del archivo).
     *
     * @return array{format: string, data: array<string, mixed>}
     */
    public static function detect(string $content): array
    {
        $data = json_decode($content, true, 256);
        if (! is_array($data)) {
            throw new ParseException('El archivo no es un JSON válido.');
        }

        $format = match (true) {
            isset($data['runs']) && is_array($data['runs']) && (str_contains((string) ($data['$schema'] ?? ''), 'sarif') || ($data['version'] ?? null) === '2.1.0') => 'sarif',
            isset($data['Results']) || (isset($data['SchemaVersion']) && isset($data['ArtifactName'])) => 'trivy',
            isset($data['site']) && (isset($data['@programName']) || isset($data['@version'])) => 'zap',
            ($data['bomFormat'] ?? null) === 'CycloneDX' => 'cyclonedx',
            isset($data['spdxVersion']) => 'spdx',
            default => null,
        };
        if ($format === null) {
            throw new ParseException('No reconocemos el formato. Se aceptan SARIF 2.1, JSON de Trivy, JSON de ZAP, CycloneDX y SPDX.');
        }

        return ['format' => $format, 'data' => $data];
    }

    /**
     * Quita los secretos del archivo original antes de guardarlo: en SARIF de Gitleaks (o resultados
     * marcados como secreto) se borran el fragmento y las propiedades; en Trivy, «Match» y «Code» de Secrets.
     * Si el archivo no es JSON, se devuelve igual (el proceso lo marcará como inválido).
     */
    public static function redact(string $content): string
    {
        $data = json_decode($content, true, 256);
        if (! is_array($data)) {
            return $content;
        }
        $changed = false;

        foreach ($data['runs'] ?? [] as $i => $run) {
            $isGitleaks = str_contains(strtolower((string) ($run['tool']['driver']['name'] ?? '')), 'gitleaks');
            foreach ($run['results'] ?? [] as $j => $r) {
                $tags = array_map('strtolower', array_map('strval', $r['properties']['tags'] ?? []));
                if (! $isGitleaks && ! in_array('secret', $tags, true)) {
                    continue;
                }
                foreach ($r['locations'] ?? [] as $k => $loc) {
                    unset($data['runs'][$i]['results'][$j]['locations'][$k]['physicalLocation']['region']['snippet'], $data['runs'][$i]['results'][$j]['locations'][$k]['physicalLocation']['contextRegion']);
                }
                unset($data['runs'][$i]['results'][$j]['properties'], $data['runs'][$i]['results'][$j]['fingerprints']);
                $changed = true;
            }
        }
        foreach ($data['Results'] ?? [] as $i => $result) {
            foreach ($result['Secrets'] ?? [] as $j => $s) {
                unset($data['Results'][$i]['Secrets'][$j]['Match'], $data['Results'][$i]['Secrets'][$j]['Code']);
                $changed = true;
            }
        }

        return $changed ? (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $content;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{engine: string, findings: list<array<string, mixed>>, components: int}
     */
    public static function parse(string $format, array $data): array
    {
        return match ($format) {
            'sarif' => self::sarif($data),
            'trivy' => self::trivy($data),
            'zap' => self::zap($data),
            'cyclonedx' => ['engine' => 'syft', 'findings' => [], 'components' => count($data['components'] ?? [])],
            'spdx' => ['engine' => 'syft', 'findings' => [], 'components' => count($data['packages'] ?? [])],
        };
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function sarif(array $data): array
    {
        $findings = [];
        $engine = 'sarif';

        foreach ($data['runs'] as $run) {
            $engine = self::engineName((string) ($run['tool']['driver']['name'] ?? 'sarif'));
            $rules = [];
            foreach ($run['tool']['driver']['rules'] ?? [] as $rule) {
                $rules[(string) ($rule['id'] ?? '')] = $rule;
            }

            foreach ($run['results'] ?? [] as $r) {
                $rawId = (string) ($r['ruleId'] ?? $r['rule']['id'] ?? 'sin-regla');
                $rule = $rules[$rawId] ?? [];
                // Opengrep/Semgrep anteponen al nombre de la regla la carpeta donde estaba el archivo de reglas
                // («tmp.tfa-3-abc.tfa.php.sqli»): se quita para que la huella sea la misma en cada escaneo.
                $ruleId = in_array($engine, ['opengrep', 'semgrep'], true) && preg_match('/(?:^|\.)(tfa\..+)$/', $rawId, $mm) === 1 ? $mm[1] : $rawId;
                $loc = $r['locations'][0]['physicalLocation'] ?? [];
                $file = self::cleanPath((string) ($loc['artifactLocation']['uri'] ?? ''));
                $line = isset($loc['region']['startLine']) ? (int) $loc['region']['startLine'] : null;
                $tags = array_merge($rule['properties']['tags'] ?? [], $r['properties']['tags'] ?? []);
                $cwe = self::cwe($tags);
                $cve = preg_match('/^(CVE-\d{4}-\d{4,})$/i', $ruleId, $m) === 1 ? strtoupper($m[1]) : null;
                $isSecret = $engine === 'gitleaks' || in_array('secret', array_map('strtolower', $tags), true);
                $category = match (true) {
                    $isSecret => 'secreto',
                    $engine === 'trivy' && ($cve !== null || str_starts_with($ruleId, 'GHSA-')) => 'sca',
                    default => 'sast',
                };
                $short = (string) ($rule['shortDescription']['text'] ?? '');
                // El título genérico «Opengrep Finding: …» no dice nada: se usa el mensaje de la regla.
                $title = self::text(preg_match('/^(Opengrep|Semgrep) Finding/i', $short) === 1 || $short === '' ? ($r['message']['text'] ?? $ruleId) : $short, 250);
                $severity = self::sarifSeverity($r, $rule);
                $partial = $r['partialFingerprints'] ?? [];

                $findings[] = [
                    'category' => $category,
                    'engine' => $engine,
                    'rule_id' => Str::limit($ruleId, 190, ''),
                    'title' => $title,
                    'severity' => $severity,
                    'cwe' => $cwe,
                    'cve' => $cve,
                    'file' => $file ?: null,
                    'line' => $line,
                    'snippet' => $isSecret ? '•••• (clave oculta: TaskFlow no guarda secretos)' : self::text($loc['region']['snippet']['text'] ?? null, 500),
                    'description' => $isSecret ? 'Se encontró una clave o contraseña escrita en el código. Cámbiala (rótala) y quítala del historial.' : self::text($r['message']['text'] ?? ($rule['fullDescription']['text'] ?? null), 2000),
                    // Si el motor da una huella estable (no cambia al mover líneas), se usa; si no, regla + archivo + línea.
                    'fingerprint' => hash('sha256', implode('|', [$category, $ruleId, $file, $partial['primaryLocationLineHash'] ?? ($partial['matchBasedId/v1'] ?? (string) $line)])),
                ];
            }
        }

        return ['engine' => $engine, 'findings' => $findings, 'components' => 0];
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function trivy(array $data): array
    {
        $findings = [];
        foreach ($data['Results'] ?? [] as $result) {
            $target = self::cleanPath((string) ($result['Target'] ?? ''));
            foreach ($result['Vulnerabilities'] ?? [] as $v) {
                $id = (string) ($v['VulnerabilityID'] ?? '');
                $cvss = null;
                foreach ($v['CVSS'] ?? [] as $src) {
                    $cvss = max($cvss ?? 0, (float) ($src['V3Score'] ?? 0)) ?: $cvss;
                }
                $findings[] = [
                    'category' => 'sca',
                    'engine' => 'trivy',
                    'rule_id' => Str::limit($id, 190, ''),
                    'title' => self::text(($v['PkgName'] ?? '').': '.($v['Title'] ?? $id), 250),
                    'severity' => self::word($v['Severity'] ?? 'unknown'),
                    'cwe' => self::cwe($v['CweIDs'] ?? []),
                    'cve' => preg_match('/^CVE-\d{4}-\d{4,}$/i', $id) === 1 ? strtoupper($id) : null,
                    'package' => Str::limit((string) ($v['PkgName'] ?? ''), 190, '') ?: null,
                    'package_version' => Str::limit((string) ($v['InstalledVersion'] ?? ''), 60, '') ?: null,
                    'fixed_version' => Str::limit((string) ($v['FixedVersion'] ?? ''), 60, '') ?: null,
                    'cvss' => $cvss ? round($cvss, 1) : null,
                    'file' => $target ?: null,
                    'description' => self::text($v['Description'] ?? null, 2000),
                    'fingerprint' => hash('sha256', implode('|', ['sca', $id, $v['PkgName'] ?? '', $v['InstalledVersion'] ?? '', $target])),
                ];
            }
            foreach ($result['Misconfigurations'] ?? [] as $c) {
                $line = $c['CauseMetadata']['StartLine'] ?? null;
                $findings[] = [
                    'category' => 'sast',
                    'engine' => 'trivy',
                    'rule_id' => Str::limit((string) ($c['ID'] ?? $c['AVDID'] ?? ''), 190, ''),
                    'title' => self::text($c['Title'] ?? 'Configuración insegura', 250),
                    'severity' => self::word($c['Severity'] ?? 'unknown'),
                    'file' => $target ?: null,
                    'line' => $line ? (int) $line : null,
                    'description' => self::text(($c['Message'] ?? '').' '.($c['Resolution'] ?? ''), 2000),
                    'fingerprint' => hash('sha256', implode('|', ['conf', $c['ID'] ?? '', $target, (string) $line])),
                ];
            }
            foreach ($result['Secrets'] ?? [] as $s) {
                // Trivy trae la línea con el secreto («Match», «Code»): no se guarda nada de eso.
                $findings[] = [
                    'category' => 'secreto',
                    'engine' => 'trivy',
                    'rule_id' => Str::limit((string) ($s['RuleID'] ?? 'secret'), 190, ''),
                    'title' => self::text($s['Title'] ?? 'Clave escrita en el código', 250),
                    'severity' => self::word($s['Severity'] ?? 'high'),
                    'file' => $target ?: null,
                    'line' => isset($s['StartLine']) ? (int) $s['StartLine'] : null,
                    'snippet' => '•••• (clave oculta: TaskFlow no guarda secretos)',
                    'description' => 'Se encontró una clave o contraseña escrita en el código. Cámbiala (rótala) y quítala del historial.',
                    'fingerprint' => hash('sha256', implode('|', ['secreto', $s['RuleID'] ?? '', $target, (string) ($s['StartLine'] ?? '')])),
                ];
            }
        }

        return ['engine' => 'trivy', 'findings' => $findings, 'components' => 0];
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function zap(array $data): array
    {
        $findings = [];
        $risk = ['3' => 'alta', '2' => 'media', '1' => 'baja', '0' => 'baja'];
        foreach ($data['site'] ?? [] as $site) {
            foreach ($site['alerts'] ?? [] as $a) {
                $instances = $a['instances'] ?? [[]];
                // Una alerta por dirección y parámetro (sin la parte «?…», que cambia en cada escaneo).
                foreach (array_slice($instances ?: [[]], 0, 50) as $i) {
                    $uri = (string) ($i['uri'] ?? $site['@name'] ?? '');
                    $base = strtok($uri, '?') ?: $uri;
                    $param = (string) ($i['param'] ?? '');
                    $findings[] = [
                        'category' => 'dast',
                        'engine' => 'zap',
                        'rule_id' => Str::limit((string) ($a['pluginid'] ?? ''), 190, ''),
                        'title' => self::text($a['alert'] ?? $a['name'] ?? 'Alerta de ZAP', 250),
                        'severity' => $risk[(string) ($a['riskcode'] ?? '1')] ?? 'baja',
                        'cwe' => ! empty($a['cweid']) && $a['cweid'] !== '-1' ? 'CWE-'.(int) $a['cweid'] : null,
                        'location' => Str::limit(trim(($i['method'] ?? '').' '.$base.($param !== '' ? " · {$param}" : '')), 500, ''),
                        'snippet' => self::text($i['evidence'] ?? null, 500),
                        'description' => self::text(strip_tags(($a['desc'] ?? '').' '.($a['solution'] ?? '')), 2000),
                        'fingerprint' => hash('sha256', implode('|', ['dast', $a['pluginid'] ?? '', $base, $param])),
                    ];
                }
            }
        }

        return ['engine' => 'zap', 'findings' => $findings, 'components' => 0];
    }

    private static function sarifSeverity(array $result, array $rule): string
    {
        $score = $result['properties']['security-severity'] ?? $rule['properties']['security-severity'] ?? null;
        if (is_numeric($score)) {
            $s = (float) $score;

            return $s >= 9 ? 'critica' : ($s >= 7 ? 'alta' : ($s >= 4 ? 'media' : 'baja'));
        }
        $level = $result['level'] ?? $rule['defaultConfiguration']['level'] ?? 'warning';

        return match ($level) {
            'error' => 'alta',
            'note', 'none' => 'baja',
            default => 'media',
        };
    }

    private static function word(string $severity): string
    {
        return self::SEVERITY_WORDS[strtolower($severity)] ?? 'media';
    }

    private static function engineName(string $tool): string
    {
        $t = strtolower($tool);

        return match (true) {
            str_contains($t, 'opengrep') => 'opengrep',
            str_contains($t, 'semgrep') => 'semgrep',
            str_contains($t, 'gitleaks') => 'gitleaks',
            str_contains($t, 'trivy') => 'trivy',
            default => Str::limit(Str::slug($t), 20, '') ?: 'sarif',
        };
    }

    /** @param  list<mixed>  $tags */
    private static function cwe(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (preg_match('/CWE-(\d+)/i', (string) $tag, $m) === 1) {
                return 'CWE-'.$m[1];
            }
        }

        return null;
    }

    /** Rutas relativas y limpias (sin «file://», sin «../» ni la carpeta del CI). */
    private static function cleanPath(string $path): string
    {
        $path = preg_replace('#^file://#', '', $path) ?? '';
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#(^|/)\.\.(?=/|$)#', '', $path) ?? '';
        $path = preg_replace('#^(/github/workspace|/builds/[^/]+/[^/]+|/src|/home/runner/work/[^/]+/[^/]+)/#', '', $path) ?? '';

        return Str::limit(ltrim($path, '/'), 500, '');
    }

    private static function text(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $value) ?? '');

        return $text === '' ? null : Str::limit($text, $max - 1);
    }
}
