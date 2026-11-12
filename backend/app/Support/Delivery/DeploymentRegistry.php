<?php

namespace App\Support\Delivery;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Support\Integrations\Webhooks;
use App\Support\Projects\Activities;
use Illuminate\Support\Carbon;

/**
 * Registro de despliegues: GestivaPro anota qué versión se instaló en cada entorno, no despliega.
 * Cada registro lleva una firma (HMAC-SHA256 con la clave de la aplicación) de sus datos; la base
 * impide borrarlo o cambiar lo firmado, y la firma permite comprobar que nadie lo alteró por fuera.
 */
class DeploymentRegistry
{
    /**
     * @param  array{version_label: string, version_id?: int|null, commit_sha?: string|null, artifact_sha256?: string|null, notes?: string|null, source?: string, external_id?: string|null, status?: string, deployed_by_name?: string|null, deployed_at?: Carbon|null}  $data
     */
    public function record(Project $project, Environment $environment, array $data, ?User $actor, bool $mfaConfirmed): Deployment
    {
        $deployment = new Deployment([
            'project_id' => $project->id,
            'environment_id' => $environment->id,
            'version_id' => $data['version_id'] ?? $this->versionFor($project, $data['version_label']),
            'version_label' => $data['version_label'],
            'commit_sha' => isset($data['commit_sha']) ? strtolower($data['commit_sha']) : null,
            'artifact_sha256' => isset($data['artifact_sha256']) ? strtolower($data['artifact_sha256']) : null,
            'source' => $data['source'] ?? 'manual',
            'external_id' => $data['external_id'] ?? null,
            'status' => $data['status'] ?? 'correcto',
            'notes' => $data['notes'] ?? null,
            'mfa_confirmed' => $mfaConfirmed,
            'deployed_by' => $actor?->id,
            'deployed_by_name' => $actor?->publicName() ?? ($data['deployed_by_name'] ?? null),
            'deployed_at' => ($data['deployed_at'] ?? now())->copy()->startOfSecond(),
        ]);
        $deployment->org_id = $project->org_id;
        $deployment->signature = $this->sign($deployment);
        $deployment->save();

        $by = $deployment->deployed_by_name ?? 'Sistema';
        Activities::log($project, null, 'deploy.create', "Desplegó {$deployment->version_label} en {$environment->name} ({$by})", ['environment' => $environment->name, 'version' => $deployment->version_label]);
        Webhooks::dispatch($project, 'deployment.created', "{$deployment->version_label} se desplegó en {$environment->name}", ['environment' => $environment->name, 'version' => $deployment->version_label, 'commit' => $deployment->commit_sha, 'by' => $by]);

        return $deployment;
    }

    public function isValid(Deployment $deployment): bool
    {
        return $deployment->signature !== null && hash_equals($deployment->signature, $this->sign($deployment));
    }

    /** El último despliegue correcto de cada entorno (lo que está instalado ahora). */
    public function current(Environment $environment): ?Deployment
    {
        return Deployment::where('environment_id', $environment->id)->where('status', 'correcto')->orderByDesc('deployed_at')->orderByDesc('id')->first();
    }

    /** Versión del proyecto que corresponde a una etiqueta: «v2.3.0» o «2.3.0» → 2.3.0 o 2.3. */
    public function versionFor(Project $project, string $label): ?int
    {
        if (preg_match('/^v?(\d+)\.(\d+)(?:\.(\d+))?/i', trim($label), $m) !== 1) {
            return null;
        }
        $candidates = array_filter([isset($m[3]) ? "{$m[1]}.{$m[2]}.{$m[3]}" : null, "{$m[1]}.{$m[2]}"]);

        foreach ($candidates as $name) {
            if ($id = Version::where('project_id', $project->id)->where('name', $name)->value('id')) {
                return (int) $id;
            }
        }

        return null;
    }

    private function sign(Deployment $d): string
    {
        $payload = implode('|', [
            $d->org_id, $d->project_id, $d->environment_id, $d->version_label, $d->commit_sha ?? '', $d->artifact_sha256 ?? '',
            $d->source, $d->external_id ?? '', $d->deployed_by ?? '', $d->deployed_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'), $d->mfa_confirmed ? '1' : '0',
        ]);

        return hash_hmac('sha256', $payload, hash('sha256', 'tfa-deployments|'.config('app.signing_key')));
    }
}
