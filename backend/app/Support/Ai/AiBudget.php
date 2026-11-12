<?php

namespace App\Support\Ai;

use App\Models\AiEvaluation;
use App\Models\AiProvider;
use App\Models\User;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S30 (SUP-01, RN-170): tope mensual de tokens de IA por organización (todas las IA juntas). Al 80 % se avisa a los
 * administradores y al 100 % se detiene. Cada llamada queda en ai_evaluations; entradas y salidas se borran a los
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

    public function usedThisMonth(): int
    {
        return (int) AiEvaluation::where('created_at', '>=', now()->startOfMonth())->selectRaw('coalesce(sum(input_tokens + output_tokens), 0) as t')->value('t');
    }

    /** Antes de llamar: si ya se llegó al tope del mes, no se llama. */
    public function assertAvailable(): void
    {
        $cap = $this->cap();
        if ($cap > 0 && $this->usedThisMonth() >= $cap) {
            throw new RuntimeException('La organización llegó a su tope de '.number_format($cap, 0, ',', '.').' tokens de IA de este mes. Lo cambia el Administrador en Configuración › IA.');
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
