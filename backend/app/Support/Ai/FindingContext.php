<?php

namespace App\Support\Ai;

use App\Models\Finding;
use App\Models\Repository;
use App\Models\SbomComponent;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Support\Code\GitHubClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * D-CIB-1 · Lo que la IA necesita para opinar sobre un hallazgo: en código, las líneas de alrededor (del commit escaneado);
 * en librerías, la versión instalada, la que lo corrige y en qué parte del proyecto se declara (producción o desarrollo).
 * Las claves y los datos personales encontrados nunca se leen del repositorio: de esos solo va el fragmento oculto del
 * escaneo. Si GitHub no responde, se revisa con lo que hay y se le dice a la IA.
 */
class FindingContext
{
    /** Líneas antes y después del problema, y desde el inicio cuando el escaneo no dice la línea. */
    private const AROUND = 20;

    private const FROM_START = 60;

    private const MAX_CHARS = 5000;

    private const MAX_FILE_BYTES = 200_000;

    private const MAX_MANIFESTS = 12;

    /** Caracteres que suma, para el cálculo del costo. */
    public const CODE_CHARS = 2400;

    public const PACKAGE_CHARS = 500;

    private const SECTIONS = ['require' => 'producción', 'require-dev' => 'solo desarrollo', 'dependencies' => 'producción', 'devDependencies' => 'solo desarrollo', 'optionalDependencies' => 'opcional', 'peerDependencies' => 'la pone quien la usa'];

    /** @var array<string, array{0: GitHubClient, 1: string}|null> cliente y versión del código por activo */
    private array $clients = [];

    /** @var array<string, string|null> */
    private array $files = [];

    private bool $failed = false;

    /**
     * @param  Collection<int, Finding>  $findings
     * @return array<int, string> texto por número de hallazgo
     */
    public function for(Collection $findings): array
    {
        $out = [];
        foreach ($findings as $f) {
            $parts = array_filter([$this->package($f), $this->code($f)]);
            if ($parts !== []) {
                $out[$f->id] = implode("\n", $parts);
            }
        }

        return $out;
    }

    /** ¿Se puede leer su código? Nunca en claves ni datos personales. */
    public static function readsCode(Finding $f): bool
    {
        return ! $f->package && $f->file && $f->category === 'sast' && ! in_array($f->engine, ['gitleaks', 'datos'], true)
            && ! str_contains((string) $f->file, '..') && Verification::reviewable(self::path($f), 1);
    }

    private function code(Finding $f): ?string
    {
        if (! self::readsCode($f) || ! ($client = $this->client($f))) {
            return null;
        }
        $content = $this->file($client, self::path($f));
        if ($content === null || ! mb_check_encoding($content, 'UTF-8')) {
            return $this->failed ? 'Código: (no se pudo leer el repositorio en este momento)' : null;
        }
        $lines = preg_split('/\R/', $content) ?: [];
        $line = (int) $f->line;
        if ($line > count($lines)) {
            return null;
        }
        // Se limpia el archivo entero antes de recortar: una clave de varias líneas (BEGIN PRIVATE KEY…) puede empezar
        // fuera del recorte y entonces no se reconocería.
        $clean = preg_split('/\R/', Verification::clean(implode("\n", $lines))) ?: [];
        if (count($clean) !== count($lines)) {
            return 'Código: (el archivo tiene una clave: no se envía; solo va el fragmento del escaneo)';
        }
        $from = $line > 0 ? max(1, $line - self::AROUND) : 1;
        $to = min(count($lines), $line > 0 ? $line + self::AROUND : self::FROM_START);
        $text = '';
        for ($i = $from; $i <= $to; $i++) {
            $text .= $i.($i === $line ? ' > ' : ' | ').Str::limit($clean[$i - 1], 400, '…')."\n";
        }

        return "Código del archivo, líneas {$from} a {$to} de ".count($lines).($line > 0 ? ' (con «>» la línea del hallazgo)' : ' (el escaneo no dijo la línea)').":\n".Str::limit(rtrim($text), self::MAX_CHARS, '…');
    }

    private function package(Finding $f): ?string
    {
        if (! $f->package) {
            return null;
        }
        $text = 'Librería: '.Verification::clean((string) $f->package).' · versión instalada: '.($f->package_version ?: 'no se sabe').' · versión que lo corrige: '.($f->fixed_version ?: 'no se conoce').($f->cve ? " · {$f->cve}" : '');
        $client = $this->client($f);
        $where = $client ? $this->declared($client, $f) : null;

        return $text.($where ? "\nUso: {$where}" : '');
    }

