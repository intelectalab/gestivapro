<?php

namespace App\Support\Sbom;

use App\Models\Finding;
use App\Models\Project;
use App\Models\SbomChange;
use App\Models\SbomComponent;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\VulnIntel;
use App\Support\Delivery\DeliverySettings;
use App\Support\Delivery\Findings;
use App\Support\Organizations\OrgSettings;
use App\Support\Security\Priority;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inventario de componentes (S10-1) y licencias (S10-3):
 *  - el SBOM (CycloneDX o SPDX) del escaneo de la rama principal pasa a ser el inventario vigente del activo;
 *  - se anota qué se agregó, quitó o cambió de versión;
 *  - cada componente se clasifica con la política de licencias; una licencia prohibida abre un hallazgo
 *    de prioridad Alta (categoría «licencia»), que se cierra solo si el componente se va o la política cambia.
 */
class Sbom
{
    public const MAX_COMPONENTS = 20000;

    /** @return list<array{name: string, version: ?string, purl: ?string, ecosystem: ?string, license: ?string}> */
    public static function components(string $format, array $data): array
    {
        $out = [];
        if ($format === 'cyclonedx') {
            $walk = function (array $list) use (&$walk, &$out): void {
                foreach ($list as $c) {
                    if (! is_array($c) || empty($c['name'])) {
                        continue;
                    }
                    $licenses = [];
                    foreach ($c['licenses'] ?? [] as $l) {
                        $licenses[] = $l['expression'] ?? ($l['license']['id'] ?? ($l['license']['name'] ?? null));
                    }
                    $purl = isset($c['purl']) ? (string) $c['purl'] : null;
                    $name = isset($c['group']) && $c['group'] !== '' && ! str_contains((string) $c['name'], '/') ? $c['group'].'/'.$c['name'] : (string) $c['name'];
                    $out[] = ['name' => Str::limit($name, 200, ''), 'version' => isset($c['version']) ? Str::limit((string) $c['version'], 100, '') : null, 'purl' => $purl ? Str::limit($purl, 500, '') : null, 'ecosystem' => self::ecosystem($purl), 'license' => ($l = implode(' AND ', array_filter($licenses))) !== '' ? Str::limit($l, 255, '') : null];
                    if (! empty($c['components'])) {
                        $walk($c['components']);
                    }
                }
            };
            $walk($data['components'] ?? []);
        } elseif ($format === 'spdx') {
            foreach ($data['packages'] ?? [] as $p) {
                if (empty($p['name']) || ($p['SPDXID'] ?? '') === 'SPDXRef-DOCUMENT') {
                    continue;
                }
                $purl = collect($p['externalRefs'] ?? [])->firstWhere('referenceType', 'purl')['referenceLocator'] ?? null;
                $license = collect([$p['licenseConcluded'] ?? null, $p['licenseDeclared'] ?? null])->first(fn ($l) => $l && ! in_array($l, ['NOASSERTION', 'NONE'], true));
                $out[] = ['name' => Str::limit((string) $p['name'], 200, ''), 'version' => isset($p['versionInfo']) ? Str::limit((string) $p['versionInfo'], 100, '') : null, 'purl' => $purl ? Str::limit($purl, 500, '') : null, 'ecosystem' => self::ecosystem($purl), 'license' => $license ? Str::limit($license, 255, '') : null];
            }
        }

        return array_slice($out, 0, self::MAX_COMPONENTS);
    }

    public static function ecosystem(?string $purl): ?string
    {
        return $purl && preg_match('#^pkg:([a-z0-9.+-]+)/#i', $purl, $m) === 1 ? strtolower($m[1]) : null;
    }

