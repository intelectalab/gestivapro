<?php

namespace App\Support\Code;

use Illuminate\Support\Str;

/**
 * S47 (IAJ-01) · Qué IA firma un commit como coautora: las líneas «Co-Authored-By: Claude <noreply@anthropic.com>» que
 * agregan las herramientas de programación con IA. Devuelve proveedores de Providers::LIST.
 */
class CoAuthors
{
    private const NAMES = [
        'anthropic' => ['claude', 'anthropic'],
        'openai' => ['openai', 'chatgpt', 'codex', 'gpt-', 'copilot'],
        'google' => ['gemini', 'google-labs', 'jules'],
        'deepseek' => ['deepseek'],
        'mistral' => ['mistral', 'codestral'],
        'xai' => ['grok', 'x.ai'],
        'qwen' => ['qwen'],
        'moonshot' => ['kimi', 'moonshot'],
    ];

    /** @return list<string> */
    public static function detect(string $message): array
    {
        if (preg_match_all('/^\s*co-authored-by:\s*(.+)$/im', $message, $m) === 0) {
            return [];
        }
        $found = [];
        foreach ($m[1] as $line) {
            $line = Str::lower($line);
            foreach (self::NAMES as $provider => $names) {
                foreach ($names as $name) {
                    if (str_contains($line, $name)) {
                        $found[$provider] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }
}
