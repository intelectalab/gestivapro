<?php

namespace App\Support\Delivery;

use App\Models\AiEvaluation;
use App\Models\AiObservation;
use App\Models\AiProvider;
use App\Models\ApiContractCheck;
use App\Models\Delivery;
use App\Models\DeliveryControl;
use App\Models\DeliveryGateProfile;
use App\Models\DesignReview;
use App\Models\ProjectDeliverySetting;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\SensitivePath;
use App\Models\TestImpactRule;
use App\Models\TestRun;
use App\Support\Code\GitHubClient;
use App\Support\Testing\TestCoverage;
use Illuminate\Support\Collection;
use Throwable;

/**
 * S28 (ENT-02, RN-162): controles de un expediente y su compuerta.
 *  - Cada proyecto tiene un nivel de riesgo; cada nivel, sus controles obligatorios (de fábrica o de la organización).
 *  - Un control obligatorio sin datos, pendiente, cancelado u omitido BLOQUEA (lo contrario de las puertas antiguas).
 *  - «No aplica» lo marca solo quien tiene `delivery_policy`, con motivo.
 *  - Los controles de historias que todavía no existen no se muestran ni se exigen (CONTROLS solo lista los construidos).
 */
class DeliveryGate
{
    /** Control => [nombre, ¿automático?, niveles donde es obligatorio de fábrica]. Orden = orden en pantalla. */
    public const CONTROLS = [
        'escaneo_secretos' => ['Secretos (Gitleaks)', true, ['bajo', 'medio', 'alto', 'critico']],
        'escaneo_sast' => ['Código (Opengrep)', true, ['bajo', 'medio', 'alto', 'critico']],
        'escaneo_dependencias' => ['Dependencias (Trivy)', true, ['medio', 'alto', 'critico']],
        'pruebas' => ['Pruebas del commit', true, ['bajo', 'medio', 'alto', 'critico']],
        'cobertura_criterios' => ['Cobertura de criterios', true, ['medio', 'alto', 'critico']],
        'repositorio_protegido' => ['Rama destino protegida', true, ['medio', 'alto', 'critico']],
        'revision_codigo' => ['Revisión de código en GitHub', true, ['alto', 'critico']],
        'suites_afectadas' => ['Suites afectadas', true, ['alto', 'critico']],
        'supervisor_ia' => ['Supervisor IA', true, ['critico']],
        // S34b (ARQ-01, RN-169): cambios sensibles y contratos de API.
        'revision_diseno' => ['Revisión de diseño', true, ['alto', 'critico']],
        'contrato_api' => ['Contrato de la API (OpenAPI)', true, ['alto', 'critico']],
        'qa_funcional' => ['QA funcional', false, ['medio', 'alto', 'critico']],
        'validacion_seguridad' => ['Validación de seguridad', false, ['alto', 'critico']],
        'aprobacion' => ['Aprobación independiente', false, ['bajo', 'medio', 'alto', 'critico']],
    ];

    /** Pasos manuales, en orden: si el control es obligatorio y no pasó, el expediente espera ese paso. */
    public const MANUAL_STEPS = ['qa_funcional' => 'qa', 'validacion_seguridad' => 'seguridad', 'aprobacion' => 'aprobacion'];

    public const OK = ['pass', 'na', 'exception'];

    /** Controles que consultan GitHub: sin «refrescar» se usa lo último evaluado. Los demás se calculan siempre con datos locales. */
    public const REMOTE = ['repositorio_protegido', 'revision_codigo'];

    public static function settings(int $projectId): ProjectDeliverySetting
    {
        return ProjectDeliverySetting::firstOrNew(['project_id' => $projectId], ['gate_enabled' => false, 'risk_level' => 'medio']);
    }

    /**
     * Controles obligatorios de un nivel para la organización actual (los de fábrica, con sus cambios).
     *
     * @return list<string>
     */
    public static function required(string $level): array
    {
        $custom = DeliveryGateProfile::where('risk_level', $level)->pluck('required', 'control');
        $supervisor = AiProvider::where('usage', 'supervisor')->first()?->ready() ?? false;

        return array_values(array_filter(array_keys(static::CONTROLS), fn (string $c) => ($c !== 'supervisor_ia' || $supervisor) && ($custom[$c] ?? in_array($level, static::CONTROLS[$c][2], true))));
    }

