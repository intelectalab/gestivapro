<?php

namespace App\Support\Delivery;

use App\Models\Delivery;
use App\Models\DeliveryCommit;
use App\Models\DeliveryTask;
use App\Models\Issue;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\TestRun;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * S28 (ENT-01, RN-160): los expedientes de entrega.
 *  - Se crean al llegar el primer resultado de un PR desde el CI (o de un commit de otra rama), o al
 *    sincronizar un PR abierto desde GitHub.
 *  - Clave: «pr:<activo>:<número>» o «sha:<activo>:<rama>:<commit>»: un mismo PR es siempre un mismo expediente.
 *  - Un commit nuevo vuelve a «revisión automática» (y en S29 anula la aprobación); lo anterior queda en el historial.
 */
class Deliveries
{
    public function __construct(private readonly DeliveryGate $gate) {}

    /** Desde un escaneo de rama o de pull request que llegó del CI. */
    public function fromScan(ScanJob $job): ?Delivery
    {
        if (! $job->isBranchScan() || ! $job->commit_sha || strlen($job->commit_sha) !== 40) {
            return null;
        }
        $key = $job->pr_number ? "pr:{$job->asset_id}:{$job->pr_number}" : "sha:{$job->asset_id}:{$job->branch}:{$job->commit_sha}";
        $delivery = $this->open($job->project_id, $job->asset_id, $key, [
            'pr_number' => $job->pr_number,
            'source_branch' => $job->pr_number ? $job->source_branch : $job->branch,
            'target_branch' => $job->pr_number ? $job->branch : null,
        ]);
        $this->commit($delivery, $job->commit_sha, $job->commit_sha, 'escaneo');
        $this->linkTasks($delivery, trim(($delivery->title ?? '').' '.($delivery->source_branch ?? '')));
        $this->gate->evaluate($delivery);

        return $delivery;
    }

    /** S29 (PRU-01): resultados de pruebas de un PR desde el CI: abren o actualizan su expediente. */
    public function fromTests(TestRun $run, SecAsset $asset, ?int $pr, ?string $sourceBranch, ?string $targetBranch): ?Delivery
    {
        if (! $pr || ! $run->commit_sha || strlen($run->commit_sha) !== 40) {
            return null;
        }
        $delivery = $this->open($asset->project_id, $asset->id, "pr:{$asset->id}:{$pr}", ['pr_number' => $pr, 'source_branch' => $sourceBranch, 'target_branch' => $targetBranch]);
        $this->commit($delivery, $run->commit_sha, $run->tested_sha, 'pruebas');
        $run->forceFill(['delivery_id' => $delivery->id])->save();
        $this->linkTasks($delivery, trim(($delivery->title ?? '').' '.($delivery->source_branch ?? '')));
        $this->gate->evaluate($delivery);

        return $delivery;
    }

    /**
     * Desde la sincronización de GitHub: crea el expediente de un PR abierto, anota su commit y sus autores,
     * y marca «fusionado» (con la alerta «fusionado sin aprobación» si no estaba aprobado).
     *
     * @param  list<string>  $authors
     */
    public function fromPullRequest(Repository $repo, RepoPullRequest $pr, ?string $baseBranch, array $authors, ?array $files = null): ?Delivery
    {
        $asset = SecAsset::where('project_id', $repo->project_id)->where('kind', 'repo')->where('active', true)->get()
            ->first(fn (SecAsset $a) => str_ends_with(strtolower(rtrim($a->ref, '/')), strtolower("/{$repo->owner}/{$repo->name}")));
        if (! $asset) {
            return null;
        }
        $key = "pr:{$asset->id}:{$pr->number}";
        $existing = Delivery::where('delivery_key', $key)->first();
        if (! $existing && $pr->state !== 'abierto') {
            return null; // PR viejos ya cerrados: no se crean expedientes hacia atrás
        }
        $delivery = $existing ?? $this->open($repo->project_id, $asset->id, $key, ['pr_number' => $pr->number]);
        $delivery->fill([
            'title' => Str::limit((string) $pr->title, 250),
            'source_branch' => $pr->head_branch,
            'target_branch' => $baseBranch ?: $delivery->target_branch,
            'author_logins' => array_values(array_unique([...(array) $delivery->author_logins, ...array_filter($authors)])),
        ])->save();
        if ($pr->head_sha && strlen($pr->head_sha) === 40) {
            $headChanged = $delivery->head_sha !== strtolower($pr->head_sha);
            $this->commit($delivery, $pr->head_sha, null, 'github');
            if (($headChanged || $delivery->changed_files === null) && $files !== null) {
                $delivery->forceFill(['changed_files' => $files])->save();
            }
        }
        $this->linkTasks($delivery, $pr->title.' '.$pr->head_branch);

        if ($pr->state === 'fusionado' && ! in_array($delivery->state, Delivery::FINAL, true)) {
            $approved = $delivery->state === 'aprobado';
            $delivery->forceFill(['state' => 'fusionado', 'merged_at' => $pr->merged_at ?? now(), 'merged_without_approval' => ! $approved])->save();
            if (! $approved) {
                $project = Project::find($delivery->project_id);
                $notifier = app(Notifier::class);
                $notifier->send($notifier->projectLeads($project), 'delivery_warning', "{$project->key}: el PR #{$pr->number} se fusionó sin aprobación en GestivaPro", "/proyectos/{$project->key}/entregas/{$delivery->id}", $project, true, "delivery:{$delivery->id}:sin-aprobacion");
                Activities::log($project, null, 'delivery.merged_unapproved', "El PR #{$pr->number} se fusionó sin aprobación en GestivaPro");
            }

            return $delivery;
        }
        $this->gate->evaluate($delivery);

        return $delivery;
    }

