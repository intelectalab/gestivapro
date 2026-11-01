<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Models\Organization;
use App\Models\Sprint;
use App\Models\SprintSnapshot as Snapshot;
use App\Support\Reports\Reports;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/** Foto diaria de cada sprint activo (puntos totales y terminados) para el burndown real (S8-6). */
class SprintSnapshot extends Command
{
    protected $signature = 'tfa:sprint-snapshot';

    protected $description = 'Guarda la foto del día de los sprints activos';

    public function handle(OrgContext $context, Reports $reports): int
    {
        $n = 0;
        foreach ($context->runAsSystem(fn () => Organization::where('status', 'activa')->pluck('id')) as $orgId) {
            $context->runForOrg($orgId, function () use ($reports, &$n) {
                foreach (Sprint::where('status', 'activo')->get() as $s) {
                    [$total, $done] = $reports->sprintPoints($s);
                    $row = Snapshot::firstOrNew(['sprint_id' => $s->id, 'day' => today()->toDateString()]);
                    $row->fill(['total_points' => $total, 'done_points' => $done, 'issues' => Issue::where('sprint_id', $s->id)->count()])->save();
                    $n++;
                }
            });
        }
        $this->line("Fotos guardadas: {$n}.");

        return self::SUCCESS;
    }
}
