<?php

namespace App\Support\Ai;

use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\Delivery;
use App\Models\ProjectDeliverySetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * S47 (IAJ-01, RN-233) · Junta de IA independiente: la IA que revisa nunca es del mismo proveedor que la IA con la que
 * programa el equipo. El proyecto guarda los proveedores del programador (casillas de Providers::LIST) y todos los
 * análisis los excluyen. Si la IA principal de la organización es de esos proveedores, la primera «otra IA» independiente
 * hace el trabajo principal; si no hay ninguna, se corre igual y el resultado dice «Revisión no independiente».
 */
class Independence
{
    /**
     * Familia de un modelo según su nombre: sirve para los proveedores que revenden modelos de otros (OpenRouter, Groq,
     * un servidor compatible).
     */
    private const FAMILIES = [
        'anthropic' => '/claude|anthropic/i',
        'openai' => '/\bgpt|openai|\bo[134](-|\b)|codex|chatgpt/i',
        'google' => '/gemini|gemma|google/i',
        'deepseek' => '/deepseek/i',
        'mistral' => '/mistral|mixtral|codestral|magistral|devstral/i',
        'xai' => '/grok|x-?ai/i',
        'qwen' => '/qwen|qwq/i',
        'moonshot' => '/kimi|moonshot/i',
    ];

    /** Revendedores: su proveedor real se lee del nombre del modelo. */
    private const RESELLERS = ['openrouter', 'groq', 'compatible'];

    /** Texto libre de antes (S30) → proveedores. */
    private const WORDS = [
        'anthropic' => ['claude', 'anthropic'],
        'openai' => ['openai', 'chatgpt', 'gpt', 'codex', 'copilot'],
        'google' => ['gemini', 'google', 'bard'],
        'deepseek' => ['deepseek'],
        'mistral' => ['mistral', 'codestral'],
        'xai' => ['grok', 'xai'],
        'qwen' => ['qwen'],
        'moonshot' => ['kimi', 'moonshot'],
    ];

    /** @return list<string> proveedores con los que programa el equipo del proyecto */
    public static function generators(int $projectId): array
    {
        $row = ProjectDeliverySetting::where('project_id', $projectId)->first();

        return self::normalize((array) ($row?->generator_providers ?? []));
    }

    /**
     * S50 (COR-01): en el PR de una corrección con IA, la IA que la escribió cuenta como «IA del programador»: no lo revisa.
     *
     * @return list<string>
     */
    public static function forDelivery(Delivery $delivery): array
    {
        $generators = self::generators($delivery->project_id);
        if ($fix = AiFixes::forDelivery($delivery)) {
            $generators[] = self::family((string) $fix->ai_provider, $fix->ai_model);
        }

        return array_values(array_unique($generators));
    }

    /** @param  list<mixed>  $keys @return list<string> */
    public static function normalize(array $keys): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($k) => Str::lower(trim((string) $k)), $keys), fn ($k) => isset(Providers::LIST[$k]) && $k !== 'compatible')));
    }

    /** @return array{providers: list<string>, unknown: string} el texto libre de antes convertido a proveedores */
    public static function fromText(?string $text): array
    {
        $text = Str::lower((string) $text);
        $found = [];
        $rest = $text;
        foreach (self::WORDS as $provider => $words) {
            foreach ($words as $w) {
                if (preg_match('/(?<![a-z])'.preg_quote($w, '/').'/', $text)) {
                    $found[] = $provider;
                    $rest = preg_replace('/(?<![a-z])'.preg_quote($w, '/').'[a-z0-9.\- ]*/', ' ', $rest);
                }
            }
        }
        $unknown = trim(preg_replace('/[\s,;\/y+&]+/u', ' ', (string) $rest));

        return ['providers' => array_values(array_unique($found)), 'unknown' => $unknown];
    }

    /** Proveedor real de una IA (en los revendedores, el de su modelo). */
    public static function family(string $provider, ?string $model): string
    {
        $provider = Str::lower($provider);
        if (! in_array($provider, self::RESELLERS, true)) {
            return $provider;
        }
        foreach (self::FAMILIES as $family => $pattern) {
            if (preg_match($pattern, (string) $model)) {
                return $family;
            }
        }

        return $provider;
    }

    /** @param  list<string>  $generators */
    public static function excludes(array $generators, string $provider, ?string $model): bool
    {
        return in_array(self::family($provider, $model), $generators, true);
    }

    /** Motivo que se muestra junto a una IA que no se puede elegir. */
    public static function reason(string $provider, ?string $model): string
    {
        $family = self::family($provider, $model);

        return 'Es '.(Providers::LIST[$family]['label'] ?? $family).', la misma IA con la que programa el equipo: no puede revisar su código (RN-233).';
    }

    /**
     * Quién hace el trabajo principal y si la revisión es independiente.
     *
     * @param  Collection<int, AiReviewer>  $chosen  otras IA elegidas para la corrida
     * @return array{main: AiProvider, main_reviewer: AiReviewer|null, reviewers: Collection<int, AiReviewer>, independent: bool, swapped: bool}
     */
    public static function resolve(AiProvider $main, Collection $chosen, array $generators): array
    {
        $mainReviewer = null;
        $independent = ! self::excludes($generators, (string) $main->provider, $main->model);
        if (! $independent) {
            // La primera independiente entre las elegidas y, si no, entre todas las listas de la organización.
            $mainReviewer = $chosen->first(fn (AiReviewer $r) => ! self::excludes($generators, (string) $r->provider, $r->model))
                ?? AiReviewer::orderBy('id')->get()->first(fn (AiReviewer $r) => $r->ready() && ! self::excludes($generators, (string) $r->provider, $r->model));
            $independent = $mainReviewer !== null;
        }

        return [
            'main' => $mainReviewer?->asProvider() ?? $main,
            'main_reviewer' => $mainReviewer,
            'reviewers' => $chosen->reject(fn (AiReviewer $r) => $r->id === $mainReviewer?->id)->values(),
            'independent' => $independent,
            'swapped' => $mainReviewer !== null,
        ];
    }
}