    /** @param  array{0: GitHubClient, 1: string}  $client */
    private function declared(array $client, Finding $f): ?string
    {
        $map = $this->manifests($client, $f);
        if ($map === null) {
            return null;
        }
        $found = $map['packages'][Str::lower((string) $f->package)] ?? [];
        if ($found !== []) {
            return 'declarada en '.implode('; ', array_slice($found, 0, 5)).'.';
        }
        $ecosystem = SbomComponent::where('asset_id', $f->asset_id)->where('name', $f->package)->value('ecosystem');

        return in_array($ecosystem, $map['ecosystems'], true) ? 'no está declarada en el proyecto: la trae otra librería (dependencia indirecta).' : null;
    }

    /**
     * Librerías declaradas en los composer.json y package.json del proyecto. Se guarda 1 hora: la usan todos los grupos.
     *
     * @param  array{0: GitHubClient, 1: string}  $client
     * @return array{packages: array<string, list<string>>, ecosystems: list<string>}|null
     */
    private function manifests(array $client, Finding $f): ?array
    {
        $key = "ia-manifiestos:{$f->asset_id}:".hash('sha256', $client[1]);
        if ($cached = Cache::get($key)) {
            return $cached;
        }
        if ($this->failed) {
            return null;
        }
        try {
            $paths = array_values(array_filter(array_column($client[0]->tree($client[1])['files'], 'path'),
                fn (string $p) => in_array(basename($p), ['composer.json', 'package.json'], true) && Verification::reviewable($p, 1)));
        } catch (Throwable) {
            $this->failed = true;

            return null;
        }
        usort($paths, fn (string $a, string $b) => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        $map = ['packages' => [], 'ecosystems' => []];
        foreach (array_slice($paths, 0, self::MAX_MANIFESTS) as $path) {
            $json = json_decode((string) $this->file($client, $path), true);
            if (! is_array($json)) {
                continue;
            }
            $map['ecosystems'][] = basename($path) === 'composer.json' ? 'composer' : 'npm';
            foreach (self::SECTIONS as $section => $label) {
                foreach (is_array($json[$section] ?? null) ? array_keys($json[$section]) : [] as $name) {
                    $map['packages'][Str::lower((string) $name)][] = Str::limit($path, 150)." ({$label})";
                }
            }
        }
        // Con más manifiestos de los que se leen, o si uno falló, «no está declarada» podría ser falso.
        $map['ecosystems'] = $this->failed || count($paths) > self::MAX_MANIFESTS ? [] : array_values(array_unique($map['ecosystems']));
        if (! $this->failed) {
            Cache::put($key, $map, now()->addHour());
        }

        return $map;
    }

    /** @return array{0: GitHubClient, 1: string}|null null si el activo no es el repositorio conectado */
    private function client(Finding $f): ?array
    {
        $commit = $f->last_seen_job_id ? ScanJob::whereKey($f->last_seen_job_id)->value('commit_sha') : null;
        $key = $f->asset_id.'|'.$commit;
        if (! array_key_exists($key, $this->clients)) {
            $asset = SecAsset::find($f->asset_id);
            $repo = Repository::where('project_id', $f->project_id)->first();
            $same = $asset?->kind === 'repo' && $repo?->token_encrypted
                && collect([$asset->ref, $asset->name])->contains(fn ($v) => (bool) preg_match('#(^|[/:])'.preg_quote("{$repo->owner}/{$repo->name}", '#').'(\.git)?/?$#i', trim((string) $v)));
            $this->clients[$key] = $same ? [new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name), $commit ?: ($asset->branch ?: ($repo->default_branch ?: 'main'))] : null;
        }

        return $this->clients[$key];
    }

    /** @param  array{0: GitHubClient, 1: string}  $client */
    private function file(array $client, string $path): ?string
    {
        $key = $client[1].'|'.$path;
        if (! array_key_exists($key, $this->files) && ! $this->failed) {
            try {
                $this->files[$key] = $client[0]->fileWithSha($path, $client[1], self::MAX_FILE_BYTES)['content'] ?? null;
            } catch (Throwable) {
                $this->failed = true; // no se insiste con los demás hallazgos del grupo
            }
        }

        return $this->files[$key] ?? null;
    }

    private static function path(Finding $f): string
    {
        return (string) preg_replace('#^(\./|/)+#', '', str_replace('\\', '/', (string) $f->file));
    }
}
