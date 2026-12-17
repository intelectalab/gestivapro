<?php

namespace App\Console\Commands;

use App\Models\AcceptanceCriterion;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Issue;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Ai\SuspiciousDeps;
use App\Support\Kits\KitImporter;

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
        $this->verification($project);
        $this->kit();
    }

    /**
     * S47 (KIT-04): el kit de muestra en CRM (6 historias de la «Base técnica») y un avance del kit ya terminado, sin llamar
     * a la IA, para ver la pantalla y el manual con datos. CRM no lo usan las pruebas del navegador.
     */
    private function kit(): void
    {
        $project = Project::where('key', 'CRM')->first();
        $file = base_path('tests/fixtures/kits/kit-jira-muestra.csv');
        $carla = User::where('email', 'carla@gsc.test')->first();
        if (! $project || ! $carla || ! is_file($file) || Issue::where('project_id', $project->id)->whereNotNull('kit_code')->exists()) {
            return;
        }
        $importer = app(KitImporter::class);
        $parsed = $importer->parse((string) file_get_contents($file));
        $importer->apply($project, $importer->plan($project, $parsed['items']), $carla, ['file_name' => 'GestivaPro_Jira_Importacion_muestra.csv', 'sha256' => hash_file('sha256', $file), 'kit_version' => '1.9']);

        $run = AiVerification::create(['project_id' => $project->id, 'kind' => 'kit', 'status' => 'terminado',
            'scope' => ['versions' => null, 'reviewers' => [], 'mode' => 'revision', 'independent' => true, 'generators' => ['anthropic'], 'evidence' => 'runner'],
            'estimate_tokens' => 21000, 'estimate_usd' => 0.42, 'parts_total' => 5, 'parts_done' => 5, 'tokens_used' => 14300, 'runner_done' => true, 'requested_by' => $carla->id,
            'summary' => ['provider' => 'openai', 'model' => 'gpt-5', 'mode' => 'revision', 'reviewers' => [], 'independent' => true, 'generators' => ['anthropic']],
            'started_at' => now()->subHours(3), 'finished_at' => now()->subHours(3)->addMinutes(6)]);
        // [código, veredicto, cuántos criterios cumplidos (null = todos), qué falta, archivos]
        $examples = [
            ['TEC-01', 'cumple', null, null, ['database/migrations/2026_11_01_000000_base.php', 'app/Support/Tenancy/Rls.php']],
            ['TEC-02', 'parcial', 3, 'Falta el ajuste de «modo sin internet» por organización y su prueba.', ['app/Support/Organizations/OrgSettings.php']],
            ['TEC-03', 'cumple', null, null, ['app/Support/Organizations/ProvisionOrganization.php', 'config/permissions.php']],
            ['TEC-04', 'no_visto', 0, 'No se ve el registro de runners con su token: falta la pantalla y el comando.', ['app/Models/ScanRunner.php']],
            ['TEC-06', 'sin_evidencia', 0, 'No se encontró código de esta historia.', []],
        ];
        foreach ($examples as [$code, $verdict, $met, $missing, $files]) {
            $issue = Issue::where('project_id', $project->id)->where('kit_code', $code)->first();
            if (! $issue) {
                continue;
            }
            $criteria = $verdict === 'sin_evidencia' ? collect() : AcceptanceCriterion::where('issue_id', $issue->id)->whereNull('retired_at')->orderBy('position')->get();
            $list = $criteria->values()->map(fn ($c, $k) => ['id' => $c->id, 'text' => $c->text, 'met' => $met === null || $k < $met,
                'evidence' => $met === null || $k < $met ? 'Se ve en '.($files[$k % max(1, count($files))] ?? 'el código').'.' : 'No se ve en los archivos revisados.',
                'file' => $met === null || $k < $met ? ($files[$k % max(1, count($files))] ?? null) : null, 'line' => $met === null || $k < $met ? 12 + 7 * $k : null])->all();
            AiVerificationItem::create(['verification_id' => $run->id, 'issue_id' => $issue->id, 'verdict' => $verdict, 'criteria' => $list, 'missing' => $missing,
                'note' => $verdict === 'sin_evidencia' ? 'No se encontró en el repositorio ningún archivo que cite su código ni las palabras de sus criterios.' : null,
                'evidence_files' => array_map(fn ($f) => ['path' => $f, 'source' => 'codigo'], $files), 'evidence_hash' => hash('sha256', $code.implode(',', $files)),
                'agreement' => $code === 'TEC-01' ? 'de_acuerdo' : null, 'agreement_by' => $code === 'TEC-01' ? $carla->id : null, 'agreement_at' => $code === 'TEC-01' ? now()->subHours(2) : null]);
        }
        $counts = AiVerificationItem::where('verification_id', $run->id)->selectRaw('verdict, count(*) as n')->groupBy('verdict')->pluck('n', 'verdict')->map(fn ($n) => (int) $n)->all();
        $run->forceFill(['summary' => ['verdicts' => $counts, 'findings' => []] + $run->summary])->save();
    }

    /** S37 · Una verificación del avance ya terminada (sin llamar a la IA), para ver la pantalla y el manual con datos. */
    private function verification(Project $project): void
    {
        if (AiVerification::where('project_id', $project->id)->exists()) {
            return;
        }
        // Primero las terminadas; si la demo tiene menos de tres, se completa con otras para mostrar los tres casos.
        $done = Issue::where('project_id', $project->id)->whereHas('type', fn ($q) => $q->where('key', '!=', 'requisito'))
            ->orderByRaw("(select case when category = 'terminado' then 0 else 1 end from workflow_states where workflow_states.id = issues.status_id)")
            ->orderBy('number')->limit(3)->get();
        if ($done->isEmpty()) {
            return;
        }
        $carla = User::where('email', 'carla@gsc.test')->first();
        $run = AiVerification::create(['project_id' => $project->id, 'kind' => 'avance', 'status' => 'terminado', 'scope' => ['version_id' => null, 'sprint_id' => null],
            'estimate_tokens' => 18400, 'parts_total' => 2, 'parts_done' => 2, 'tokens_used' => 16950, 'requested_by' => $carla?->id,
            'summary' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5'], 'started_at' => now()->subHours(2), 'finished_at' => now()->subHours(2)->addMinutes(3)]);
        $examples = [
            ['cumple', [['met' => true, 'evidence' => 'El controlador filtra los pagos por el usuario que inicia sesión.', 'file' => 'app/Http/Controllers/PagoController.php', 'line' => 42]], null],
            ['parcial', [['met' => true, 'evidence' => 'La lista muestra fecha, monto y estado.', 'file' => 'resources/js/pages/Pagos.tsx', 'line' => 18], ['met' => false, 'evidence' => 'No hay ninguna ruta ni botón para exportar a Excel.', 'file' => null, 'line' => null]], 'Falta la exportación que pedía el segundo criterio.'],
            ['sin_codigo', [], 'No tiene commits ni pull requests vinculados (se vinculan escribiendo la clave de la incidencia en el commit o el PR).'],
        ];
        foreach ($done->values() as $i => $issue) {
            [$verdict, $rows, $note] = $examples[$i];
            $criteria = AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->get();
            $list = [];
            foreach ($rows as $k => $row) {
                $list[] = ['id' => $criteria[$k]->id ?? null, 'text' => $criteria[$k]->text ?? ($k === 0 ? 'El cliente ve solo sus pagos' : 'Se puede exportar a Excel'), 'met' => $row['met'], 'evidence' => $row['evidence'], 'file' => $row['file'], 'line' => $row['line']];
            }
            AiVerificationItem::create(['verification_id' => $run->id, 'issue_id' => $issue->id, 'verdict' => $verdict, 'criteria' => $list, 'note' => $note]);
        }
        $counts = AiVerificationItem::where('verification_id', $run->id)->selectRaw('verdict, count(*) as n')->groupBy('verdict')->pluck('n', 'verdict')->map(fn ($n) => (int) $n)->all();
        $run->forceFill(['summary' => ['verdicts' => $counts, 'findings' => []] + $run->summary])->save();
    }
}