    /**
     * Evalúa el commit vigente: calcula los automáticos, conserva los manuales y decide la compuerta y el estado.
     *
     * @return array{gate: string, controls: list<array<string, mixed>>}
     */
    public function evaluate(Delivery $delivery, bool $refresh = true): array
    {
        $settings = self::settings($delivery->project_id);
        $required = self::required($settings->risk_level);
        $head = (string) $delivery->head_sha;
        $stored = DeliveryControl::with('decider:id,name')->where('delivery_id', $delivery->id)->where('head_sha', $head)->get()->keyBy('control');
        $jobs = $head !== '' ? ScanJob::where('asset_id', $delivery->asset_id)->where('commit_sha', $head)->where('status', 'terminado')->where('scope', '!=', 'revision')->orderByDesc('id')->get() : collect();

        $rows = [];
        foreach (static::CONTROLS as $control => [$label, $automatic]) {
            $saved = $stored[$control] ?? null;
            // S29: una excepción vigente deja pasar este control en esta entrega (hasta que vence).
            if (($exception = GateExceptions::active($delivery->id, $control)) !== null) {
                $rows[] = ['control' => $control, 'label' => $label, 'automatic' => $automatic, 'required' => in_array($control, $required, true), 'result' => 'exception',
                    'detail' => 'Excepción hasta el '.$exception->expires_on->format('d/m/Y').' · responsable '.($exception->owner?->name ?? '—'), 'evidence' => ['exception' => $exception->id],
                    'reason' => $exception->reason, 'decided_by' => $exception->creator?->name, 'at' => $exception->created_at?->toIso8601String(), 'exception_id' => $exception->id];

                continue;
            }
            // QA funcional se calcula con las ejecuciones manuales del commit (S29, PRU-01).
            if ($control === 'qa_funcional' && $head !== '' && ! ($saved && $saved->result === 'na')) {
                [$result, $detail, $evidence] = app(TestCoverage::class)->qaFunctional($delivery);
                $rows[] = ['control' => $control, 'label' => $label, 'automatic' => false, 'required' => in_array($control, $required, true), 'result' => $result, 'detail' => $detail, 'evidence' => $evidence, 'reason' => null, 'decided_by' => null, 'at' => null];

                continue;
            }
            // Lo que alguien decidió a mano (no aplica, excepción o un paso manual) se respeta para este commit.
            if ($saved && ($saved->manual || $saved->result === 'exception')) {
                [$result, $detail, $evidence] = [$saved->result, $saved->detail, $saved->evidence];
            } elseif ($automatic && $head !== '' && ! $refresh && $saved && in_array($control, self::REMOTE, true)) {
                [$result, $detail, $evidence] = [$saved->result, $saved->detail, $saved->evidence]; // lo último evaluado, sin llamar a GitHub
            } elseif ($automatic && $head !== '') {
                [$result, $detail, $evidence] = $this->automatic($control, $delivery, $jobs);
            } else {
                [$result, $detail, $evidence] = ['pending', $automatic ? 'Todavía no llegó ningún commit.' : 'Falta este paso.', null];
            }
            if ($head !== '' && $automatic && ($refresh || ! $saved || ! in_array($control, self::REMOTE, true)) && ! ($saved && ($saved->manual || $saved->result === 'exception'))) {
                $row = DeliveryControl::firstOrNew(['delivery_id' => $delivery->id, 'head_sha' => $head, 'control' => $control]);
                $row->fill(['result' => $result, 'detail' => mb_substr((string) $detail, 0, 500), 'evidence' => $evidence, 'manual' => false]);
                $row->org_id = $delivery->org_id;
                $row->save();
            }
            $rows[] = ['control' => $control, 'label' => $label, 'automatic' => $automatic, 'required' => in_array($control, $required, true), 'result' => $result, 'detail' => $detail,
                'evidence' => $evidence, 'reason' => $saved?->reason, 'decided_by' => $saved?->decider?->name, 'at' => $saved?->updated_at?->toIso8601String()];
        }

        $mandatory = collect($rows)->where('required', true);
        $gate = match (true) {
            $mandatory->contains(fn ($r) => $r['result'] === 'fail') => 'fail',
            $mandatory->every(fn ($r) => in_array($r['result'], self::OK, true)) => 'pass',
            default => 'pending',
        };

        $delivery->forceFill(['gate' => $gate, 'evaluated_at' => now(), 'state' => $this->nextState($delivery, $mandatory, $jobs->isNotEmpty())])->save();

        return ['gate' => $gate, 'controls' => $rows];
    }

