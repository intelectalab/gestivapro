<?php

namespace App\Support\Ai;

use App\Models\AiEvalProfile;
use App\Models\AiEvalSchedule;
use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\AiVerification;
use App\Models\Project;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Notify\Notifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S49 (IAJ-02) · Perfiles de evaluación y sus corridas por proyecto.
 *  - Perfiles de fábrica (DT-21, valor «mientras tanto»): «Rápida», 1 IA con el modelo económico más barato configurado;
 *    «Auditoría», 3 IA en paralelo con votación (la principal y las primeras otras IA independientes). Se pueden editar.
 *  - En cada proyecto, la IA del mismo proveedor que la del programador se salta y queda anotado (IAJ-01, RN-233). Si
 *    después de saltarlas quedan menos IA de las que pide el perfil, la corrida dice «Revisión no independiente».
 *  - Antes de arrancar se estima (Verification::start); si no cabe en lo que queda del tope del proyecto (IAJ-03) no
 *    arranca, queda «No iniciada por tope» y se avisa al líder.
 */
class EvalProfiles
{
    public function __construct(private readonly Verification $verification, private readonly Notifier $notifier) {}

    /** Crea los perfiles de fábrica la primera vez que la organización mira sus perfiles. */
    public function ensureDefaults(): void
    {
        if (AiEvalProfile::whereNotNull('preset')->exists()) {
            return;
        }
        $ready = AiReviewer::orderBy('id')->get()->filter(fn (AiReviewer $r) => $r->ready())->values();
        try {
            DB::transaction(function () use ($ready): void {
                AiEvalProfile::create(['name' => 'Rápida', 'kind' => 'kit', 'main_reviewer_id' => self::cheapest($ready)?->id, 'reviewer_ids' => [], 'mode' => 'revision', 'preset' => 'rapida']);
                AiEvalProfile::create(['name' => 'Auditoría', 'kind' => 'kit', 'main_reviewer_id' => null, 'reviewer_ids' => $ready->take(AiReviewer::MAX_PER_RUN)->pluck('id')->all(),
                    'mode' => 'paralelo', 'ai_count' => 3, 'preset' => 'auditoria']);
            });
        } catch (UniqueConstraintViolationException) {
            // Otro pedido los creó al mismo tiempo.
        }
    }

    /**
     * La IA configurada con el modelo más barato, prefiriendo los de categoría «economico» del catálogo. null = el
     * supervisor IA de la organización.
     *
     * @param  Collection<int, AiReviewer>  $reviewers
     */
    public static function cheapest(Collection $reviewers): ?AiReviewer
    {
        $candidates = $reviewers->map(fn (AiReviewer $r) => ['reviewer' => $r, 'provider' => (string) $r->provider, 'model' => $r->model, 'in' => $r->price_in, 'out' => $r->price_out]);
        $supervisor = AiProvider::where('usage', 'supervisor')->first();
        if ($supervisor?->ready()) {
            $candidates->prepend(['reviewer' => null, 'provider' => (string) $supervisor->provider, 'model' => $supervisor->model, 'in' => $supervisor->price_in, 'out' => $supervisor->price_out]);
        }
        $best = $candidates->sortBy(fn (array $c) => [
            (Providers::model($c['provider'], $c['model'])['tier'] ?? '') === 'economico' ? 0 : 1,
            array_sum(Providers::price($c['provider'], $c['model'], $c['in'], $c['out']) ?? [9999, 9999]),
        ])->first();

        return $best['reviewer'] ?? null;
    }

    /**
     * Corre un perfil en un proyecto (a mano o programado). Lanza RuntimeException con el motivo si no arranca.
     */
    public function run(AiEvalSchedule $schedule, User $user, bool $scheduled): AiVerification
    {
        $profile = $schedule->profile;
        $project = $schedule->project;
        try {
            [$kind, $scope] = $this->scopeFor($profile, $project);
            $run = $this->verification->start($project, $kind, $scope, $user);
        } catch (ProjectCapReached $e) {
            $this->finish($schedule, 'tope', 'No iniciada por tope: '.$e->getMessage(), null, $scheduled);
            throw $e;
        } catch (NothingToReview $e) {
            $this->finish($schedule, 'sin_cambios', $e->getMessage(), null, $scheduled);
            throw $e;
        } catch (RuntimeException $e) {
            $this->finish($schedule, 'error', $e->getMessage(), null, $scheduled);
            throw $e;
        }
        $run->forceFill(['profile_id' => $profile->id, 'schedule_id' => $schedule->id])->save();
        $skipped = $scope['profile']['skipped'] ?? [];
        $this->finish($schedule, 'iniciada', $skipped === [] ? null : 'Se saltó '.implode(', ', array_column($skipped, 'name')).' (misma IA que el programador).', $run->id, $scheduled);

        return $run;
    }

