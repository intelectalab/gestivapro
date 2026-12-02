<?php

namespace App\Support\Ai;

/**
 * S42-1 · Catálogo de proveedores de IA y de sus modelos, con el precio de referencia por millón de tokens (dólares).
 *  - «anthropic» y «google» tienen su propia API; los demás usan la de OpenAI (/v1/chat/completions).
 *  - Los proveedores listados tienen su dirección fija: no se puede cambiar (evita mandar la clave a otro destino).
 *    «compatible» es el único con dirección libre (https pública, o local en instalaciones dedicadas).
 *  - Los precios son de referencia (fecha en PRICES_CHECKED): cada organización puede corregirlos al configurar.
 */
class Providers
{
    public const PRICES_CHECKED = '2026-12-02';

    /**
     * @var array<string, array{label: string, api: string, base_url: string|null, models_endpoint: bool, help: string}>
     */
    public const LIST = [
        'anthropic' => ['label' => 'Anthropic (Claude)', 'api' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'models_endpoint' => true, 'help' => 'Clave en console.anthropic.com.'],
        'openai' => ['label' => 'OpenAI (GPT)', 'api' => 'openai', 'base_url' => 'https://api.openai.com', 'models_endpoint' => true, 'help' => 'Clave en platform.openai.com.'],
        'google' => ['label' => 'Google (Gemini)', 'api' => 'google', 'base_url' => 'https://generativelanguage.googleapis.com', 'models_endpoint' => true, 'help' => 'Clave en aistudio.google.com.'],
        'deepseek' => ['label' => 'DeepSeek', 'api' => 'openai', 'base_url' => 'https://api.deepseek.com', 'models_endpoint' => true, 'help' => 'Clave en platform.deepseek.com.'],
        'mistral' => ['label' => 'Mistral', 'api' => 'openai', 'base_url' => 'https://api.mistral.ai', 'models_endpoint' => true, 'help' => 'Clave en console.mistral.ai.'],
        'xai' => ['label' => 'xAI (Grok)', 'api' => 'openai', 'base_url' => 'https://api.x.ai', 'models_endpoint' => true, 'help' => 'Clave en console.x.ai.'],
        'groq' => ['label' => 'Groq', 'api' => 'openai', 'base_url' => 'https://api.groq.com/openai', 'models_endpoint' => true, 'help' => 'Clave en console.groq.com.'],
        'openrouter' => ['label' => 'OpenRouter (varios modelos con una clave)', 'api' => 'openai', 'base_url' => 'https://openrouter.ai/api', 'models_endpoint' => true, 'help' => 'Clave en openrouter.ai. El modelo va como «proveedor/modelo».'],
        'qwen' => ['label' => 'Qwen (Alibaba Cloud)', 'api' => 'openai', 'base_url' => 'https://dashscope-intl.aliyuncs.com/compatible-mode', 'models_endpoint' => true, 'help' => 'Clave en Alibaba Cloud Model Studio (región internacional).'],
        'moonshot' => ['label' => 'Kimi (Moonshot)', 'api' => 'openai', 'base_url' => 'https://api.moonshot.ai', 'models_endpoint' => true, 'help' => 'Clave en platform.moonshot.ai.'],
        'compatible' => ['label' => 'Otro compatible con OpenAI', 'api' => 'openai', 'base_url' => null, 'models_endpoint' => true, 'help' => 'Escribe la dirección (por ejemplo Ollama o un servidor propio).'],
    ];