    /** Toma el SBOM como inventario vigente si el escaneo es de la rama principal (o no dice rama). */
    public function ingest(ScanJob $job, SecAsset $asset, string $format, array $data): ?int
    {
        if ($job->branch && $asset->branch && $job->branch !== $asset->branch) {
            return null; // un SBOM de otra rama no reemplaza el inventario
        }
        $list = self::components($format, $data);
        $policy = $this->policy($asset->org_id);
        $current = SbomComponent::where('asset_id', $asset->id)->get()->keyBy(fn ($c) => ($c->ecosystem ?? '').'|'.$c->name);
        $seen = [];

        foreach ($list as $c) {
            $key = ($c['ecosystem'] ?? '').'|'.$c['name'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $status = Licenses::status($c['license'], $policy);
            $row = $current[$key] ?? null;
            if (! $row) {
                $row = new SbomComponent(['project_id' => $asset->project_id, 'asset_id' => $asset->id, 'first_seen_at' => now()]);
                $row->org_id = $asset->org_id;
                $this->change($asset, $job, 'agregado', $c['name'], null, $c['version']);
            } elseif ($row->version !== $c['version']) {
                $this->change($asset, $job, 'actualizado', $c['name'], $row->version, $c['version']);
            }
            $row->fill($c + ['license_status' => $status, 'job_id' => $job->id])->save();
        }
        foreach ($current as $key => $row) {
            if (! isset($seen[$key])) {
                $this->change($asset, $job, 'quitado', $row->name, $row->version, null);
                $row->delete();
            }
        }
        $this->syncLicenseFindings($asset, $job);

        return count($seen);
    }

    /** Recalcula los estados de licencia de toda la organización (al cambiar la política). */
    public function reclassify(string $orgId): void
    {
        $policy = $this->policy($orgId);
        SbomComponent::orderBy('id')->each(function (SbomComponent $c) use ($policy) {
            $s = Licenses::status($c->license, $policy);
            if ($s !== $c->license_status) {
                $c->forceFill(['license_status' => $s])->save();
            }
        });
        foreach (SecAsset::whereIn('id', SbomComponent::distinct()->select('asset_id'))->get() as $asset) {
            $this->syncLicenseFindings($asset, null);
        }
    }

    /** Un hallazgo por componente con licencia prohibida; se cierra si ya no lo está. */
    public function syncLicenseFindings(SecAsset $asset, ?ScanJob $job): void
    {
        $prohibited = SbomComponent::where('asset_id', $asset->id)->where('license_status', 'prohibida')->get();
        $keep = [];
        foreach ($prohibited as $c) {
            $fp = hash('sha256', 'licencia|'.($c->ecosystem ?? '').'|'.$c->name);
            $keep[] = $fp;
            $f = Finding::where('asset_id', $asset->id)->where('fingerprint', $fp)->first();
            $title = "Licencia prohibida: {$c->name} ({$c->license})";
            if (! $f) {
                $f = new Finding(['project_id' => $asset->project_id, 'asset_id' => $asset->id, 'fingerprint' => $fp, 'category' => 'licencia', 'engine' => 'licencias', 'severity' => 'alta', 'priority' => 'alta', 'priority_reason' => 'Alta: licencia prohibida por la política de la organización', 'status' => 'nuevo', 'first_seen_at' => now(), 'first_seen_job_id' => $job?->id, 'due_on' => Findings::dueOn($asset->org_id, 'alta', now())]);
                $f->org_id = $asset->org_id;
            } elseif ($f->status === 'cerrado') {
                $f->forceFill(['status' => 'nuevo', 'closed_at' => null, 'reopened_count' => $f->reopened_count + 1]);
            }
            $f->fill(['title' => Str::limit($title, 255, ''), 'package' => $c->name, 'package_version' => $c->version, 'rule_id' => Str::limit((string) $c->license, 190, ''), 'description' => "La licencia «{$c->license}» está prohibida por la política de licencias de la organización. Reemplaza el componente o pide una excepción (riesgo aceptado) con su justificación.", 'last_seen_at' => now(), 'last_seen_job_id' => $job?->id ?? $f->last_seen_job_id])->save();
            if ($f->wasRecentlyCreated) {
                Findings::log($f, null, 'Se detectó una licencia prohibida en el inventario');
            }
        }
        Finding::where('asset_id', $asset->id)->where('category', 'licencia')->whereIn('status', Finding::OPEN)->whereNotIn('fingerprint', $keep ?: [''])->get()->each(function (Finding $f) {
            $f->forceFill(['status' => 'cerrado', 'closed_at' => now()])->save();
            Findings::log($f, null, 'El componente ya no está o su licencia dejó de estar prohibida: se cerró');
        });
    }

    /** @return array<string, string> */
    public function policy(string $orgId): array
    {
        $stored = app(OrgContext::class)->runForOrg($orgId, fn () => app(OrgSettings::class)->get('licenses'));

        return array_merge(Licenses::DEFAULT_POLICY, array_intersect_key($stored, Licenses::DEFAULT_POLICY));
    }

    private function change(SecAsset $asset, ScanJob $job, string $change, string $name, ?string $from, ?string $to): void
    {
        $row = new SbomChange(['asset_id' => $asset->id, 'job_id' => $job->id, 'change' => $change, 'name' => $name, 'from_version' => $from, 'to_version' => $to]);
        $row->org_id = $asset->org_id;
        $row->save();
    }

    /** Exportar el inventario de un activo (S10-5). */
    public function export(SecAsset $asset, Project $project, string $format): array
    {
        $components = SbomComponent::where('asset_id', $asset->id)->orderBy('name')->get();
        $serial = 'urn:uuid:'.Str::uuid();
        if ($format === 'cyclonedx') {
            return [
                'bomFormat' => 'CycloneDX', 'specVersion' => '1.5', 'serialNumber' => $serial, 'version' => 1,
                'metadata' => ['timestamp' => now()->toIso8601ZuluString(), 'tools' => ['components' => [['type' => 'application', 'name' => 'Sello de Software']]], 'component' => ['type' => 'application', 'name' => $asset->name, 'bom-ref' => 'asset-'.$asset->id]],
                'components' => $components->map(fn (SbomComponent $c) => array_filter(['type' => 'library', 'bom-ref' => 'c-'.$c->id, 'name' => $c->name, 'version' => $c->version, 'purl' => $c->purl, 'licenses' => $c->license ? [['expression' => $c->license]] : null]))->values()->all(),
            ];
        }

        return [
            'spdxVersion' => 'SPDX-2.3', 'dataLicense' => 'CC0-1.0', 'SPDXID' => 'SPDXRef-DOCUMENT', 'name' => "{$project->key} · {$asset->name}",
            'documentNamespace' => 'https://taskflow.local/spdx/'.$asset->id.'/'.Str::uuid(),
            'creationInfo' => ['created' => now()->toIso8601ZuluString(), 'creators' => ['Tool: Sello de Software']],
            'packages' => $components->map(fn (SbomComponent $c) => array_filter(['SPDXID' => 'SPDXRef-Package-'.$c->id, 'name' => $c->name, 'versionInfo' => $c->version, 'downloadLocation' => 'NOASSERTION', 'licenseConcluded' => $c->license ?: 'NOASSERTION', 'licenseDeclared' => $c->license ?: 'NOASSERTION', 'externalRefs' => $c->purl ? [['referenceCategory' => 'PACKAGE-MANAGER', 'referenceType' => 'purl', 'referenceLocator' => $c->purl]] : null]))->values()->all(),
        ];
    }

    /** Prioridad de un hallazgo de vulnerabilidad nuevo encontrado por la vigilancia (S10-2). */
    public static function priorityFor(SecAsset $asset, string $severity, ?string $cve, ?float $cvss): array
    {
        $intel = $cve ? VulnIntel::find($cve) : null;

        return Priority::compute($severity, $cve, $asset->criticality, $intel, $cvss, DeliverySettings::forOrg($asset->org_id));
    }

    /** Proyectos de la organización que usan el mismo componente y versión (para el aviso). */
    public static function otherProjects(string $purl, int $exceptProject): int
    {
        return (int) DB::table('sbom_components')->where('purl', $purl)->where('project_id', '!=', $exceptProject)->distinct()->count('project_id');
    }
}
