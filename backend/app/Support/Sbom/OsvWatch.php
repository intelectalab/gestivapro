<?php

namespace App\Support\Sbom;

use App\Models\Finding;
use App\Models\Project;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Support\Delivery\Findings;
use App\Support\Notify\Notifier;
use App\Support\Security\IntelSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Vigilancia de vulnerabilidades nuevas en el inventario (S10-2): una vez al día se consultan en OSV
 * todos los componentes con versión (solo sale el «purl»: ecosistema, nombre y versión; nunca código).
 * Si aparece una vulnerabilidad que el hallazgo todavía no tiene, se crea sin volver a escanear y se
 * avisa a los líderes, diciendo cuántos otros proyectos usan el mismo componente.
 * En modo sin internet se puede cargar un archivo de OSV a mano (mismo resultado).
 */
class OsvWatch
{
    private const BATCH = 500;

    public function __construct(private readonly Sbom $sbom, private readonly Notifier $notifier) {}

    /** @return array{queried: int, new: int} */
    public function run(): array
    {
        $components = SbomComponent::whereNotNull('purl')->whereNotNull('version')->get();
        $byPurl = $components->groupBy(fn ($c) => $this->versioned($c));
        $new = 0;
        foreach ($byPurl->keys()->chunk(self::BATCH) as $chunk) {
            $purls = $chunk->values()->all();
            $response = Http::timeout(30)->retry(2, 2000)->post(rtrim((string) config('services.osv.url', 'https://api.osv.dev'), '/').'/v1/querybatch', ['queries' => array_map(fn ($p) => ['package' => ['purl' => $p]], $purls)]);
            $response->throw();
            foreach ($response->json('results') ?? [] as $i => $result) {
                foreach ($result['vulns'] ?? [] as $v) {
                    $detail = $this->detail((string) $v['id']);
                    foreach ($byPurl[$purls[$i]] ?? [] as $component) {
                        $new += $this->open($component, $detail) ? 1 : 0;
                    }
                }
            }
        }

        return ['queried' => $byPurl->count(), 'new' => $new];
    }

    /**
     * Archivo de OSV cargado a mano (lista de vulnerabilidades en formato OSV JSON).
     *
     * @param  list<array<string, mixed>>  $vulns
     */
    public function load(array $vulns): int
    {
        $components = SbomComponent::whereNotNull('version')->get();
        $new = 0;
        foreach ($vulns as $v) {
            foreach ($v['affected'] ?? [] as $a) {
                $name = $a['package']['name'] ?? null;
                $eco = strtolower((string) ($a['package']['ecosystem'] ?? ''));
                $versions = $a['versions'] ?? [];
                foreach ($components->where('name', $name) as $c) {
                    if (in_array($c->version, $versions, true) && ($eco === '' || $c->ecosystem === null || str_contains($eco, (string) $c->ecosystem) || str_contains((string) $c->ecosystem, $eco))) {
                        $new += $this->open($c, $v) ? 1 : 0;
                    }
                }
            }
        }

        return $new;
    }

