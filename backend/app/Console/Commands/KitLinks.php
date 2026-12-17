<?php

namespace App\Console\Commands;

use App\Models\IssueCodeLink;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Support\Code\IssueMentions;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * S46 (KIT-03) · Vincula con las historias del kit los commits y pull requests que ya estaban sincronizados (antes de
 * importar el kit). Se puede repetir: no duplica vínculos.
 */
class KitLinks extends Command
{
    protected $signature = 'tfa:kit-links {proyecto : clave del proyecto, por ejemplo GPR} {--org= : slug de la organización, si la clave se repite en otra}';

    protected $description = 'Vincula los commits y PR ya sincronizados con las historias del kit por su código';

    public function handle(OrgContext $context): int
    {
        $key = strtoupper((string) $this->argument('proyecto'));
        $projects = $context->runAsSystem(fn () => Project::where('key', $key)
            ->when($this->option('org'), fn ($q) => $q->whereIn('org_id', Organization::where('slug', $this->option('org'))->select('id')))
            ->get(['id', 'org_id']));
        if ($projects->count() !== 1) {
            $this->error($projects->isEmpty() ? "No hay un proyecto {$key}." : "Hay {$projects->count()} proyectos {$key}: indica la organización con --org=slug.");

            return self::FAILURE;
        }
        $row = $projects->first();

        [$commits, $prs, $new] = $context->runForOrg($row->org_id, function () use ($row): array {
            $project = Project::findOrFail($row->id);
            $repoIds = Repository::where('project_id', $project->id)->pluck('id');
            $commits = $prs = $new = 0;
            foreach (RepoCommit::whereIn('repository_id', $repoIds)->cursor() as $commit) {
                $commits++;
                foreach (IssueMentions::find($project, (string) $commit->message) as $issueId) {
                    $new += (int) IssueCodeLink::firstOrCreate(['issue_id' => $issueId, 'commit_id' => $commit->id])->wasRecentlyCreated;
                }
            }
            foreach (RepoPullRequest::whereIn('repository_id', $repoIds)->cursor() as $pr) {
                $prs++;
                foreach (IssueMentions::find($project, $pr->title.' '.$pr->head_branch) as $issueId) {
                    $new += (int) IssueCodeLink::firstOrCreate(['issue_id' => $issueId, 'pull_request_id' => $pr->id])->wasRecentlyCreated;
                }
            }

            return [$commits, $prs, $new];
        });
        $this->info("Revisados {$commits} commits y {$prs} pull requests de {$key}: {$new} vínculos nuevos.");

        return self::SUCCESS;
    }
}
