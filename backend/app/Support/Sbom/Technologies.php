<?php

namespace App\Support\Sbom;

use App\Models\Finding;
use App\Models\Project;
use App\Models\Repository;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Support\Code\GitHubClient;
use App\Support\Code\GitHubException;
use App\Support\Delivery\Findings;
use App\Support\Security\IntelSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * S40 · Tecnologías y versiones del proyecto (S40-1 a S40-5).
 *
 * Frameworks y librerías principales salen del inventario (SBOM) de los escaneos; el lenguaje, de los archivos del
 * repositorio o del ZIP (composer.json, package.json, .nvmrc, Dockerfile, .python-version, runtime.txt, pyproject.toml,
 * go.mod). Cada versión se compara con endoflife.date (fin de soporte por versión), consultado una vez al día; si no
 * responde, se usa lo último guardado. Estado: sin_soporte (ya pasó el fin de soporte), por_vencer (menos de 6 meses),
 * desactualizada (2 o más versiones detrás de la última), al_dia o sin_informacion.
 * Las que están sin soporte o por vencer abren un hallazgo (motor «versiones») que se cierra solo cuando se actualiza.
 * S43: cada una trae qué hacer: la versión mínima segura (la más cercana con soporte), la recomendada (la última, o la de
 * soporte largo si el producto la tiene), la prioridad y el plazo.
 */
class Technologies
{
    public const ENGINE = 'versiones';

    public const API = 'https://endoflife.date/api/';

    private const WARN_MONTHS = 6;

    /**
     * Producto de endoflife.date => [nombre, tipo, componentes del inventario (ecosistema => nombres)].
     *
     * @var array<string, array{0: string, 1: string, 2: array<string, list<string>>}>
     */
    public const CATALOG = [
        'php' => ['PHP', 'lenguaje', []],
        'nodejs' => ['Node.js', 'lenguaje', []],
        'python' => ['Python', 'lenguaje', []],
        'go' => ['Go', 'lenguaje', []],
        'ruby' => ['Ruby', 'lenguaje', []],
        'eclipse-temurin' => ['Java (Temurin)', 'lenguaje', []],
        'dotnet' => ['.NET', 'lenguaje', ['nuget' => ['microsoft.netcore.app', 'microsoft.aspnetcore.app']]],
        'laravel' => ['Laravel', 'framework', ['composer' => ['laravel/framework']]],
        'symfony' => ['Symfony', 'framework', ['composer' => ['symfony/http-kernel', 'symfony/framework-bundle']]],
        'drupal' => ['Drupal', 'framework', ['composer' => ['drupal/core']]],
        'react' => ['React', 'framework', ['npm' => ['react']]],
        'angular' => ['Angular', 'framework', ['npm' => ['@angular/core']]],
        'angularjs' => ['AngularJS', 'framework', ['npm' => ['angular']]],
        'vue' => ['Vue', 'framework', ['npm' => ['vue']]],
        'nextjs' => ['Next.js', 'framework', ['npm' => ['next']]],
        'nuxt' => ['Nuxt', 'framework', ['npm' => ['nuxt']]],
        'express' => ['Express', 'framework', ['npm' => ['express']]],
        'electron' => ['Electron', 'framework', ['npm' => ['electron']]],
        'jquery' => ['jQuery', 'librería', ['npm' => ['jquery']]],
        'bootstrap' => ['Bootstrap', 'librería', ['npm' => ['bootstrap'], 'composer' => ['twbs/bootstrap']]],
        'django' => ['Django', 'framework', ['pypi' => ['django']]],
        'flask' => ['Flask', 'framework', ['pypi' => ['flask']]],
        'spring-boot' => ['Spring Boot', 'framework', ['maven' => ['spring-boot', 'org.springframework.boot:spring-boot', 'org.springframework.boot/spring-boot']]],
        'spring-framework' => ['Spring Framework', 'framework', ['maven' => ['spring-core', 'org.springframework:spring-core', 'org.springframework/spring-core']]],
        'rails' => ['Ruby on Rails', 'framework', ['gem' => ['rails']]],
    ];

