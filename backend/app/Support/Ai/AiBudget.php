<?php

namespace App\Support\Ai;

use App\Models\AiEvaluation;
use App\Models\AiProvider;
use App\Models\Project;
use App\Models\User;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S30 (SUP-01, RN-170): tope mensual de tokens de IA por organización (todas las IA juntas). Al 80 % se avisa a los
 * administradores y al 100 % se detiene. S48 (IAJ-03, RN-235): cada proyecto puede tener además su propio tope, siempre
 * dentro del de la organización; al 80 % se avisa a su líder y al 100 % se detienen solo sus corridas. Cada llamada queda en ai_evaluations; entradas y salidas se borran a los
 * 90 días (el registro de que hubo una evaluación se conserva).
 */
class AiBudget
{
    public const DEFAULT_MONTHLY_TOKENS = 1_500_000;

    public const RETENTION_DAYS = 90;

    public function __construct(private readonly OrgContext $context, private readonly OrgSettings $settings) {}

    public function cap(): int
    {
        return (int) ($this->settings->get('ai_budget')['monthly_tokens'] ?? self::DEFAULT_MONTHLY_TOKENS);
    }

    public function usedThisMonth(?int $projectId = null): int
    {
        return (int) AiEvaluation::where('created_at', '>=', now()->startOfMonth())->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->selectRaw('coalesce(sum(input_tokens + output_tokens), 0) as t')->value('t');
    }

    /** S48 (IAJ-03): tope propio del proyecto (null = sin tope propio). */
    public function projectCap(?int $projectId): ?int
    {
        if (! $projectId) {
            return null;
        }
        $cap = Project::whereKey($projectId)->value('ai_monthly_tokens');

        return $cap === null ? null : (int) $cap;
    }

    /** S48 (IAJ-03): ¿esta estimación cabe en el tope del proyecto? Si no, dice por qué. */
    public function assertEstimateFits(?int $projectId, int $tokens): void
    {
        $cap = $this->projectCap($projectId);
        if ($cap !== null && $this->usedThisMonth($projectId) + $tokens > $cap) {
            throw new ProjectCapReached('La estimación ('.number_format($tokens, 0, ',', '.').' tokens) pasaría el tope mensual de IA del proyecto ('.number_format($cap, 0, ',', '.').'). Elige un alcance menor o pide al Administrador que lo suba en Configuración › IA › Consumo.');
        }
    }

    /** Antes de llamar: si ya se llegó al tope del mes, no se llama. */
    public function assertAvailable(?int $projectId = null): void
    {
        $cap = $this->cap();
        if ($cap > 0 && $this->usedThisMonth() >= $cap) {
            throw new RuntimeException('La organización llegó a su tope de '.number_format($cap, 0, ',', '.').' tokens de IA de este mes. Lo cambia el Administrador en Configuración › IA.');
        }
        $own = $this->projectCap($projectId);
        if ($own !== null && $this->usedThisMonth($projectId) >= $own) {
            throw new ProjectCapReached('El proyecto llegó a su tope de '.number_format($own, 0, ',', '.').' tokens de IA de este mes. Lo sube el Administrador en Configuración › IA › Consumo; después se puede reanudar.');
        }
    }

    /**
     * Registra una llamada y avisa al pasar el 80 % del tope.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(AiProvider $provider, string $usage, array $attributes): AiEvaluation
    {
        $evaluation = new AiEvaluation($attributes + ['usage' => $usage, 'provider' => (string) $provider->provider, 'model' => (string) $provider->model]);
        $evaluation->org_id = $this->context->orgId();
        if (isset($attributes['input'])) {
            $evaluation->input = Str::limit((string) $attributes['input'], 200_000, '');
        }
        $evaluation->save();

        // S48 (IAJ-03): al 80 % del tope del proyecto se avisa a su líder, una vez por mes.
        $projectId = isset($attributes['project_id']) ? (int) $attributes['project_id'] : null;
        $own = $this->projectCap($projectId);
        if ($own !== null && $own > 0 && $this->usedThisMonth($projectId) >= 0.8 * $own && ($project = Project::find($projectId)) && $project->lead_id) {
            app(Notifier::class)->send([$project->lead_id], 'billing', "{$project->key} usó el 80 % de su tope mensual de IA", '/configuracion/asistente-ia', $project, true, "ia-80-proyecto:{$project->id}:".now()->format('Y-m'));
        }

        $cap = $this->cap();
        if ($cap > 0 && $this->usedThisMonth() >= 0.8 * $cap) {
            $admins = User::whereHas('memberships', fn ($q) => $q->where('status', 'activa')->whereHas('role', fn ($r) => $r->where('key', 'admin')))->pluck('id');
            app(Notifier::class)->send($admins, 'billing', 'Se usó el 80 % del tope mensual de IA de la organización', '/configuracion/asistente-ia', null, true, 'ia-80:'.now()->format('Y-m'));
        }

        return $evaluation;
    }

    /** Cron diario: borra entradas y salidas de más de 90 días (S30). */
    public static function purgeOld(): int
    {
        return app(OrgContext::class)->runAsSystem(fn () => AiEvaluation::whereNull('purged_at')->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))
            ->update(['input' => null, 'output' => null, 'purged_at' => now()]));
    }
}