    /**
     * Tipo de corrida y alcance del perfil para este proyecto, con la exclusión de IAJ-01 ya aplicada.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function scopeFor(AiEvalProfile $profile, Project $project): array
    {
        $generators = Independence::generators($project->id);
        $excluded = fn (AiReviewer $r) => Independence::excludes($generators, (string) $r->provider, $r->model);
        $ids = array_values(array_map('intval', (array) $profile->reviewer_ids));
        $listed = $ids === [] ? collect() : AiReviewer::whereIn('id', $ids)->get()->filter(fn (AiReviewer $r) => $r->ready())->sortBy(fn (AiReviewer $r) => array_search($r->id, $ids, true))->values();
        $main = $profile->main_reviewer_id ? AiReviewer::find($profile->main_reviewer_id) : null;
        $main = $main?->ready() ? $main : null;
        $skipped = $listed->filter($excluded)->values();
        if ($main && $excluded($main)) {
            $skipped->prepend($main);
            $main = null;
        }
        $reviewers = $listed->reject($excluded)->reject(fn (AiReviewer $r) => $r->id === $main?->id)->values();
        $short = false;
        if ($profile->ai_count) {
            // Si la principal es el supervisor y es de la IA del programador, una de las otras pasa a principal (IAJ-01).
            $supervisor = AiProvider::where('usage', 'supervisor')->first();
            $mainCounts = $main !== null || ($supervisor?->ready() && ! Independence::excludes($generators, (string) $supervisor->provider, $supervisor->model));
            $reviewers = $reviewers->take(max(0, $profile->ai_count - ($mainCounts ? 1 : 0)))->values();
            $short = ($mainCounts ? 1 : 0) + $reviewers->count() < $profile->ai_count;
        }

        $base = ['reviewers' => $reviewers->pluck('id')->all(), 'mode' => $profile->mode === 'paralelo' ? 'paralelo' : 'revision', 'main_pref' => $main?->id,
            'profile' => ['id' => $profile->id, 'name' => $profile->name, 'short' => $short,
                'skipped' => $skipped->map(fn (AiReviewer $r) => ['name' => (string) $r->name, 'reason' => Independence::reason((string) $r->provider, $r->model)])->values()->all()]];

        return match ($profile->kind) {
            'hallazgos' => ['hallazgos', $base + ['severities' => ['critica', 'alta']]],
            'completa', 'pantallas' => ['completa', $base + ['asset_id' => $this->asset($project), 'folders' => [], 'focus' => $profile->kind === 'pantallas' ? 'pantallas' : 'codigo',
                'note' => $profile->note ? Str::limit(trim((string) $profile->note), Verification::MAX_NOTE, '') : null, 'whole' => true, 'changed_only' => true]],
            default => ['kit', $base + ['versions' => null]],
        };
    }

    /** Siguiente corrida en hora de Lima (null = a mano). */
    public static function nextRun(AiEvalSchedule $schedule, ?Carbon $from = null): ?Carbon
    {
        if ($schedule->frequency === 'manual') {
            return null;
        }
        $now = ($from ?? now())->copy()->setTimezone(AiEvalSchedule::TIMEZONE);
        [$hour, $minute] = array_map('intval', explode(':', $schedule->time ?: '02:00') + [1 => 0]);
        $next = $now->copy()->setTime($hour, $minute);
        if ($schedule->frequency === 'semanal') {
            $day = max(1, min(7, (int) ($schedule->weekday ?: 1)));
            while ($next->dayOfWeekIso !== $day || $next->lte($now)) {
                $next->addDay();
            }
        } elseif ($next->lte($now)) {
            $next->addDay();
        }

        return $next->setTimezone(config('app.timezone'));
    }

    /** Costo real aproximado de una corrida: los tokens gastados con el precio por token de su estimación. */
    public static function realUsd(AiVerification $run): ?float
    {
        if ($run->estimate_usd === null || ! $run->estimate_tokens) {
            return null;
        }

        return round((float) $run->estimate_usd * (int) $run->tokens_used / (int) $run->estimate_tokens, 4);
    }

    private function asset(Project $project): int
    {
        $asset = SecAsset::where('project_id', $project->id)->whereIn('kind', ['repo', 'zip'])->where('active', true)->orderByRaw("case when kind = 'repo' then 0 else 1 end")->orderBy('id')->first();
        if (! $asset) {
            throw new RuntimeException('El proyecto no tiene repositorio ni ZIP activo para la revisión completa (Seguridad › Activos).');
        }

        return $asset->id;
    }

    public function finish(AiEvalSchedule $schedule, string $status, ?string $message, ?int $runId, bool $scheduled): void
    {
        $schedule->forceFill(['last_run_at' => now(), 'last_status' => $status, 'last_message' => $message ? Str::limit($message, 490) : null, 'last_verification_id' => $runId ?? $schedule->last_verification_id])->save();
        if ($scheduled && ! in_array($status, ['iniciada', 'sin_cambios'], true)) {
            $project = $schedule->project;
            $title = match ($status) {
                'tope' => 'No iniciada por tope: ',
                'ventana' => 'No iniciada, se acabó la ventana nocturna: ',
                default => 'No se pudo correr: ',
            }."«{$schedule->profile->name}» en {$project->key}";
            $this->notifier->send($this->notifier->projectLeads($project), 'ai_schedule', $title, "/proyectos/{$project->key}/verificacion-ia", $project, false, "perfil:{$schedule->id}:".now()->format('Y-m-d-H'));
        }
    }
}