    public const STATUS = ['sin_soporte' => 'Sin soporte', 'por_vencer' => 'Soporte por vencer', 'desactualizada' => 'Desactualizada', 'al_dia' => 'Al día', 'sin_informacion' => 'Sin información'];

    /** S43-2 · Prioridad de la recomendación, de la más urgente a la que no pide nada. */
    public const PRIORITY = ['urgente' => 'Urgente', 'antes' => 'Antes del fin de soporte', 'planificar' => 'Planificar', 'revisar' => 'Revisar a mano', 'ninguna' => 'Nada por ahora'];

    /** Campos de cada fila que van a la pantalla y a la «foto» del informe. */
    private const REPORT_FIELDS = ['name', 'kind', 'version', 'source', 'latest', 'eol', 'status', 'note', 'action', 'priority', 'deadline', 'min_version', 'recommended_version'];

    /**
     * Tecnologías del proyecto con su estado (para la pantalla y los informes).
     *
     * @return list<array<string, mixed>>
     */
    public function forProject(Project $project): array
    {
        $rows = [];
        foreach ($this->detect($project) as $d) {
            $row = $d + $this->evaluate($d['product'], $d['version']);
            if ($row['priority'] === 'urgente' && $d['asset_id'] && $row['cycle']) {
                // El plazo de lo urgente es el del hallazgo abierto (según la política de la organización).
                $due = Finding::where('asset_id', $d['asset_id'])->where('fingerprint', hash('sha256', self::ENGINE.'|'.$d['asset_id'].'|'.$d['product'].'|'.$row['cycle']))
                    ->whereIn('status', Finding::OPEN)->value('due_on');
                $row['deadline'] = $due ? Carbon::parse($due)->toDateString() : null;
                $row['action'] = self::actionText($row);
            }
            $rows[] = $row;
        }
        $order = array_flip(array_keys(self::STATUS));
        usort($rows, fn ($a, $b) => [$order[$a['status']], $a['kind'] === 'lenguaje' ? 0 : 1, $a['name']] <=> [$order[$b['status']], $b['kind'] === 'lenguaje' ? 0 : 1, $b['name']]);

        return $rows;
    }

