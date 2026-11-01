<?php

namespace App\Support\Ai;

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
 * Dependencias sospechosas (S12-4), típicas del código hecho con IA que «inventa» paquetes:
 *  - el paquete no existe en el registro público;
 *  - se creó hace menos de 30 días;
 *  - su nombre es casi igual al de un paquete muy usado (por ejemplo «reqeusts» y «requests»).
 * Al registro solo se le envía el nombre del paquete. Sin internet solo se revisa el nombre parecido.
 * Cada una abre un hallazgo de prioridad Alta (motor «dependencias»); se cierra si el componente se va.
 */
class SuspiciousDeps
{
    public const NEW_DAYS = 30;

    private const ECOSYSTEMS = ['npm', 'pypi', 'composer'];

    public function __construct(private readonly Notifier $notifier) {}

    /** @return array{checked: int, opened: int, closed: int} */
    public function run(): array
    {
        $online = ! IntelSync::state()['offline'];
        $checked = $opened = 0;
        $suspicious = [];
        foreach (SbomComponent::whereIn('ecosystem', self::ECOSYSTEMS)->get(['id', 'org_id', 'project_id', 'asset_id', 'name', 'version', 'ecosystem']) as $c) {
            $checked++;
            $reason = $this->reason($c->ecosystem, $c->name, $online);
            if ($reason === null) {
                continue;
            }
            $suspicious[] = $this->fingerprint($c->asset_id, $c->name);
            if ($this->open($c, $reason)) {
                $opened++;
            }
        }

        $closed = 0;
        Finding::where('engine', 'dependencias')->whereIn('status', Finding::OPEN)->get()->each(function (Finding $f) use ($suspicious, &$closed) {
            if (! in_array($f->fingerprint, $suspicious, true)) {
                $f->forceFill(['status' => 'cerrado', 'closed_at' => now()])->save();
                Findings::log($f, null, 'El componente ya no está en el inventario o dejó de ser sospechoso');
                $closed++;
            }
        });

        return ['checked' => $checked, 'opened' => $opened, 'closed' => $closed];
    }

    /** Por qué el paquete es sospechoso, o null si no lo es. */
    public function reason(string $ecosystem, string $name, bool $online): ?string
    {
        $name = Str::lower($name);
        $popular = self::popular($ecosystem);
        if (in_array($name, $popular, true)) {
            return null;
        }
        if ($similar = self::lookalike($name, $popular)) {
            return "nombre casi igual a «{$similar}»";
        }
        if (! $online) {
            return null;
        }
        $info = $this->registry($ecosystem, $name);
        if ($info === null) {
            return null; // el registro no respondió: no se marca nada
        }
        if (! $info['exists']) {
            return 'no existe en el registro público';
        }
        if ($info['created'] && $info['created'] > now()->subDays(self::NEW_DAYS)->getTimestamp()) {
            return 'se publicó hace menos de '.self::NEW_DAYS.' días';
        }

        return null;
    }

    /** @param  list<string>  $popular */
    public static function lookalike(string $name, array $popular): ?string
    {
        $short = str_contains($name, '/') ? substr($name, strpos($name, '/') + 1) : $name;
        foreach ($popular as $p) {
            $pShort = str_contains($p, '/') ? substr($p, strpos($p, '/') + 1) : $p;
            $limit = strlen($pShort) >= 6 ? 2 : 1;
            // Mismo comienzo y casi el mismo nombre: así «preact» no se confunde con «react».
            if ($short !== $pShort && strlen($pShort) >= 4 && $short[0] === $pShort[0] && levenshtein($short, $pShort) <= $limit && ! in_array($name, self::popular('_parecidos_legitimos'), true)) {
                return $p;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function popular(string $ecosystem): array
    {
        static $lists = null;
        $lists ??= json_decode((string) file_get_contents(resource_path('ai/popular_packages.json')), true);

        return $lists[$ecosystem] ?? [];
    }

    /** @return array{exists: bool, created: int|null}|null */
    private function registry(string $ecosystem, string $name): ?array
    {
        return Cache::remember("deps:{$ecosystem}:{$name}", now()->addDays(7), function () use ($ecosystem, $name) {
            $url = match ($ecosystem) {
                'npm' => rtrim((string) config('services.registries.npm', 'https://registry.npmjs.org'), '/').'/'.str_replace('/', '%2F', $name),
                'pypi' => rtrim((string) config('services.registries.pypi', 'https://pypi.org'), '/').'/pypi/'.rawurlencode($name).'/json',
                default => rtrim((string) config('services.registries.packagist', 'https://repo.packagist.org'), '/').'/p2/'.$name.'.json',
            };
            try {
                $r = Http::timeout(10)->acceptJson()->get($url);
            } catch (Throwable) {
                return null;
            }
            if ($r->status() === 404) {
                return ['exists' => false, 'created' => null];
            }
            if (! $r->successful()) {
                return null;
            }
            $json = $r->json() ?? [];
            $created = match ($ecosystem) {
                'npm' => $json['time']['created'] ?? null,
                'pypi' => collect($json['releases'] ?? [])->flatten(1)->pluck('upload_time_iso_8601')->filter()->sort()->first(),
                default => collect($json['packages'][$name] ?? [])->pluck('time')->filter()->sort()->first(),
            };

            return ['exists' => true, 'created' => $created ? strtotime((string) $created) : null];
        });
    }

    private function fingerprint(int $assetId, string $name): string
    {
        return hash('sha256', 'deps|'.$assetId.'|'.Str::lower($name));
    }

    public function open(SbomComponent $c, string $reason): bool
    {
        $fingerprint = $this->fingerprint($c->asset_id, $c->name);
        if (Finding::where('asset_id', $c->asset_id)->where('fingerprint', $fingerprint)->exists()) {
            return false;
        }
        $asset = SecAsset::find($c->asset_id);
        if (! $asset) {
            return false;
        }
        $f = new Finding([
            'project_id' => $asset->project_id, 'asset_id' => $asset->id, 'fingerprint' => $fingerprint,
            'title' => Str::limit("Dependencia sospechosa: {$c->name} ({$reason})", 255, ''), 'category' => 'sospecha', 'engine' => 'dependencias',
            'package' => $c->name, 'package_version' => $c->version, 'severity' => 'alta', 'priority' => 'alta',
            'priority_reason' => 'Dependencia sospechosa (posible paquete inventado o suplantado)', 'status' => 'nuevo',
            'description' => "El componente {$c->name} ({$c->ecosystem}) es sospechoso: {$reason}. Confirma que es el paquete correcto antes de seguir usándolo; un nombre mal escrito puede instalar código malicioso.",
            'first_seen_at' => now(), 'last_seen_at' => now(), 'due_on' => Findings::dueOn($asset->org_id, 'alta', now()),
        ]);
        $f->org_id = $asset->org_id;
        $f->save();
        Findings::log($f, null, "La revisión diaria marcó {$c->name} como dependencia sospechosa: {$reason}");
        $project = Project::find($asset->project_id);
        $this->notifier->send($this->notifier->projectLeads($project), 'sbom_vuln', "Dependencia sospechosa en {$project->name}: {$c->name} ({$reason})", "/proyectos/{$project->key}/seguridad/hallazgos/{$f->id}", $project, false, "deps:{$f->id}");

        return true;
    }
}