    /** RN-163: a qué estado pasa el expediente según sus controles. */
    private function nextState(Delivery $delivery, Collection $mandatory, bool $hasResults): string
    {
        if (in_array($delivery->state, [...Delivery::FINAL, 'bloqueado', 'rechazado'], true)) {
            return $delivery->state;
        }
        $auto = $mandatory->where('automatic', true);
        if (! $hasResults && $auto->every(fn ($r) => $r['result'] === 'pending')) {
            return 'abierto';
        }
        if ($auto->contains(fn ($r) => $r['result'] === 'fail')) {
            return 'correccion';
        }
        if (! $auto->every(fn ($r) => in_array($r['result'], self::OK, true))) {
            return 'revision_automatica';
        }
        foreach (static::MANUAL_STEPS as $control => $state) {
            $row = $mandatory->firstWhere('control', $control);
            if ($row && ! in_array($row['result'], self::OK, true)) {
                return $row['result'] === 'fail' ? 'correccion' : $state;
            }
        }

        return 'aprobado';
    }

    /**
     * @param  Collection<int, ScanJob>  $jobs
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function automatic(string $control, Delivery $delivery, Collection $jobs): array
    {
        return match ($control) {
            'escaneo_secretos' => $this->scan($jobs, ['gitleaks'], fn (array $f) => ($f['category'] ?? null) === 'secreto', 'secretos nuevos'),
            'escaneo_sast' => $this->scan($jobs, ['opengrep', 'semgrep'], fn (array $f) => in_array($f['engine'] ?? '', ['opengrep', 'semgrep'], true) && in_array($f['severity'] ?? '', ['critica', 'alta'], true), 'hallazgos críticos o altos nuevos en el código'),
            'escaneo_dependencias' => $this->scan($jobs, ['trivy'], fn (array $f) => ($f['category'] ?? null) === 'sca' && in_array($f['severity'] ?? '', ['critica', 'alta'], true), 'vulnerabilidades críticas o altas nuevas en dependencias'),
            'pruebas' => app(TestCoverage::class)->tests($delivery),
            'cobertura_criterios' => app(TestCoverage::class)->criteria($delivery),
            'repositorio_protegido' => $this->protection($delivery),
            'revision_codigo' => $this->review($delivery),
            'suites_afectadas' => $this->suites($delivery),
            'supervisor_ia' => $this->supervisor($delivery),
            'revision_diseno' => $this->designReview($delivery),
            'contrato_api' => $this->contract($delivery),
            default => ['pending', 'Sin datos.', null],
        };
    }

    /**
     * Un motor del escaneo del commit vigente: falla si trae hallazgos nuevos que cumplen $bad respecto a la rama del activo.
     *
     * @param  Collection<int, ScanJob>  $jobs
     * @param  list<string>  $engines
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function scan(Collection $jobs, array $engines, callable $bad, string $what): array
    {
        $job = $jobs->first(fn (ScanJob $j) => array_intersect($engines, (array) ($j->summary['motores'] ?? $j->engines ?? [])) !== []);
        if (! $job) {
            return ['pending', 'No llegó el escaneo de este commit (sin datos, bloquea).', null];
        }
        $new = array_values(array_filter($job->isBranchScan() ? (array) ($job->branch_diff['new'] ?? []) : [], $bad));
        $evidence = ['scan' => $job->id, 'commit' => $job->commit_sha, 'new' => count($new)];

        return $new === []
            ? ['pass', "Sin {$what} (escaneo #{$job->id}).", $evidence]
            : ['fail', count($new).' '.$what.': '.implode('; ', array_map(fn ($f) => $f['title'].(empty($f['file']) ? '' : " ({$f['file']})"), array_slice($new, 0, 3))), $evidence];
    }

    /**
     * S34b (RN-169): si el PR toca una ruta sensible del proyecto, necesita una revisión de diseño aprobada.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function designReview(Delivery $delivery): array
    {
        $paths = SensitivePath::where('project_id', $delivery->project_id)->get();
        if ($paths->isEmpty()) {
            return ['na', 'El proyecto no tiene rutas sensibles definidas (Entregas › Política).', null];
        }
        if ($delivery->changed_files === null) {
            return ['pending', 'Todavía no se leyeron los archivos del PR (se leen al sincronizar con GitHub).', null];
        }
        $touched = [];
        foreach ((array) $delivery->changed_files as $file) {
            foreach ($paths as $p) {
                if (self::globMatch($p->path_glob, (string) $file)) {
                    $touched[$file] = $p->path_glob;
                }
            }
        }
        if ($touched === []) {
            return ['pass', 'El PR no toca rutas sensibles.', ['files' => 0]];
        }
        $review = DesignReview::where('delivery_id', $delivery->id)->latest('id')->first();
        $list = implode(', ', array_slice(array_keys($touched), 0, 3)).(count($touched) > 3 ? '…' : '');

        if ($review?->status === 'aprobada' && $review->head_sha && $review->head_sha !== $delivery->head_sha) {
            return ['pending', 'La revisión de diseño se aprobó para el commit '.substr($review->head_sha, 0, 7).': un commit nuevo pide volver a aprobarla.', ['review' => $review->id]];
        }

        return match ($review?->status) {
            'aprobada' => ['pass', "Revisión de diseño aprobada (toca {$list}).", ['review' => $review->id, 'files' => count($touched)]],
            'rechazada' => ['fail', "La revisión de diseño fue rechazada: {$review->decision_note}", ['review' => $review->id]],
            'pendiente' => ['pending', "Toca rutas sensibles ({$list}): la revisión de diseño espera su aprobación.", ['review' => $review->id]],
            default => ['fail', "Toca rutas sensibles ({$list}) y no tiene revisión de diseño (amenazas, datos, permisos, migración y vuelta atrás).", ['files' => count($touched)]],
        };
    }

    /** Coincidencia de una ruta con un patrón: «**» cualquier cantidad de carpetas, «*» dentro de una carpeta. */
    public static function globMatch(string $glob, string $path): bool
    {
        $regex = '';
        $glob = ltrim($glob, '/');
        for ($i = 0, $n = strlen($glob); $i < $n; $i++) {
            $c = $glob[$i];
            if ($c === '*' && ($glob[$i + 1] ?? '') === '*') {
                $regex .= '.*';
                $i++;
                if (($glob[$i + 1] ?? '') === '/') {
                    $i++;
                    $regex .= '/?';
                }
            } elseif ($c === '*') {
                $regex .= '[^/]*';
            } elseif ($c === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($c, '#');
            }
        }

        return preg_match('#^'.$regex.(str_ends_with($glob, '/') ? '.*' : '').'$#', ltrim($path, '/')) === 1;
    }