    /** @return array{rows: list<array<string, mixed>>, unsupported: int, expiring: int, outdated: int, checked_at: string} */
    public function forReport(Project $project): array
    {
        $rows = $this->forProject($project);

        $order = array_flip(array_keys(self::PRIORITY));
        $todo = array_values(array_filter($rows, fn ($r) => ! in_array($r['priority'], ['ninguna'], true)));
        usort($todo, fn ($a, $b) => [$order[$a['priority']], $a['deadline'] ?? '9999'] <=> [$order[$b['priority']], $b['deadline'] ?? '9999']);

        return [
            'rows' => array_map(fn ($r) => array_intersect_key($r, array_flip(self::REPORT_FIELDS)), $rows),
            // S43-3 · Lista de acciones ordenada por prioridad (lo urgente primero).
            'recommendations' => array_map(fn ($r) => array_intersect_key($r, array_flip(self::REPORT_FIELDS)), $todo),
            'unsupported' => count(array_filter($rows, fn ($r) => $r['status'] === 'sin_soporte')),
            'expiring' => count(array_filter($rows, fn ($r) => $r['status'] === 'por_vencer')),
            'outdated' => count(array_filter($rows, fn ($r) => $r['status'] === 'desactualizada')),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Revisa el proyecto y deja los hallazgos al día: abre (o actualiza) los de tecnologías sin soporte o por vencer y
     * cierra los que ya no aplican. No reabre ni toca los marcados como falso positivo o riesgo aceptado.
     *
     * @return array{rows: list<array<string, mixed>>, opened: int, closed: int}
     */
    public function refresh(Project $project): array
    {
        $rows = $this->forProject($project);
        $wanted = [];
        $opened = 0;
        foreach ($rows as $r) {
            if (! in_array($r['status'], ['sin_soporte', 'por_vencer'], true) || ! $r['asset_id']) {
                continue;
            }
            $fingerprint = hash('sha256', self::ENGINE.'|'.$r['asset_id'].'|'.$r['product'].'|'.$r['cycle']);
            $wanted[] = $fingerprint;
            $opened += $this->openFinding($project, $r, $fingerprint) ? 1 : 0;
        }
        $closed = 0;
        Finding::where('project_id', $project->id)->where('engine', self::ENGINE)->whereIn('status', Finding::OPEN)->whereNotIn('fingerprint', $wanted ?: [''])
            ->get()->each(function (Finding $f) use (&$closed): void {
                $f->forceFill(['status' => 'cerrado', 'closed_at' => now()])->save();
                Findings::log($f, null, 'La revisión de versiones ya no ve esta tecnología sin soporte (se actualizó o se quitó): se cerró.');
                $closed++;
            });

        return ['rows' => $rows, 'opened' => $opened, 'closed' => $closed];
    }

    /** @param  array<string, mixed>  $r */
    private function openFinding(Project $project, array $r, string $fingerprint): bool
    {
        $severity = $r['status'] === 'sin_soporte' ? 'alta' : 'media';
        $title = $r['status'] === 'sin_soporte' ? "{$r['name']} {$r['version']} sin soporte de seguridad" : "{$r['name']} {$r['version']}: el soporte de seguridad termina pronto";
        $description = "El proyecto usa {$r['name']} {$r['version']} (detectado en {$r['source']}). {$r['note']} Qué hacer: {$r['action']}"
            .' Una versión sin soporte ya no recibe parches de seguridad. Fuente: endoflife.date.';
        $existing = Finding::where('asset_id', $r['asset_id'])->where('fingerprint', $fingerprint)->first();
        if ($existing) {
            if (in_array($existing->status, Finding::OPEN, true)) {
                $existing->forceFill(['last_seen_at' => now(), 'severity' => $existing->decided_at ? $existing->severity : $severity, 'title' => Str::limit($title, 255, ''), 'description' => $description])->save();
            } elseif ($existing->status === 'cerrado') {
                $existing->forceFill(['status' => 'nuevo', 'closed_at' => null, 'last_seen_at' => now(), 'reopened_count' => (int) $existing->reopened_count + 1])->save();
                Findings::log($existing, null, 'La revisión de versiones volvió a ver esta tecnología sin soporte: se reabrió.');
            }

            return false;
        }
        $f = new Finding([
            'project_id' => $project->id, 'asset_id' => $r['asset_id'], 'fingerprint' => $fingerprint,
            'title' => Str::limit($title, 255, ''), 'category' => 'sca', 'engine' => self::ENGINE,
            'package' => Str::limit($r['name'], 200, ''), 'package_version' => Str::limit((string) $r['version'], 100, ''), 'fixed_version' => ($r['min_fix'] ?? $r['latest']) ? Str::limit((string) ($r['min_fix'] ?? $r['latest']), 100, '') : null,
            'severity' => $severity, 'priority' => $severity, 'priority_reason' => $r['status'] === 'sin_soporte' ? 'Versión sin soporte de seguridad' : 'Soporte de seguridad por vencer',
            'status' => 'nuevo', 'location' => Str::limit((string) $r['source'], 250, ''), 'description' => $description,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'due_on' => Findings::dueOn($project->org_id, $severity, now()),
        ]);
        $f->org_id = $project->org_id;
        $f->save();
        Findings::log($f, null, "La revisión de versiones encontró {$r['name']} {$r['version']} ".($r['status'] === 'sin_soporte' ? 'sin soporte de seguridad' : 'con el soporte por vencer'));

        return true;
    }

    // ———————————————————————————————————————————— detección

    /** @return list<array{product: string, name: string, kind: string, version: string, source: string, asset_id: int|null}> */
    public function detect(Project $project): array
    {
        $assets = SecAsset::where('project_id', $project->id)->where('active', true)->get();
        $found = [];
        $add = function (string $product, string $version, string $source, ?int $assetId) use (&$found): void {
            $version = trim($version);
            if ($version === '' || ! preg_match('/^\d/', $version)) {
                return;
            }
            $key = $product.'|'.$assetId;
            if (! isset($found[$key])) {
                [$name, $kind] = self::CATALOG[$product];
                $found[$key] = ['product' => $product, 'name' => $name, 'kind' => $kind, 'version' => Str::limit($version, 40, ''), 'source' => Str::limit($source, 120, ''), 'asset_id' => $assetId];
            }
        };

        // Frameworks y librerías: del inventario (SBOM).
        $names = [];
        foreach (self::CATALOG as $product => [, , $match]) {
            foreach ($match as $ecosystem => $list) {
                foreach ($list as $n) {
                    $names[$ecosystem.'|'.strtolower($n)] = $product;
                }
            }
        }
        $components = SbomComponent::whereIn('asset_id', $assets->pluck('id')->all() ?: [0])->whereIn('name', array_map(fn ($k) => explode('|', $k, 2)[1], array_keys($names)))->get(['asset_id', 'ecosystem', 'name', 'version']);
        foreach ($components as $c) {
            $product = $names[strtolower((string) $c->ecosystem).'|'.strtolower((string) $c->name)] ?? null;
            if ($product && $c->version) {
                $add($product, (string) $c->version, "inventario ({$c->name})", $c->asset_id);
            }
        }

        // Lenguajes: de los archivos del repositorio o del ZIP.
        foreach ($assets->whereIn('kind', ['repo', 'zip']) as $asset) {
            foreach ($this->runtimes($project, $asset) as [$product, $version, $source]) {
                $add($product, $version, $source, $asset->id);
            }
        }

        return array_values($found);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function runtimes(Project $project, SecAsset $asset): array
    {
        return Cache::remember("tecnologias:runtimes:{$asset->id}:".($asset->updated_at?->timestamp ?? 0), now()->addHours(6), function () use ($project, $asset): array {
            $files = $this->readFiles($project, $asset);
            $out = [];
            foreach ($files as $name => $content) {
                foreach (self::parseRuntime($name, $content) as [$product, $version]) {
                    $out[] = [$product, $version, $name];
                }
            }

            return $out;
        });
    }

    /** Archivos que dicen la versión del lenguaje. @var list<string> */
    public const RUNTIME_FILES = ['Dockerfile', 'composer.json', 'package.json', '.nvmrc', '.node-version', '.python-version', 'runtime.txt', 'pyproject.toml', 'go.mod', '.ruby-version'];

    /** @return array<string, string> nombre del archivo => contenido (hasta 200 KB cada uno) */
    private function readFiles(Project $project, SecAsset $asset): array
    {
        $files = [];
        try {
            if ($asset->kind === 'repo') {
                $repo = Repository::where('project_id', $project->id)->first();
                if (! $repo || ! $repo->hasToken()) {
                    return [];
                }
                $client = new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name);
                foreach (self::RUNTIME_FILES as $name) {
                    $content = $client->file($name, $asset->branch ?: $repo->default_branch);
                    if ($content !== null) {
                        $files[$name] = substr($content, 0, 200_000);
                    }
                }
            } elseif ($asset->file_path && Storage::disk('local')->exists($asset->file_path)) {
                $zip = new ZipArchive;
                if ($zip->open(Storage::disk('local')->path($asset->file_path)) === true) {
                    for ($i = 0; $i < min($zip->numFiles, 20_000); $i++) {
                        $path = (string) $zip->getNameIndex($i);
                        $base = basename($path);
                        // Solo en la raíz o en la primera carpeta (los ZIP suelen traer una carpeta del proyecto).
                        if (in_array($base, self::RUNTIME_FILES, true) && substr_count(trim($path, '/'), '/') <= 1 && ! isset($files[$base])) {
                            $stat = $zip->statIndex($i);
                            if (($stat['size'] ?? 0) <= 200_000) {
                                $files[$base] = (string) $zip->getFromIndex($i);
                            }
                        }
                    }
                    $zip->close();
                }
            }
        } catch (GitHubException|Throwable) {
            return $files;
        }

        return $files;
    }

    /** @return list<array{0: string, 1: string}> producto y versión */
    public static function parseRuntime(string $file, string $content): array
    {
        $num = fn (?string $s) => $s !== null && preg_match('/(\d+(?:\.\d+)?)/', $s, $m) ? $m[1] : null;
        $out = [];
        switch ($file) {
            case 'Dockerfile':
                $images = ['php' => 'php', 'node' => 'nodejs', 'python' => 'python', 'golang' => 'go', 'ruby' => 'ruby', 'eclipse-temurin' => 'eclipse-temurin', 'openjdk' => 'eclipse-temurin'];
                if (preg_match_all('/^\s*FROM\s+(?:[\w.\-]+\/)*([\w.\-]+):(\d+(?:\.\d+)?)/mi', $content, $all, PREG_SET_ORDER)) {
                    foreach ($all as $m) {
                        if (isset($images[strtolower($m[1])])) {
                            $out[] = [$images[strtolower($m[1])], $m[2]];
                        }
                    }
                }
                break;
            case 'composer.json':
                $json = json_decode($content, true);
                if (is_array($json) && ($v = $num(is_string($json['require']['php'] ?? null) ? $json['require']['php'] : null))) {
                    $out[] = ['php', $v];
                }
                break;
            case 'package.json':
                $json = json_decode($content, true);
                if (is_array($json) && ($v = $num(is_string($json['engines']['node'] ?? null) ? $json['engines']['node'] : null))) {
                    $out[] = ['nodejs', $v];
                }
                break;
            case '.nvmrc':
            case '.node-version':
                if ($v = $num(trim($content))) {
                    $out[] = ['nodejs', $v];
                }
                break;
            case '.python-version':
            case 'runtime.txt':
                if ($v = $num(trim($content))) {
                    $out[] = ['python', $v];
                }
                break;
            case 'pyproject.toml':
                if (preg_match('/requires-python\s*=\s*["\']([^"\']+)["\']/', $content, $m) && ($v = $num($m[1]))) {
                    $out[] = ['python', $v];
                }
                break;
            case 'go.mod':
                if (preg_match('/^go\s+(\d+\.\d+)/m', $content, $m)) {
                    $out[] = ['go', $m[1]];
                }
                break;
            case '.ruby-version':
                if ($v = $num(trim($content))) {
                    $out[] = ['ruby', $v];
                }
                break;
        }

        return $out;
    }

    // ———————————————————————————————————————————— evaluación

    /** @return array{status: string, cycle: string|null, latest: string|null, eol: string|null, note: string} */
    public function evaluate(string $product, string $version): array
    {
        $cycles = $this->cycles($product);
        if ($cycles === []) {
            return ['status' => 'sin_informacion', 'cycle' => null, 'latest' => null, 'eol' => null, 'note' => 'No hay datos de fin de soporte para esta tecnología.'] + self::noAdvice();
        }
        [$index, $cycle] = self::matchCycle($cycles, $version);
        $latest = isset($cycles[0]['latest']) ? (string) $cycles[0]['latest'] : (string) ($cycles[0]['cycle'] ?? '');
        if ($cycle === null) {
            return ['status' => 'sin_informacion', 'cycle' => null, 'latest' => $latest ?: null, 'eol' => null, 'note' => 'No se encontró la versión '.$version.' en los datos de fin de soporte.'] + self::noAdvice();
        }
        $eolRaw = $cycle['eol'] ?? false;
        $eol = is_string($eolRaw) ? Carbon::parse($eolRaw) : null;
        $passed = $eolRaw === true || ($eol && $eol->isPast());
        $status = match (true) {
            $passed => 'sin_soporte',
            $eol && $eol->lte(now()->addMonths(self::WARN_MONTHS)) => 'por_vencer',
            $index >= 2 => 'desactualizada',
            default => 'al_dia',
        };
        $note = match ($status) {
            'sin_soporte' => 'La versión '.$cycle['cycle'].' ya no tiene soporte de seguridad'.($eol ? ' desde el '.$eol->format('d/m/Y') : '').'.',
            'por_vencer' => 'El soporte de seguridad de la versión '.$cycle['cycle'].' termina el '.$eol->format('d/m/Y').'.',
            'desactualizada' => "Está {$index} versiones detrás de la última.",
            default => $eol ? 'Con soporte hasta el '.$eol->format('d/m/Y').'.' : 'Con soporte vigente.',
        };

        $row = ['status' => $status, 'cycle' => (string) $cycle['cycle'], 'latest' => $latest ?: null, 'eol' => $eol?->toDateString() ?? ($eolRaw === true ? 'vencido' : null), 'note' => $note]
            + self::advise($cycles, $index, $status, $eol);
        $row['action'] = self::actionText($row);

        return $row;
    }

    /**
     * S43-1 y S43-2 · Qué hacer con una versión: el mínimo seguro (el ciclo más cercano, más nuevo, con soporte por más de
     * 6 meses), la recomendada (el ciclo de soporte largo más nuevo con soporte, o el último) y la prioridad con su plazo.
     *
     * @param  list<array<string, mixed>>  $cycles  de la más nueva a la más vieja
     * @return array{priority: string, deadline: string|null, min_version: string|null, recommended_version: string|null, min_eol: string|null, recommended_eol: string|null, min_fix: string|null}
     */
    public static function advise(array $cycles, int $index, string $status, ?Carbon $eol): array
    {
        $supported = fn (array $c) => ($c['eol'] ?? false) === false || (is_string($c['eol']) && Carbon::parse($c['eol'])->gt(now()->addMonths(self::WARN_MONTHS)));
        $label = fn (array $c) => (string) $c['cycle'].(isset($c['latest']) && (string) $c['latest'] !== (string) $c['cycle'] ? ' ('.$c['latest'].')' : '');
        $until = fn (array $c) => is_string($c['eol'] ?? null) ? Carbon::parse($c['eol'])->toDateString() : null;

        $min = null;
        if (in_array($status, ['sin_soporte', 'por_vencer'], true)) {
            for ($j = $index - 1; $j >= 0; $j--) {
                if ($supported($cycles[$j])) {
                    $min = $cycles[$j];
                    break;
                }
            }
        }
        $recommended = null;
        foreach (array_slice($cycles, 0, max(1, $index)) as $c) {
            if (! empty($c['lts']) && ($c['lts'] === true || (is_string($c['lts']) && Carbon::parse($c['lts'])->isPast())) && $supported($c)) {
                $recommended = $c;
                break;
            }
        }
        $recommended ??= $index > 0 ? $cycles[0] : null;
        if ($min && $recommended && (string) $min['cycle'] === (string) $recommended['cycle']) {
            $min = null; // el salto más corto ya es el recomendado: una sola opción
        }

        return [
            'priority' => match ($status) {
                'sin_soporte' => 'urgente',
                'por_vencer' => 'antes',
                'desactualizada' => 'planificar',
                default => 'ninguna',
            },
            'deadline' => $status === 'por_vencer' ? $eol?->toDateString() : null,
            'min_version' => $min ? $label($min) : null, 'min_eol' => $min ? $until($min) : null, 'min_fix' => $min ? (string) ($min['latest'] ?? $min['cycle']) : null,
            'recommended_version' => in_array($status, ['al_dia'], true) || ! $recommended ? null : $label($recommended), 'recommended_eol' => $recommended ? $until($recommended) : null,
        ];
    }

    /** @return array{priority: string, deadline: null, min_version: null, recommended_version: null, min_eol: null, recommended_eol: null, action: string} */
    private static function noAdvice(): array
    {
        return ['priority' => 'revisar', 'deadline' => null, 'min_version' => null, 'recommended_version' => null, 'min_eol' => null, 'recommended_eol' => null, 'min_fix' => null,
            'action' => 'Revisar a mano en la página del fabricante si esta versión sigue con soporte.'];
    }

    /** Texto de «Qué hacer», en una o dos frases. @param  array<string, mixed>  $r */
    public static function actionText(array $r): string
    {
        $date = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : null;
        $min = $r['min_version'] ? "Mínimo seguro: la {$r['min_version']}".($r['min_eol'] ? ', con soporte hasta el '.$date($r['min_eol']) : ', con soporte vigente').' (el salto más corto).' : '';
        $rec = $r['recommended_version'] ? ($r['min_version'] ? ' Recomendada: ' : 'Recomendada: ')."la {$r['recommended_version']}".($r['recommended_eol'] ? ', con soporte hasta el '.$date($r['recommended_eol']) : '').'.' : '';

        return match ($r['priority']) {
            'urgente' => 'Actualizar cuanto antes'.($r['deadline'] ? ' (plazo del hallazgo: '.$date($r['deadline']).')' : '').'. '.trim($min.$rec),
            'antes' => 'Actualizar antes del '.$date($r['deadline']).'. '.trim($min.$rec),
            'planificar' => 'Sigue con soporte: planificar en los próximos meses el paso a la '.($r['recommended_version'] ?? $r['latest']).'.',
            'revisar' => 'Revisar a mano en la página del fabricante si esta versión sigue con soporte.',
            default => 'Nada por ahora.',
        };
    }

    /**
     * Ciclo que corresponde a la versión: primero «mayor.menor» y después «mayor».
     *
     * @param  list<array<string, mixed>>  $cycles
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    public static function matchCycle(array $cycles, string $version): array
    {
        preg_match('/^(\d+)(?:\.(\d+))?/', ltrim($version, 'v^~>=< '), $m);
        if (! $m) {
            return [0, null];
        }
        $candidates = isset($m[2]) && $m[2] !== '' ? ["{$m[1]}.{$m[2]}", $m[1]] : [$m[1]];
        foreach ($candidates as $c) {
            foreach ($cycles as $i => $row) {
                if ((string) ($row['cycle'] ?? '') === $c) {
                    return [$i, $row];
                }
            }
        }

        return [0, null];
    }

    /**
     * Ciclos de endoflife.date (de la más nueva a la más vieja), guardados un día. Si no responde, lo último guardado.
     *
     * @return list<array<string, mixed>>
     */
    public function cycles(string $product): array
    {
        if (! isset(self::CATALOG[$product])) {
            return [];
        }

        return Cache::remember("eol:{$product}", now()->addDay(), function () use ($product): array {
            if (app(IntelSync::class)->state()['offline']) {
                return (array) Cache::get("eol-ultimo:{$product}", []); // modo sin internet: no se consulta afuera
            }
            try {
                $r = Http::timeout(10)->connectTimeout(5)->withOptions(['allow_redirects' => false] + array_filter(['verify' => config('billing.ca_bundle')]))->acceptJson()->get(self::API.$product.'.json');
                if ($r->successful() && is_array($r->json())) {
                    $cycles = array_values(array_filter($r->json(), fn ($c) => is_array($c) && isset($c['cycle'])));
                    Cache::forever("eol-ultimo:{$product}", $cycles);

                    return $cycles;
                }
            } catch (Throwable) {
                // sin conexión: se usa lo último guardado
            }

            return (array) Cache::get("eol-ultimo:{$product}", []);
        });
    }
}
