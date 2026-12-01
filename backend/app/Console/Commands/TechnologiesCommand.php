<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Project;
use App\Models\SecAsset;
use App\Support\Sbom\Technologies;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Throwable;

/** S40 · Revisión diaria de versiones: abre los hallazgos de tecnologías sin soporte o por vencer y cierra los que ya no aplican. */
class TechnologiesCommand extends Command
{
    protected $signature = 'tfa:tecnologias';

    protected $description = 'Revisa las versiones de lenguajes y frameworks de cada proyecto contra su fin de soporte (endoflife.date)';

    public function handle(OrgContext $context, Technologies $technologies): int
    {
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $context->runForOrg($orgId, function () use ($orgId, $technologies): void {
                $projects = Project::whereIn('id', SecAsset::where('active', true)->distinct()->pluck('project_id'))->where('status', '!=', 'archivado')->get();
                foreach ($projects as $project) {
                    try {
                        $r = $technologies->refresh($project);
                        $this->line("{$project->key}: ".count($r['rows'])." tecnologías, {$r['opened']} hallazgos nuevos, {$r['closed']} cerrados.");
                    } catch (Throwable $e) {
                        report($e);
                        $this->error("Organización {$orgId}, proyecto {$project->key}: no se pudo revisar.");
                    }
                }
            });
        }

        return self::SUCCESS;
    }
}
