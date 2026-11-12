<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * S32-2 (RN-135): lista las tareas madre cuyas fechas cambian en el cronograma al pasar a ser «resumen» (sus fechas salen
 * de sus subtareas). No cambia nada: sirve para revisarlas antes de publicar.
 */
class GanttSummaries extends Command
{
    protected $signature = 'tfa:gantt-resumen {--csv= : Guarda la lista en este archivo CSV}';

    protected $description = 'Lista las tareas madre cuyas fechas cambian al pasar a resumen en el cronograma';

    public function handle(OrgContext $context): int
    {
        $rows = $context->runAsSystem(function (): array {
            $out = [];
            $parents = Issue::with('project:id,key')->whereIn('id', Issue::whereNotNull('parent_id')->select('parent_id'))->get();
            foreach ($parents as $p) {
                $kids = Issue::where('parent_id', $p->id)->whereNotNull('start_on')->whereNotNull('due_on')->get(['start_on', 'due_on']);
                if ($kids->isEmpty()) {
                    continue;
                }
                $start = $kids->min('start_on')->toDateString();
                $due = $kids->max('due_on')->toDateString();
                if ($p->start_on?->toDateString() !== $start || $p->due_on?->toDateString() !== $due) {
                    $out[] = [$p->org_id, "{$p->project->key}-{$p->number}", $p->title, (string) $p->start_on?->toDateString(), (string) $p->due_on?->toDateString(), $start, $due];
                }
            }

            return $out;
        });
        $headers = ['Organización', 'Tarea', 'Título', 'Inicio hoy', 'Fin hoy', 'Inicio como resumen', 'Fin como resumen'];
        $this->table($headers, array_map(fn ($r) => [substr($r[0], 0, 8), ...array_slice($r, 1)], $rows));
        if ($file = $this->option('csv')) {
            $fh = fopen($file, 'w');
            fputcsv($fh, $headers, ';');
            foreach ($rows as $r) {
                fputcsv($fh, $r, ';');
            }
            fclose($fh);
        }
        $this->info(count($rows).' tarea(s) madre cambian sus fechas.');

        return self::SUCCESS;
    }
}