    /**
     * Modelos sugeridos por proveedor, del más capaz al más barato. «tier»: potente | equilibrado | economico.
     * «verified» falso: el precio no se pudo confirmar en la página oficial (revisarlo con el proveedor). «context» 0: no publicado.
     * DeepSeek cobra la mitad fuera de su hora punta; aquí va el precio de hora punta.
     *
     * @var array<string, list<array{id: string, name: string, tier: string, in: float, out: float, context: int, verified: bool}>>
     */
    public const MODELS = [
        'anthropic' => [
            ['id' => 'claude-fable-5-2', 'name' => 'Claude Fable 5.2', 'tier' => 'potente', 'in' => 8.0, 'out' => 40.0, 'context' => 1000000, 'verified' => true],
            ['id' => 'claude-opus-5-5', 'name' => 'Claude Opus 5.5', 'tier' => 'potente', 'in' => 4.0, 'out' => 20.0, 'context' => 1000000, 'verified' => true],
            ['id' => 'claude-sonnet-5-5', 'name' => 'Claude Sonnet 5.5', 'tier' => 'equilibrado', 'in' => 2.0, 'out' => 10.0, 'context' => 1000000, 'verified' => true],
            ['id' => 'claude-haiku-5-5', 'name' => 'Claude Haiku 5.5', 'tier' => 'economico', 'in' => 0.1, 'out' => 0.5, 'context' => 1000000, 'verified' => true],
        ],
        'openai' => [
            ['id' => 'gpt-6.2-astra', 'name' => 'GPT-6.2 Astra', 'tier' => 'potente', 'in' => 8.0, 'out' => 40.0, 'context' => 1050000, 'verified' => true],
            ['id' => 'gpt-6.2-sol', 'name' => 'GPT-6.2 Sol', 'tier' => 'equilibrado', 'in' => 2.0, 'out' => 10.0, 'context' => 1050000, 'verified' => true],
            ['id' => 'gpt-6.1-terra', 'name' => 'GPT-6.1 Terra', 'tier' => 'equilibrado', 'in' => 1.0, 'out' => 5.0, 'context' => 1050000, 'verified' => true],
            ['id' => 'gpt-6-luna', 'name' => 'GPT-6 Luna', 'tier' => 'economico', 'in' => 0.1, 'out' => 0.5, 'context' => 1050000, 'verified' => true],
        ],
        'google' => [
            ['id' => 'gemini-4-carbon', 'name' => 'Gemini 4 Carbon', 'tier' => 'potente', 'in' => 4.0, 'out' => 20.0, 'context' => 1048576, 'verified' => true],
            ['id' => 'gemini-4-neon', 'name' => 'Gemini 4 Neon', 'tier' => 'potente', 'in' => 3.0, 'out' => 15.0, 'context' => 1048576, 'verified' => true],
            ['id' => 'gemini-4-hydrogen', 'name' => 'Gemini 4 Hydrogen', 'tier' => 'equilibrado', 'in' => 1.5, 'out' => 7.5, 'context' => 1048576, 'verified' => true],
            ['id' => 'gemini-3.5-flash-lite', 'name' => 'Gemini 3.5 Flash-Lite', 'tier' => 'economico', 'in' => 0.3, 'out' => 2.5, 'context' => 0, 'verified' => true],
        ],
        'deepseek' => [
            ['id' => 'deepseek-v4-pro', 'name' => 'DeepSeek V4 Pro', 'tier' => 'potente', 'in' => 1.32, 'out' => 3.96, 'context' => 1000000, 'verified' => true],
            ['id' => 'deepseek-flash', 'name' => 'DeepSeek V4.1 Flash', 'tier' => 'economico', 'in' => 0.3, 'out' => 1.2, 'context' => 1000000, 'verified' => true],
        ],
        'mistral' => [
            ['id' => 'mistral-large-4-0', 'name' => 'Mistral Large 4', 'tier' => 'potente', 'in' => 0.7, 'out' => 2.1, 'context' => 1000000, 'verified' => true],
            ['id' => 'mistral-medium-latest', 'name' => 'Mistral Medium 3.5', 'tier' => 'equilibrado', 'in' => 1.5, 'out' => 7.5, 'context' => 262144, 'verified' => false],
            ['id' => 'mistral-small-latest', 'name' => 'Mistral Small 4', 'tier' => 'economico', 'in' => 0.15, 'out' => 0.6, 'context' => 256000, 'verified' => true],
            ['id' => 'ministral-14b-latest', 'name' => 'Ministral 3 14B', 'tier' => 'economico', 'in' => 0.2, 'out' => 0.2, 'context' => 256000, 'verified' => true],
        ],
        'xai' => [
            ['id' => 'grok-4.7', 'name' => 'Grok 4.7', 'tier' => 'potente', 'in' => 2.0, 'out' => 6.0, 'context' => 500000, 'verified' => true],
            ['id' => 'grok-4.3', 'name' => 'Grok 4.3', 'tier' => 'equilibrado', 'in' => 1.25, 'out' => 2.5, 'context' => 1000000, 'verified' => true],
            ['id' => 'grok-4.20-0309-non-reasoning', 'name' => 'Grok 4.20 (sin razonamiento)', 'tier' => 'economico', 'in' => 1.25, 'out' => 2.5, 'context' => 1000000, 'verified' => true],
        ],
        'groq' => [
            ['id' => 'qwen/qwen3.8-27b', 'name' => 'Qwen3.8 27B (preview)', 'tier' => 'potente', 'in' => 0.8, 'out' => 4.0, 'context' => 131072, 'verified' => true],
            ['id' => 'openai/gpt-oss-120b', 'name' => 'GPT-OSS 120B', 'tier' => 'equilibrado', 'in' => 0.33, 'out' => 0.71, 'context' => 131072, 'verified' => true],
            ['id' => 'openai/gpt-oss-20b', 'name' => 'GPT-OSS 20B', 'tier' => 'economico', 'in' => 0.17, 'out' => 0.36, 'context' => 131072, 'verified' => true],
        ],
        'openrouter' => [
            ['id' => 'anthropic/claude-opus-5.5', 'name' => 'Claude Opus 5.5', 'tier' => 'potente', 'in' => 4.0, 'out' => 20.0, 'context' => 1000000, 'verified' => true],
            ['id' => 'openai/gpt-6.2-sol', 'name' => 'GPT-6.2 Sol', 'tier' => 'equilibrado', 'in' => 2.0, 'out' => 10.0, 'context' => 1050000, 'verified' => true],
            ['id' => 'google/gemini-4-hydrogen', 'name' => 'Gemini 4 Hydrogen', 'tier' => 'equilibrado', 'in' => 1.5, 'out' => 7.5, 'context' => 1048576, 'verified' => true],
            ['id' => 'deepseek/deepseek-v4.1-flash', 'name' => 'DeepSeek V4.1 Flash', 'tier' => 'economico', 'in' => 0.051, 'out' => 0.567, 'context' => 1048576, 'verified' => true],
        ],
        'qwen' => [
            ['id' => 'qwen4-max', 'name' => 'Qwen4 Max', 'tier' => 'potente', 'in' => 1.5, 'out' => 4.5, 'context' => 1000000, 'verified' => true],
            ['id' => 'qwen3.7-plus', 'name' => 'Qwen3.7 Plus', 'tier' => 'equilibrado', 'in' => 0.4, 'out' => 1.6, 'context' => 0, 'verified' => true],
            ['id' => 'qwen3.8-flash', 'name' => 'Qwen3.8 Flash', 'tier' => 'economico', 'in' => 0.15, 'out' => 0.47, 'context' => 1000000, 'verified' => true],
        ],
        'moonshot' => [
            ['id' => 'kimi-k3.1-pro', 'name' => 'Kimi K3.1 Pro', 'tier' => 'potente', 'in' => 2.0, 'out' => 10.0, 'context' => 1048576, 'verified' => false],
            ['id' => 'kimi-k3', 'name' => 'Kimi K3', 'tier' => 'equilibrado', 'in' => 3.0, 'out' => 15.0, 'context' => 1048576, 'verified' => false],
        ],
        'compatible' => [],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::LIST);
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(fn (array $p) => $p['label'], self::LIST);
    }

    /** Dirección con que se llama: la fija del catálogo o, solo para «compatible», la que escribió la organización. */
    public static function baseUrl(string $provider, ?string $custom): string
    {
        return $provider === 'compatible' ? (string) $custom : (string) (self::LIST[$provider]['base_url'] ?? '');
    }

    /** @return array{id: string, name: string, tier: string, in: float, out: float, context: int}|null */
    public static function model(string $provider, ?string $model): ?array
    {
        foreach (self::MODELS[$provider] ?? [] as $m) {
            if ($m['id'] === $model) {
                return $m;
            }
        }

        return null;
    }

    /**
     * Precio por millón de tokens [entrada, salida]: el que puso la organización o, si no, el del catálogo.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function price(string $provider, ?string $model, mixed $in = null, mixed $out = null): ?array
    {
        if (is_numeric($in) && is_numeric($out) && ((float) $in > 0 || (float) $out > 0)) {
            return [(float) $in, (float) $out];
        }
        $m = self::model($provider, $model);

        return $m ? [$m['in'], $m['out']] : null;
    }

    /** Lo que sirve a las pantallas: proveedores con sus modelos y precios. */
    public static function forScreens(): array
    {
        return ['checked' => self::PRICES_CHECKED, 'providers' => collect(self::LIST)->map(fn (array $p, string $key) => [
            'key' => $key, 'label' => $p['label'], 'fixed_url' => $p['base_url'] !== null && $key !== 'compatible' ? $p['base_url'] : null, 'help' => $p['help'], 'models' => self::MODELS[$key] ?? [],
        ])->values()->all()];
    }
}