    /** @param  array<string, mixed>  $attributes */
    private function open(int $projectId, int $assetId, string $key, array $attributes): Delivery
    {
        return DB::transaction(function () use ($projectId, $assetId, $key, $attributes): Delivery {
            $delivery = Delivery::where('delivery_key', $key)->lockForUpdate()->first();
            if ($delivery) {
                $delivery->fill(array_filter($attributes, fn ($v) => $v !== null))->save();

                return $delivery;
            }
            $delivery = new Delivery(['project_id' => $projectId, 'asset_id' => $assetId, 'delivery_key' => $key, 'state' => 'abierto'] + $attributes);
            $delivery->org_id = Project::whereKey($projectId)->value('org_id');
            $delivery->save();
            Activities::log(Project::find($projectId), null, 'delivery.created', 'Se abrió el expediente de entrega '.$delivery->label());

            return $delivery;
        });
    }

    /** Anota un commit. Si es nuevo, el expediente vuelve a la revisión automática. */
    public function commit(Delivery $delivery, string $headSha, ?string $testedSha, string $source): void
    {
        $headSha = strtolower($headSha);
        $row = DeliveryCommit::firstOrNew(['delivery_id' => $delivery->id, 'head_sha' => $headSha]);
        $row->fill(['tested_sha' => $testedSha ? strtolower($testedSha) : $row->tested_sha, 'source' => $row->source ?? $source]);
        $row->org_id = $delivery->org_id;
        $row->save();

        if ($delivery->head_sha !== $headSha) {
            $wasDecided = in_array($delivery->state, ['aprobado', 'rechazado', 'correccion', 'qa', 'seguridad', 'aprobacion'], true);
            $delivery->forceFill([
                'head_sha' => $headSha,
                'tested_sha' => $testedSha ? strtolower($testedSha) : $delivery->tested_sha,
                'state' => in_array($delivery->state, [...Delivery::FINAL, 'bloqueado'], true) ? $delivery->state : 'revision_automatica',
            ])->save();
            if ($wasDecided) {
                app(DeliveryApprovals::class)->revokeForNewCommit($delivery);
            }
        } elseif ($testedSha) {
            $delivery->forceFill(['tested_sha' => strtolower($testedSha)])->save();
        }
    }

    /** Vincula las incidencias cuya clave (PCL-123) aparece en el título o en la rama. */
    public function linkTasks(Delivery $delivery, string $text): void
    {
        $project = Project::find($delivery->project_id);
        if (! $project || ! preg_match_all('/\b'.preg_quote($project->key, '/').'-(\d+)\b/i', $text, $m)) {
            return;
        }
        $ids = Issue::where('project_id', $project->id)->whereIn('number', array_map('intval', $m[1]))->pluck('id');
        foreach ($ids as $issueId) {
            $task = DeliveryTask::firstOrNew(['delivery_id' => $delivery->id, 'issue_id' => $issueId]);
            if (! $task->exists) {
                $task->linked_by = 'auto';
                $task->org_id = $delivery->org_id;
                $task->save();
            }
        }
    }
}
