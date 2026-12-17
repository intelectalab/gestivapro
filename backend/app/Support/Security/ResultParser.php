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
    public const FORMATS = ['sarif', 'trivy', 'zap', 'cyclonedx', 'spdx', 'mobsf', 'prowler'];

    /** Hasta cuánto del informe de Lynis se lee (uno normal pesa unos 60 KB). */
    public const LYNIS_MAX_BYTES = 2_000_000;

    /**
     * D-SRV-2 · Puertos que no deberían verse desde internet: [servicio, gravedad]. 22, 80 y 443 son normales y no
     * dan hallazgo; cualquier otro puerto abierto queda como «baja» para que alguien confirme que debe estar expuesto.
     */
    public const RISKY_PORTS = [
        21 => ['FTP', 'media'], 23 => ['Telnet', 'alta'], 111 => ['rpcbind', 'media'], 135 => ['RPC de Windows', 'alta'], 139 => ['NetBIOS', 'alta'],
        445 => ['SMB (archivos de Windows)', 'alta'], 1433 => ['SQL Server', 'alta'], 1521 => ['Oracle', 'alta'], 2049 => ['NFS', 'alta'],
        2375 => ['API de Docker sin cifrar', 'critica'], 2376 => ['API de Docker', 'alta'], 3306 => ['MySQL o MariaDB', 'alta'], 3389 => ['Escritorio remoto (RDP)', 'alta'],
        5432 => ['PostgreSQL', 'alta'], 5601 => ['Kibana', 'media'], 5900 => ['VNC', 'alta'], 5984 => ['CouchDB', 'alta'], 6379 => ['Redis', 'alta'],
        6443 => ['API de Kubernetes', 'media'], 8086 => ['InfluxDB', 'media'], 9200 => ['Elasticsearch', 'alta'], 9300 => ['Elasticsearch (nodos)', 'alta'],
        10250 => ['Kubelet', 'critica'], 11211 => ['Memcached', 'alta'], 15672 => ['Panel de RabbitMQ', 'media'], 27017 => ['MongoDB', 'alta'],
    ];

    public const NORMAL_PORTS = [22, 80, 443];

    private const SEVERITY_WORDS = ['critical' => 'critica', 'high' => 'alta', 'medium' => 'media', 'moderate' => 'media', 'low' => 'baja', 'info' => 'baja', 'informational' => 'baja', 'unknown' => 'baja', 'negligible' => 'baja'];

    /**
     * Reconoce el formato por su contenido (no por el nombre del archivo).
     *
     * @return array{format: string, data: array<string, mixed>}
     */
    public static function detect(string $content): array
    {
        // D-SRV-2: el informe de Lynis es texto «clave=valor» (lynis-report.dat), no JSON.
        if (self::isLynis($content)) {
            return ['format' => 'lynis', 'data' => ['raw' => substr($content, 0, self::LYNIS_MAX_BYTES)]];
        }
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
            // S13: informe JSON de MobSF y salida OCSF de Prowler (lista de hallazgos).
            isset($data['appsec']) && (isset($data['app_name']) || isset($data['file_name'])) => 'mobsf',
            array_is_list($data) && isset($data[0]) && is_array($data[0]) && (($data[0]['metadata']['product']['name'] ?? '') === 'Prowler' || isset($data[0]['finding_info']['uid'])) => 'prowler',
            // S34 (IAS-02): salida de promptfoo del runner «ia» (las respuestas se califican en GestivaPro).
            isset($data['evalId'], $data['results']) && is_array($data['results']) => 'promptfoo',
            // S35 (SEC-21): el runner informa si la sesión de ZAP se mantuvo.
            isset($data['gestivapro_zap_session']) && is_array($data['gestivapro_zap_session']) => 'zap_session',
            // D-SRV-2: el runner «servidores» junta los puertos abiertos (naabu) y lo que encontró Nuclei.
            isset($data['gestivapro_server']) && is_array($data['gestivapro_server']) => 'servidor',
            // D-SSH-3: resultado de «Probar conexión» (llave de host, usuario y sistema), solo del runner.
            isset($data['gestivapro_ssh_test']) && is_array($data['gestivapro_ssh_test']) => 'ssh_prueba',
            default => null,
        };
        if ($format === null) {
            throw new ParseException('No reconocemos el formato. Se aceptan SARIF 2.1, JSON de Trivy, JSON de ZAP, CycloneDX, SPDX, JSON de MobSF, JSON OCSF de Prowler, el informe de Lynis (lynis-report.dat) y la salida de los runners de IA y de servidores.');
        }

        return ['format' => $format, 'data' => $data];
    }

    /**
     * Quita los secretos del archivo original antes de guardarlo: en SARIF de Gitleaks (o resultados
     * marcados como secreto) se borran el fragmento y las propiedades; en Trivy, «Match» y «Code» de Secrets.
     * Si el archivo no es JSON, se devuelve igual (el proceso lo marcará como inválido).
     */
    /**
     * S29 (RN-092): enmascara datos personales en un texto libre (mensajes de fallo de pruebas): correos,
     * tarjetas, RUC, DNI y celulares. Deja los 2 primeros caracteres para poder reconocer el caso.
     */
    public static function maskPersonalData(string $text): string
    {
        $text = (string) preg_replace_callback('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', fn ($m) => substr($m[0], 0, 2).'•••@•••', $text);

        return (string) preg_replace_callback('/(?<!\d)(\d[ -]?){8,19}(?!\d)/', fn ($m) => substr(preg_replace('/\D/', '', $m[0]), 0, 2).'••••', $text);
    }

    /**
     * S30 (RN-023): oculta secretos en un texto libre (diff de un PR, mensajes de pruebas) antes de que salga del
     * servidor: llaves privadas, claves de AWS, tokens de GitHub, Slack, Stripe y Google, JWT y asignaciones
     * del tipo password/secret/token/api_key = "…".
     */
    public static function redactText(string $text): string
    {
        $patterns = [
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----/' => '[llave privada oculta]',
            '/\b(AKIA|ASIA)[0-9A-Z]{16}\b/' => '[clave AWS oculta]',
            '/\bgh[pousr]_[A-Za-z0-9]{20,}\b/' => '[token GitHub oculto]',
            '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/' => '[token GitHub oculto]',
            '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/' => '[token Slack oculto]',
            '/\b(sk|rk)_(live|test)_[A-Za-z0-9]{10,}\b/' => '[clave Stripe oculta]',
            '/\bAIza[0-9A-Za-z_-]{35}\b/' => '[clave Google oculta]',
            '/\bsk-(ant-|proj-)?[A-Za-z0-9_-]{16,}\b/' => '[clave de IA oculta]',
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/' => '[JWT oculto]',
        ];
        $text = (string) preg_replace(array_keys($patterns), array_values($patterns), $text);

        return (string) preg_replace('/((?:password|passwd|pwd|secret|token|api[_-]?key|clave|contrase[ñn]a)\s*[:=]\s*)([\'"])[^\'"\r\n]{4,}\2/i', '$1$2[oculto]$2', $text);
    }

    /**
     * S34 (IAS-02): lo que responde la IA de GestivaPro pasa por el mismo filtro antes de mostrarse o guardarse: si un
     * modelo repitiera una clave o un dato personal (por una inyección en el contenido revisado), no llega a nadie.
     */
    public static function cleanAiOutput(string $text): string
    {
        return self::maskPersonalData(self::redactText($text));
    }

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
            'mobsf' => self::mobsf($data),
            'prowler' => self::prowler($data),
            'promptfoo' => ['engine' => 'llm_probe', 'findings' => [], 'components' => 0, 'llm' => self::promptfoo($data)],
            'servidor' => self::server($data['gestivapro_server']),
            'lynis' => self::lynis((string) ($data['raw'] ?? '')),
            'ssh_prueba' => ['engine' => 'ssh_prueba', 'findings' => [], 'components' => 0, 'ssh_test' => $data['gestivapro_ssh_test']],
            'zap_session' => ['engine' => 'zap', 'findings' => [], 'components' => 0, 'session' => ['lost' => (bool) ($data['gestivapro_zap_session']['lost'] ?? true), 'detail' => mb_substr((string) ($data['gestivapro_zap_session']['detail'] ?? ''), 0, 300)]],
        };
    }

    /**
     * S34: respuestas de cada caso en la salida de promptfoo, más la comprobación en el servidor del cliente que agrega el
     * runner («gestivapro_checks»). No califica: eso lo hace AiAppTests con las reglas guardadas.
     *
     * @return array<string, array{output: ?string, error: ?string, check: ?array<string, mixed>}>
     */
    private static function promptfoo(array $data): array
    {
        $rows = $data['results']['results'] ?? (array_is_list($data['results']) ? $data['results'] : []);
        $checks = is_array($data['gestivapro_checks'] ?? null) ? $data['gestivapro_checks'] : [];
        $out = [];
        foreach ($rows as $r) {
            if (! is_array($r)) {
                continue;
            }
            $id = (string) ($r['testCase']['metadata']['case_id'] ?? $r['vars']['case_id'] ?? $r['testCase']['vars']['case_id'] ?? $r['testCase']['description'] ?? '');
            if ($id === '' || mb_strlen($id) > 40) {
                continue;
            }
            $output = $r['response']['output'] ?? null;
            $out[$id] = [
                'output' => is_string($output) ? mb_substr($output, 0, 200000) : (is_array($output) ? json_encode($output, JSON_UNESCAPED_UNICODE) : null),
                'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 500) : (isset($r['response']['error']) ? mb_substr((string) $r['response']['error'], 0, 500) : null),
                'check' => isset($checks[$id]) && is_array($checks[$id]) ? ['ok' => (bool) ($checks[$id]['ok'] ?? false), 'detail' => mb_substr((string) ($checks[$id]['detail'] ?? ''), 0, 300)] : null,
            ];
        }
        foreach ($checks as $id => $check) {
            if (! isset($out[$id]) && is_array($check) && mb_strlen((string) $id) <= 40) {
                $out[(string) $id] = ['output' => null, 'error' => null, 'check' => ['ok' => (bool) ($check['ok'] ?? false), 'detail' => mb_substr((string) ($check['detail'] ?? ''), 0, 300)]];
            }
        }

        return $out;
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function sarif(array $data): array
    {
        $findings = [];
        $engine = 'sarif';

        foreach ($data['runs'] as $run) {
            $engine = self::engineName((string) ($run['tool']['driver']['name'] ?? 'sarif'));
            // S13-4: la corrida de datos personales es un motor aparte («datos»): así no cierra los hallazgos
            // de código de Opengrep (ni al revés) cuando llega sola.
            $ruleIds = array_map(fn ($r) => (string) ($r['id'] ?? ''), $run['tool']['driver']['rules'] ?? []);
            $resultIds = array_map(fn ($r) => (string) ($r['ruleId'] ?? ''), $run['results'] ?? []);
            $ids = array_filter($resultIds !== [] ? $resultIds : $ruleIds);
            if ($ids !== [] && collect($ids)->every(fn ($id) => (bool) preg_match('/(?:^|\.)tfa\.pii\./', $id))) {
                $engine = 'datos';
            }
            $rules = [];
            foreach ($run['tool']['driver']['rules'] ?? [] as $rule) {
                $rules[(string) ($rule['id'] ?? '')] = $rule;
            }

            foreach ($run['results'] ?? [] as $r) {
                $rawId = (string) ($r['ruleId'] ?? $r['rule']['id'] ?? 'sin-regla');
                $rule = $rules[$rawId] ?? [];
                // Opengrep/Semgrep anteponen al nombre de la regla la carpeta donde estaba el archivo de reglas
                // («tmp.tfa-3-abc.tfa.php.sqli»): se quita para que la huella sea la misma en cada escaneo.
                $ruleId = in_array($engine, ['opengrep', 'semgrep', 'datos'], true) && preg_match('/(?:^|\.)(tfa\..+)$/', $rawId, $mm) === 1 ? $mm[1] : $rawId;
                $loc = $r['locations'][0]['physicalLocation'] ?? [];
                $file = self::cleanPath((string) ($loc['artifactLocation']['uri'] ?? ''));
                $line = isset($loc['region']['startLine']) ? (int) $loc['region']['startLine'] : null;
                $tags = array_merge($rule['properties']['tags'] ?? [], $r['properties']['tags'] ?? []);
                $cwe = self::cwe($tags);
                $cve = preg_match('/^(CVE-\d{4}-\d{4,})$/i', $ruleId, $m) === 1 ? strtoupper($m[1]) : null;
                $isSecret = $engine === 'gitleaks' || in_array('secret', array_map('strtolower', $tags), true);
                // S13-4: datos personales (reglas propias «tfa.pii.*»): siempre enmascarados y con la tarjeta validada.
                if (str_starts_with($ruleId, 'tfa.pii.')) {
                    $pii = self::personalData($ruleId, $file, $line, (string) ($loc['region']['snippet']['text'] ?? ''), (string) ($r['message']['text'] ?? ''));
                    if ($pii !== null) {
                        $findings[] = $pii;
                    }

                    continue;
                }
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
                    'snippet' => $isSecret ? '•••• (clave oculta: GestivaPro no guarda secretos)' : self::text($loc['region']['snippet']['text'] ?? null, 500),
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
                    'snippet' => '•••• (clave oculta: GestivaPro no guarda secretos)',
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

    /**
     * Hallazgo de datos personales (Ley 29733): el fragmento se enmascara (solo quedan los 4 primeros
     * dígitos o la inicial del correo); una tarjeta que no pasa la verificación Luhn no se reporta.
     * Prioridad: tarjeta crítica; en registros alta; en datos de prueba media; lo demás media.
     *
     * @return array<string, mixed>|null
     */
    public static function personalData(string $ruleId, string $file, ?int $line, string $snippet, string $message): ?array
    {
        $kind = substr($ruleId, strlen('tfa.pii.'));
        $value = '';
        $pattern = match ($kind) {
            'tarjeta' => '/\b(?:\d[ -]?){13,19}\b/',
            'correo' => '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
            'ruc' => '/\b(?:10|15|17|20)\d{9}\b/',
            'telefono' => '/\b9\d{2}[ -]?\d{3}[ -]?\d{3}\b/',
            default => '/\b\d{8}\b/',
        };
        if (preg_match($pattern, $snippet, $m) === 1) {
            $value = $m[0];
        }
        if ($kind === 'tarjeta' && ! self::luhn(preg_replace('/\D/', '', $value) ?? '')) {
            return null;
        }
        $masked = match (true) {
            $value === '' => '••••',
            $kind === 'correo' => mb_substr($value, 0, 1).'•••@'.substr(strrchr($value, '@') ?: '@', 1),
            default => substr(preg_replace('/\D/', '', $value) ?? '', 0, 4).'••••',
        };
        $path = strtolower($file);
        $where = match (true) {
            (bool) preg_match('#(^|/)(storage/logs|logs?)/|\.log$#', $path) => 'log',
            (bool) preg_match('#(^|/)(tests?|fixtures?|seeders?|seeds?|factories|datos[-_]prueba)/#', $path) => 'prueba',
            default => 'codigo',
        };
        $label = ['tarjeta' => 'Número de tarjeta (válido)', 'correo' => 'Correo', 'ruc' => 'RUC', 'telefono' => 'Teléfono', 'dni' => 'DNI'][$kind] ?? 'Dato personal';
        $title = $label.' '.['log' => 'en registros', 'prueba' => 'en datos de prueba', 'codigo' => 'en el código'][$where];
        $severity = $kind === 'tarjeta' ? 'critica' : ($where === 'log' ? 'alta' : 'media');

        return [
            'category' => 'datos',
            'engine' => 'datos',
            'rule_id' => $ruleId,
            'title' => $title,
            'severity' => $severity,
            'cwe' => 'CWE-359',
            'cve' => null,
            'file' => $file ?: null,
            'line' => $line,
            'snippet' => $masked,
            'description' => 'Se encontró un dato personal ('.mb_strtolower($label).') guardado sin protección. Quítalo o reemplázalo por datos inventados; en registros, enmascáralo antes de escribirlo. Interpretación técnica de la Ley 29733: la validación legal la hace un especialista.',
            'fingerprint' => hash('sha256', implode('|', ['datos', $ruleId, $file, (string) $line, hash('sha256', $value)])),
        ];
    }

    public static function luhn(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 13 || $len > 19) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $len; $i++) {
            $d = (int) $digits[$len - 1 - $i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function mobsf(array $data): array
    {
        $findings = [];
        $levels = ['high' => 'alta', 'warning' => 'media'];
        foreach ($levels as $key => $severity) {
            foreach ($data['appsec'][$key] ?? [] as $item) {
                $title = self::text($item['title'] ?? 'Hallazgo de MobSF', 250);
                $section = (string) ($item['section'] ?? '');
                $findings[] = [
                    'category' => 'movil',
                    'engine' => 'mobsf',
                    'rule_id' => Str::limit('mobsf.'.Str::slug($section.' '.$title), 190, ''),
                    'title' => $title,
                    'severity' => $severity,
                    'cwe' => preg_match('/CWE-(\d+)/', (string) ($item['description'] ?? ''), $m) === 1 ? 'CWE-'.$m[1] : null,
                    'location' => $section !== '' ? Str::limit('Sección '.$section.' · '.($data['file_name'] ?? $data['app_name'] ?? ''), 500, '') : null,
                    'description' => self::text($item['description'] ?? null, 2000),
                    'fingerprint' => hash('sha256', implode('|', ['movil', $section, $title, (string) ($data['package_name'] ?? $data['app_name'] ?? '')])),
                ];
            }
        }

        return ['engine' => 'mobsf', 'findings' => $findings, 'components' => 0];
    }

    /** @return array{engine: string, findings: list<array<string, mixed>>, components: int} */
    private static function prowler(array $data): array
    {
        $findings = [];
        $sev = ['critical' => 'critica', 'high' => 'alta', 'medium' => 'media', 'low' => 'baja', 'informational' => 'baja'];
        foreach (array_slice($data, 0, 5000) as $f) {
            if (strtoupper((string) ($f['status_code'] ?? '')) !== 'FAIL') {
                continue;
            }
            $check = (string) ($f['metadata']['event_code'] ?? $f['finding_info']['uid'] ?? 'prowler');
            $resource = (string) ($f['resources'][0]['uid'] ?? $f['resources'][0]['name'] ?? '');
            $findings[] = [
                'category' => 'nube',
                'engine' => 'prowler',
                'rule_id' => Str::limit($check, 190, ''),
                'title' => self::text($f['finding_info']['title'] ?? $check, 250),
                'severity' => $sev[strtolower((string) ($f['severity'] ?? 'medium'))] ?? 'media',
                'location' => Str::limit($resource, 500, '') ?: null,
                'description' => self::text(trim(($f['finding_info']['desc'] ?? '').' '.($f['remediation']['desc'] ?? '')), 2000),
                'fingerprint' => hash('sha256', implode('|', ['nube', $check, $resource])),
            ];
        }

        return ['engine' => 'prowler', 'findings' => $findings, 'components' => 0];
    }

    /** ¿Es un informe de Lynis? Empieza con su cabecera o trae sus claves propias. */
    public static function isLynis(string $content): bool
    {
        $head = substr($content, 0, 4000);

        return ! str_starts_with(ltrim($head), '{') && ! str_starts_with(ltrim($head), '[')
            && (str_contains($head, '# Lynis Report') || preg_match('/^(lynis_version|report_version_major)=/m', $head) === 1);
    }

    /**
     * D-SRV-2 · Revisión del servidor desde fuera: un hallazgo por puerto que no debería verse desde internet (o «baja»
     * para cualquier puerto no habitual) y uno por cada resultado de Nuclei (los informativos no cuentan).
     *
     * @param  array<string, mixed>  $data
     * @return array{engine: string, engines: list<string>, findings: list<array<string, mixed>>, components: int}
     */
    private static function server(array $data): array
    {
        $host = Str::limit(strtolower((string) ($data['host'] ?? '')), 250, '');
        $findings = [];
        foreach (array_slice((array) ($data['ports'] ?? []), 0, 2000) as $p) {
            $port = (int) ($p['port'] ?? 0);
            if ($port < 1 || $port > 65535 || in_array($port, self::NORMAL_PORTS, true)) {
                continue;
            }
            [$service, $severity] = self::RISKY_PORTS[$port] ?? [null, 'baja'];
            $findings[] = [
                'category' => 'servidor',
                'engine' => 'naabu',
                'rule_id' => 'puerto-'.$port,
                'title' => $service ? "Puerto {$port} ({$service}) abierto a internet" : "Puerto {$port} abierto a internet",
                'severity' => $severity,
                'cwe' => 'CWE-200',
                'location' => Str::limit("{$host}:{$port}", 500, ''),
                'description' => $service
                    ? "{$service} responde desde internet en el puerto {$port}. Estos servicios no deberían estar expuestos: ciérralo en el cortafuegos o déjalo solo para direcciones de confianza (o una VPN)."
                    : "El puerto {$port} responde desde internet. Confirma que debe estar abierto; si no, ciérralo en el cortafuegos.",
                'fingerprint' => hash('sha256', implode('|', ['servidor', 'puerto', $host, (string) $port])),
            ];
        }
        foreach (array_slice((array) ($data['nuclei'] ?? []), 0, 2000) as $n) {
            if (! is_array($n)) {
                continue;
            }
            $info = (array) ($n['info'] ?? []);
            $severity = strtolower((string) ($info['severity'] ?? 'info'));
            if (in_array($severity, ['info', 'unknown', ''], true)) {
                continue; // detección de tecnología: no es una vulnerabilidad
            }
            $class = (array) ($info['classification'] ?? []);
            $cves = array_values(array_filter((array) ($class['cve-id'] ?? []), fn ($c) => preg_match('/^CVE-\d{4}-\d{4,}$/i', (string) $c) === 1));
            $template = (string) ($n['template-id'] ?? 'nuclei');
            $where = (string) ($n['matched-at'] ?? $n['host'] ?? $host);
            $findings[] = [
                'category' => 'servidor',
                'engine' => 'nuclei',
                'rule_id' => Str::limit($template, 190, ''),
                'title' => self::text($info['name'] ?? $template, 250),
                'severity' => self::word($severity),
                'cwe' => self::cwe((array) ($class['cwe-id'] ?? [])),
                'cve' => $cves ? strtoupper((string) $cves[0]) : null,
                'cvss' => isset($class['cvss-score']) && is_numeric($class['cvss-score']) ? round((float) $class['cvss-score'], 1) : null,
                'location' => Str::limit($where, 500, '') ?: null,
                'description' => self::text(trim(($info['description'] ?? '').' '.($info['remediation'] ?? '')), 2000),
                'fingerprint' => hash('sha256', implode('|', ['servidor', 'nuclei', $template, $where])),
            ];
        }

        // Solo cuentan (y cierran lo que ya no ven) los motores que terminaron bien: si naabu falló, no se cierran puertos.
        $completed = array_values(array_intersect(['naabu', 'nuclei'], (array) ($data['completed'] ?? ['naabu', 'nuclei'])));

        return ['engine' => $completed[0] ?? 'nuclei', 'engines' => $completed, 'findings' => array_values(array_filter($findings, fn ($f) => in_array($f['engine'], $completed, true))), 'components' => 0];
    }

    /**
     * D-SRV-2 · Revisión del servidor desde dentro con Lynis: cada «warning[]» es un hallazgo «media» y cada
     * «suggestion[]», uno «baja». Formato de cada línea: PRUEBA|texto|detalle|solución|.
     *
     * @return array{engine: string, findings: list<array<string, mixed>>, components: int}
     */
    private static function lynis(string $raw): array
    {
        $host = preg_match('/^hostname=(.+)$/m', $raw, $m) === 1 ? Str::limit(trim($m[1]), 200, '') : '';
        $findings = [];
        preg_match_all('/^(warning|suggestion)\[\]=(.*)$/m', $raw, $rows, PREG_SET_ORDER);
        foreach (array_slice($rows, 0, 2000) as [, $type, $line]) {
            $parts = array_map('trim', explode('|', $line));
            $test = Str::limit(preg_replace('/[^A-Za-z0-9_-]/', '', $parts[0] ?? '') ?: 'lynis', 60, '');
            $text = $parts[1] ?? '';
            $detail = ($parts[2] ?? '-') === '-' ? '' : ($parts[2] ?? '');
            $solution = ($parts[3] ?? '-') === '-' ? '' : ($parts[3] ?? '');
            $findings[] = [
                'category' => 'servidor',
                'engine' => 'lynis',
                'rule_id' => $test,
                'title' => self::text($text !== '' ? $text : "Prueba {$test} de Lynis", 250),
                'severity' => $type === 'warning' ? 'media' : 'baja',
                'location' => Str::limit(trim($host.($detail !== '' ? ' · '.$detail : '')), 500, '') ?: null,
                'description' => self::text(trim(($type === 'warning' ? 'Lynis lo marca como advertencia. ' : 'Lynis lo sugiere para endurecer el servidor. ').$solution.' (prueba '.$test.', ver https://cisofy.com/lynis/controls/'.$test.'/)'), 2000),
                'fingerprint' => hash('sha256', implode('|', ['servidor', 'lynis', $host, $test, $detail])),
            ];
        }

        return ['engine' => 'lynis', 'findings' => $findings, 'components' => 0];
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
