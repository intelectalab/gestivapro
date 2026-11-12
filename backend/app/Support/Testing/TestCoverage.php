<?php

namespace App\Support\Testing;

use App\Models\AcceptanceCriterion;
use App\Models\Delivery;
use App\Models\DeliveryTask;
use App\Models\QaTestCase;
use App\Models\TestResult;
use App\Models\TestRun;
use Illuminate\Support\Collection;

/**
 * S29: cómo se evalúan los controles de pruebas de un expediente para su commit vigente.
 *  - pruebas (RN-180): todas las suites recibidas del commit sin fallos de producto. Un fallo «inestable» no
 *    cuenta; uno de «entorno» no cuenta solo si una ejecución posterior del mismo commit pasa.
 *  - cobertura_criterios (RN-166): criterios de las incidencias vinculadas con al menos un caso aprobado que pasó
 *    en el commit vigente, o con su justificación de verificación manual.
 *  - qa_funcional: los casos manuales aprobados de las incidencias vinculadas, ejecutados por QA en el commit.
 */
class TestCoverage
{
    /** @return array{0: string, 1: string, 2: array<string, mixed>|null} */
    public function tests(Delivery $delivery): array
    {
        $runs = TestRun::where('project_id', $delivery->project_id)->where('source', 'ci')->where('commit_sha', $delivery->head_sha)->orderBy('id')->get();
        if ($runs->isEmpty()) {
            return ['pending', 'No llegaron resultados de pruebas de este commit (sin datos, bloquea).', null];
        }
        $results = TestResult::whereIn('run_id', $runs->pluck('id'))->orderBy('id')->get();
        $passedLater = fn (TestResult $r) => $results->contains(fn (TestResult $o) => $o->name === $r->name && $o->run_id > $r->run_id && $o->status === 'pass');
        $product = $results->filter(fn (TestResult $r) => in_array($r->status, ['fail', 'error'], true)
            && $r->classification !== 'inestable' && ! ($r->classification === 'entorno' && $passedLater($r)));
        $evidence = ['runs' => $runs->pluck('id')->all(), 'total' => $results->count(), 'failed' => $product->count(), 'retried' => $results->where('retried_pass', true)->count()];

        return $product->isEmpty()
            ? ['pass', "{$results->count()} pruebas en ".$runs->pluck('suite')->filter()->unique()->implode(', ').' sin fallos de producto'.($evidence['retried'] ? " ({$evidence['retried']} pasaron al reintentar)" : '').'.', $evidence]
            : ['fail', $product->count().' prueba(s) fallan: '.$product->take(3)->pluck('name')->implode('; '), $evidence];
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>|null} */
    public function criteria(Delivery $delivery): array
    {
        $issueIds = DeliveryTask::where('delivery_id', $delivery->id)->pluck('issue_id');
        if ($issueIds->isEmpty()) {
            return ['pending', 'El expediente no tiene incidencias vinculadas: no hay criterios que cubrir.', null];
        }
        $criteria = AcceptanceCriterion::whereIn('issue_id', $issueIds)->get();
        if ($criteria->isEmpty()) {
            return ['pass', 'Las incidencias vinculadas no tienen criterios de aceptación.', ['total' => 0]];
        }
        $covered = $this->coveredCriteria($delivery, $criteria);
        $missing = $criteria->reject(fn (AcceptanceCriterion $c) => isset($covered[$c->id]));
        $pct = (int) floor(100 * ($criteria->count() - $missing->count()) / $criteria->count());
        $evidence = ['total' => $criteria->count(), 'covered' => $criteria->count() - $missing->count(), 'percent' => $pct, 'missing' => $missing->take(20)->map(fn ($c) => ['id' => $c->id, 'text' => $c->text])->values()->all()];

        return $missing->isEmpty()
            ? ['pass', "100 % de los criterios cubiertos ({$criteria->count()}).", $evidence]
            : ['pending', "{$pct} % de los criterios cubiertos: faltan {$missing->count()} (cada uno necesita un caso que pase en este commit o una justificación manual).", $evidence];
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>|null} */
    public function qaFunctional(Delivery $delivery): array
    {
        $issueIds = DeliveryTask::where('delivery_id', $delivery->id)->pluck('issue_id');
        $cases = QaTestCase::where('project_id', $delivery->project_id)->where('kind', 'manual')->where('status', 'aprobado')->whereIn('issue_id', $issueIds->all() ?: [0])->get();
        if ($cases->isEmpty()) {
            return ['pending', 'No hay casos manuales aprobados para las incidencias del expediente.', null];
        }
        $latest = $this->latestManual($delivery);
        $failed = $cases->filter(fn ($c) => ($latest[$c->id]->status ?? null) === 'fail');
        $missing = $cases->reject(fn ($c) => isset($latest[$c->id]));
        $evidence = ['cases' => $cases->count(), 'executed' => $cases->count() - $missing->count(), 'failed' => $failed->count()];

        return match (true) {
            $failed->isNotEmpty() => ['fail', $failed->count().' caso(s) manual(es) fallaron: '.$failed->take(3)->pluck('title')->implode('; '), $evidence],
            $missing->isNotEmpty() => ['pending', "QA ejecutó {$evidence['executed']} de {$cases->count()} casos manuales en este commit.", $evidence],
            default => ['pass', "QA ejecutó los {$cases->count()} casos manuales en este commit y pasaron.", $evidence],
        };
    }

    /**
     * Criterios cubiertos en el commit vigente: id => cómo.
     *
     * @param  Collection<int, AcceptanceCriterion>  $criteria
     * @return array<int, string>
     */
    public function coveredCriteria(Delivery $delivery, Collection $criteria): array
    {
        $covered = [];
        foreach ($criteria as $c) {
            if ($c->manual_note) {
                $covered[$c->id] = 'manual';
            }
        }
        $cases = QaTestCase::where('project_id', $delivery->project_id)->where('status', 'aprobado')->whereIn('criterion_id', $criteria->pluck('id'))->get();
        $runIds = TestRun::where('project_id', $delivery->project_id)->where('commit_sha', $delivery->head_sha)->pluck('id');
        $passed = TestResult::whereIn('run_id', $runIds->all() ?: [0])->whereIn('case_id', $cases->pluck('id')->all() ?: [0])->where('status', 'pass')->pluck('case_id')->flip();
        foreach ($cases as $case) {
            if (isset($passed[$case->id])) {
                $covered[$case->criterion_id] ??= 'caso';
            }
        }

        return $covered;
    }

    /** Última ejecución manual de cada caso en el commit vigente. @return array<int, TestResult> */
    public function latestManual(Delivery $delivery): array
    {
        $runIds = TestRun::where('project_id', $delivery->project_id)->where('source', 'manual')->where('commit_sha', $delivery->head_sha)->pluck('id');

        return TestResult::whereIn('run_id', $runIds->all() ?: [0])->whereNotNull('case_id')->orderBy('id')->get()->keyBy('case_id')->all();
    }
}
