<?php

namespace App\Support\Ai;

use App\Models\AiReviewer;
use App\Support\Organizations\OrgSettings;
use RuntimeException;

/**
 * Cuántas otras IA se usan, según lo que elige el Administrador (D-OIA-1 a D-OIA-3):
 *  - mínimo y máximo de otras IA en cada análisis lanzado a mano (de 0 a 6; de fábrica 0 y 6);
 *  - otras IA marcadas de fábrica al abrir un análisis;
 *  - máximo de otras IA en el supervisor de pull requests (de 1 a 6; de fábrica 3).
 * Se guardan en org_settings «ai_reviewer_rules». Los perfiles programados tienen su propia lista y solo respetan el tope fijo de 6.
 */
class ReviewerRules
{
    public const KEY = 'ai_reviewer_rules';

    /** Tope fijo, por encima de lo que elija el Administrador. */
    public const HARD_MAX = AiReviewer::MAX_PER_RUN;

    public function __construct(private readonly OrgSettings $settings) {}

    /** @return array{min_per_run: int, max_per_run: int, defaults: list<int>, max_per_pr: int} */
    public function get(): array
    {
        $raw = $this->settings->get(self::KEY);
        $max = max(1, min(self::HARD_MAX, (int) ($raw['max_per_run'] ?? self::HARD_MAX)));
        $min = max(0, min($max, (int) ($raw['min_per_run'] ?? 0)));
        $existing = AiReviewer::pluck('id')->map(fn ($id) => (int) $id)->all();
        // Las IA borradas se caen solas de la lista de fábrica.
        $defaults = array_values(array_slice(array_intersect(array_map('intval', (array) ($raw['defaults'] ?? [])), $existing), 0, $max));

        return [
            'min_per_run' => $min,
            'max_per_run' => $max,
            'defaults' => $defaults,
            'max_per_pr' => max(1, min(self::HARD_MAX, (int) ($raw['max_per_pr'] ?? AiReviewer::MAX_PER_PR))),
        ];
    }

    /**
     * @param  array{min_per_run: int, max_per_run: int, defaults: list<int>, max_per_pr: int}  $rules
     * @return array<string, mixed>
     */
    public function put(array $rules): array
    {
        return $this->settings->put(self::KEY, $rules, "Cambió cuántas otras IA se usan: de {$rules['min_per_run']} a {$rules['max_per_run']} por análisis, "
            .count($rules['defaults'])." marcadas de fábrica y hasta {$rules['max_per_pr']} en el supervisor de pull requests");
    }

    /**
     * Revisa cuántas otras IA se eligieron para un análisis lanzado a mano.
     *
     * @param  list<int>  $ids
     * @param  int  $available  otras IA listas que este proyecto puede usar (sin las del proveedor del programador)
     */
    public function assertCount(array $ids, int $available): void
    {
        $rules = $this->get();
        $count = count($ids);
        if ($count > $rules['max_per_run']) {
            throw new RuntimeException("Elige hasta {$rules['max_per_run']} otras IA por análisis (lo fijó el Administrador).");
        }
        if ($count < $rules['min_per_run']) {
            if ($available < $rules['min_per_run']) {
                throw new RuntimeException("El Administrador pide al menos {$rules['min_per_run']} otras IA por análisis y este proyecto tiene ".($available === 1 ? '1 disponible' : "{$available} disponibles")
                    .': pídele que agregue más en Configuración › IA › Otras IA o que baje el mínimo.');
            }
            throw new RuntimeException("Elige al menos {$rules['min_per_run']} otras IA (lo pide el Administrador).");
        }
    }
}