    /** Crea el hallazgo si todavía no existe (por activo, componente y vulnerabilidad). */
    private function open(SbomComponent $c, array $v): bool
    {
        $id = (string) ($v['id'] ?? '');
        if ($id === '') {
            return false;
        }
        $cve = collect([$id, ...($v['aliases'] ?? [])])->first(fn ($a) => str_starts_with((string) $a, 'CVE-'));
        $asset = SecAsset::find($c->asset_id);
        // Si un escaneo (Trivy) ya registró el mismo CVE para el paquete, no se duplica.
        if (! $asset || Finding::where('asset_id', $asset->id)->where('package', $c->name)->where(fn ($q) => $q->where('rule_id', $id)->orWhere(fn ($w) => $cve ? $w->where('cve', $cve) : $w->whereRaw('1=0')))->exists()) {
            return false;
        }
        [$severity, $cvss] = $this->severity($v);
        $p = Sbom::priorityFor($asset, $severity, $cve, $cvss);
        $f = new Finding([
            'project_id' => $asset->project_id, 'asset_id' => $asset->id, 'fingerprint' => hash('sha256', 'osv|'.$id.'|'.$c->name.'|'.$c->version),
            'title' => Str::limit($id.': '.($v['summary'] ?? "Vulnerabilidad en {$c->name}"), 255, ''), 'category' => 'sca', 'engine' => 'osv', 'rule_id' => Str::limit($id, 190, ''),
            'cve' => $cve, 'package' => $c->name, 'package_version' => $c->version, 'fixed_version' => $this->fixed($v, $c->name), 'cvss' => $cvss,
            'severity' => $severity, 'priority' => $p['priority'], 'priority_reason' => $p['reason'], 'status' => 'nuevo',
            'description' => Str::limit((string) ($v['details'] ?? ''), 4000, '…'), 'first_seen_at' => now(), 'last_seen_at' => now(),
            'due_on' => Findings::dueOn($asset->org_id, $p['priority'], now()),
        ]);
        $f->org_id = $asset->org_id;
        $f->save();
        Findings::log($f, null, "La vigilancia diaria encontró {$id} para {$c->name} {$c->version} (sin volver a escanear)");
        $project = Project::find($asset->project_id);
        $others = $c->purl ? Sbom::otherProjects($c->purl, $project->id) : 0;
        $this->notifier->send($this->notifier->projectLeads($project), $p['priority'] === 'critica' ? 'finding_critical' : 'sbom_vuln', "Se publicó {$id} para {$c->name} {$c->version} en {$project->name}".($others ? " (también lo usan otros {$others} proyectos)" : ''), "/proyectos/{$project->key}/seguridad/hallazgos/{$f->id}", $project, $p['priority'] === 'critica', "osv:{$f->id}");

        return true;
    }

    private function detail(string $id): array
    {
        return Cache::remember('osv:'.$id, now()->addHours(20), function () use ($id) {
            try {
                return Http::timeout(20)->get(rtrim((string) config('services.osv.url', 'https://api.osv.dev'), '/').'/v1/vulns/'.rawurlencode($id))->throw()->json() ?: ['id' => $id];
            } catch (Throwable) {
                return ['id' => $id];
            }
        });
    }

    /** @return array{0: string, 1: float|null} */
    private function severity(array $v): array
    {
        $label = strtolower((string) ($v['database_specific']['severity'] ?? ''));
        $map = ['critical' => 'critica', 'high' => 'alta', 'moderate' => 'media', 'medium' => 'media', 'low' => 'baja'];
        $cvss = null;
        foreach ($v['severity'] ?? [] as $s) {
            if (is_numeric($s['score'] ?? null)) {
                $cvss = (float) $s['score'];
            }
        }
        if (isset($map[$label])) {
            return [$map[$label], $cvss];
        }

        return [match (true) {
            $cvss === null => 'media', $cvss >= 9 => 'critica', $cvss >= 7 => 'alta', $cvss >= 4 => 'media', default => 'baja'
        }, $cvss];
    }

    private function fixed(array $v, string $name): ?string
    {
        foreach ($v['affected'] ?? [] as $a) {
            foreach ($a['ranges'] ?? [] as $r) {
                foreach ($r['events'] ?? [] as $e) {
                    if (isset($e['fixed'])) {
                        return Str::limit((string) $e['fixed'], 60, '');
                    }
                }
            }
        }

        return null;
    }

    private function versioned(SbomComponent $c): string
    {
        return str_contains((string) $c->purl, '@') ? (string) $c->purl : $c->purl.'@'.$c->version;
    }

    public static function enabled(): bool
    {
        $state = app(IntelSync::class)->state();

        return ! $state['offline'] && ($state['enabled']['osv'] ?? true);
    }
}