    /**
     * S34b (DT-20): el CI compara el OpenAPI de la rama base con el del PR (oasdiff) y lo envía; falla con cambios incompatibles.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function contract(Delivery $delivery): array
    {
        $check = ApiContractCheck::where('project_id', $delivery->project_id)->where('commit_sha', $delivery->head_sha)->latest('id')->first();
        if (! $check) {
            $hasApi = SecAsset::where('project_id', $delivery->project_id)->where('kind', 'api')->where('active', true)->exists();

            return $hasApi
                ? ['pending', 'El CI no envió la comparación del OpenAPI de este commit (paso «Contrato de la API» de la plantilla).', null]
                : ['na', 'El proyecto no tiene una API con OpenAPI registrada.', null];
        }
        if ($check->breaking === 0) {
            return ['pass', 'Sin cambios incompatibles en el OpenAPI ('.count($check->changes).' cambios compatibles).', ['check' => $check->id]];
        }
        $first = collect($check->changes)->where('level', 3)->take(3)->map(fn ($c) => trim(($c['operation'] ?? '').' '.($c['path'] ?? '').': '.($c['text'] ?? '')))->implode('; ');

        return ['fail', "{$check->breaking} cambio(s) incompatible(s) en el OpenAPI: {$first}", ['check' => $check->id, 'breaking' => $check->breaking]];
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>|null} */
    private function protection(Delivery $delivery): array
    {
        $repo = $this->repository($delivery);
        if (! $repo || ! $repo->token_encrypted) {
            return ['pending', 'El proyecto no tiene GitHub conectado (Código › Conexión): no se puede leer la protección.', null];
        }
        $branch = $delivery->target_branch ?: ($repo->default_branch ?: 'main');
        try {
            $res = (new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name))->branchProtection($branch);
        } catch (Throwable) {
            return ['pending', 'No hay conexión con GitHub: se vuelve a intentar en la próxima evaluación.', null];
        }

