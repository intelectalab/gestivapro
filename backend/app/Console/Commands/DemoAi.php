<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Support\Ai\SuspiciousDeps;

/**
 * S12 · Datos de demostración del riesgo IA en PCL (solo local): seis meses de PR y commits, algunos
 * grandes sin revisión y con coautor IA, y una dependencia con nombre casi igual a «lodash».
 */
class DemoAi
{
    public function create(): void
    {
        $project = Project::where('key', 'PCL')->first();
        $repo = $project ? Repository::where('project_id', $project->id)->first() : null;
        if (! $repo || RepoCommit::where('repository_id', $repo->id)->where('message', 'ilike', '%co-authored-by%')->exists()) {
            return;
        }
        // Por mes (de hace 5 meses a este): [PR grandes sin revisión, PR grandes revisados, commits con IA, commits sin IA]
        $months = [[1, 2, 1, 6], [2, 2, 2, 6], [2, 1, 3, 5], [3, 1, 4, 4], [3, 1, 3, 5], [2, 1, 3, 4]];
        $n = 300;
        foreach ($months as $i => [$unreviewed, $reviewed, $ai, $human]) {
            $base = now()->startOfMonth()->subMonths(5 - $i)->addDays(3);
            if ($base->isFuture()) {
                $base = now()->subDays(2);
            }
            foreach (array_merge(array_fill(0, $unreviewed, 'pendiente'), array_fill(0, $reviewed, 'aprobada')) as $k => $review) {
                RepoPullRequest::create(['repository_id' => $repo->id, 'number' => ++$n, 'title' => 'Cambios del módulo de pagos', 'author_login' => 'luis-p', 'author_name' => 'Luis P.', 'state' => 'fusionado', 'head_branch' => "feature/pagos-{$n}", 'head_sha' => sha1("ai{$n}"), 'additions' => 520 + 37 * $k, 'deletions' => 40, 'review_state' => $review, 'reviews' => [], 'opened_at' => $base->copy()->addDays($k), 'merged_at' => $base->copy()->addDays($k + 1)]);
            }
            for ($k = 0; $k < $ai + $human; $k++) {
                $message = $k < $ai ? "Genera validaciones del formulario de pagos\n\nCo-Authored-By: Claude <noreply@anthropic.com>" : 'Ajusta textos de la pantalla de pagos';
                RepoCommit::create(['repository_id' => $repo->id, 'sha' => sha1("aic{$i}-{$k}"), 'message' => $message, 'author_name' => 'Luis Paredes', 'author_login' => 'luis-p', 'committed_at' => $base->copy()->addDays($k % 20)->setTime(10 + $k % 8, 15)]);
            }
        }

        $asset = SecAsset::where('project_id', $project->id)->where('kind', 'repo')->first();
        if ($asset) {
            $component = SbomComponent::firstOrCreate(['asset_id' => $asset->id, 'ecosystem' => 'npm', 'name' => 'lodahs'], ['project_id' => $project->id, 'version' => '1.0.2', 'purl' => 'pkg:npm/lodahs@1.0.2', 'license' => 'MIT', 'license_status' => 'permitida', 'first_seen_at' => now()->subDays(6)]);
            app(SuspiciousDeps::class)->open($component, 'nombre casi igual a «lodash»');
        }
    }
}