        return match (true) {
            $res['status'] === 404 => ['fail', "La rama {$branch} no está protegida en GitHub.", ['branch' => $branch]],
            $res['status'] === 403 => ['pending', 'Sin permiso para leer la protección: el token necesita «Administration: read» (solo lectura). Si no aplica, quien tiene «Política de entregas» lo marca como «no aplica».', ['branch' => $branch]],
            $res['status'] !== 200 => ['pending', "GitHub respondió {$res['status']} al leer la protección.", null],
            empty($res['data']['required_pull_request_reviews']) => ['fail', "La rama {$branch} no exige pull request con aprobación.", ['branch' => $branch]],
            empty($res['data']['required_status_checks']) => ['fail', "La rama {$branch} no exige verificaciones (CI) en verde.", ['branch' => $branch]],
            default => ['pass', "La rama {$branch} exige PR, aprobación y verificaciones.", ['branch' => $branch, 'approvals' => $res['data']['required_pull_request_reviews']['required_approving_review_count'] ?? null]],
        };
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>|null} */
    private function review(Delivery $delivery): array
    {
        $repo = $this->repository($delivery);
        $pr = $repo && $delivery->pr_number ? RepoPullRequest::where('repository_id', $repo->id)->where('number', $delivery->pr_number)->first() : null;
        if (! $pr) {
            return ['pending', 'Todavía no se sincronizó el pull request desde GitHub.', null];
        }
        $authors = array_map('strtolower', (array) $delivery->author_logins);
        $approvers = collect((array) $pr->reviews)->filter(fn ($r) => ($r['state'] ?? '') === 'APPROVED' && ! in_array(strtolower((string) ($r['login'] ?? '')), $authors, true))->pluck('login')->unique()->values()->all();

        return $approvers !== []
            ? ['pass', 'Aprobado en GitHub por '.implode(', ', $approvers).'.', ['approvers' => $approvers]]
            : ['pending', 'Sin aprobación en GitHub de alguien que no sea autor del PR.', null];
    }

    /**
     * S30 (PRU-04, RN-182): con los archivos del PR se calculan las suites afectadas según el mapa del proyecto;
     * la suite base siempre es obligatoria. Falla si alguna no corrió en el commit vigente.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function suites(Delivery $delivery): array
    {
        $settings = self::settings($delivery->project_id);
        $rules = TestImpactRule::where('project_id', $delivery->project_id)->get();
        if ($rules->isEmpty() && ! $settings->base_suite) {
            return ['pending', 'Falta configurar el mapa de pruebas del proyecto (Pruebas › Mapa de suites).', null];
        }
        if ($delivery->changed_files === null) {
            return ['pending', 'Todavía no se leyeron los archivos del PR (se leen al sincronizar con GitHub o con el supervisor).', null];
        }
        $required = collect($settings->base_suite ? [$settings->base_suite] : []);
        foreach ($rules as $rule) {
            if (collect($delivery->changed_files)->contains(fn ($f) => fnmatch($rule->path_glob, (string) $f))) {
                $required = $required->merge((array) $rule->suites);
            }
        }
        $required = $required->filter()->unique()->values();
        $ran = TestRun::where('project_id', $delivery->project_id)->where('source', 'ci')->where('commit_sha', $delivery->head_sha)->pluck('suite')->filter()->unique();
        $missing = $required->diff($ran)->values();
        $evidence = ['required' => $required->all(), 'ran' => $ran->values()->all()];

        return $missing->isEmpty()
            ? ['pass', 'Corrieron las suites afectadas: '.($required->implode(', ') ?: 'ninguna').'.', $evidence]
            : ['fail', 'No corrieron estas suites del mapa de impacto: '.$missing->implode(', ').'.', $evidence + ['missing' => $missing->all()]];
    }

    /**
     * S30 (SUP-02, RN-172): revisión del supervisor del commit vigente, independiente y sin observaciones altas o críticas abiertas.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>|null}
     */
    private function supervisor(Delivery $delivery): array
    {
        $evaluation = AiEvaluation::where('delivery_id', $delivery->id)->where('head_sha', $delivery->head_sha)->where('usage', 'supervisor')->where('status', 'ok')->orderByDesc('id')->first();
        if (! $evaluation) {
            return ['pending', 'Falta la revisión del supervisor IA de este commit.', null];
        }
        $obs = AiObservation::where('evaluation_id', $evaluation->id)->whereIn('severity', ['critica', 'alta'])->get();
        $evidence = ['evaluation' => $evaluation->id, 'independent' => $evaluation->independent, 'serious' => $obs->count()];
        if (! $evaluation->independent) {
            return ['pending', 'Revisión no independiente: el supervisor usa la misma IA con que se programó. Falta una revisión humana (quien tiene «Supervisor IA» la marca).', $evidence];
        }

        return match (true) {
            $obs->contains(fn ($o) => $o->status === 'confirmada') => ['fail', 'Hay observaciones altas o críticas confirmadas.', $evidence],
            $obs->contains(fn ($o) => $o->status === 'por_verificar') => ['pending', $obs->where('status', 'por_verificar')->count().' observaciones altas o críticas por verificar.', $evidence],
            default => ['pass', 'Revisado por el supervisor sin observaciones altas o críticas abiertas.', $evidence],
        };
    }

    public function repository(Delivery $delivery): ?Repository
    {
        $ref = strtolower((string) $delivery->asset?->ref);

        return Repository::where('project_id', $delivery->project_id)->get()
            ->first(fn (Repository $r) => $ref === '' || str_ends_with($ref, strtolower("/{$r->owner}/{$r->name}")));
    }
}
