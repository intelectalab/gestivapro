<?php

namespace App\Support\Help;

use Illuminate\Support\Str;

/**
 * S48 (AYU-01) · Artículos del Centro de ayuda tal como los publica la pantalla (`npm run help:index` genera
 * resources/help/articles.json). El asistente de ayuda solo usa este texto: nunca el que llega desde el navegador.
 */
class HelpIndex
{
    private const STOP = ['como', 'que', 'donde', 'cual', 'cuales', 'para', 'por', 'con', 'una', 'uno', 'los', 'las', 'del', 'mis', 'tus', 'sus', 'esta', 'este', 'esto', 'hay', 'puedo', 'quiero', 'hago', 'veo', 'sistema', 'gestivapro', 'pantalla'];

    /** @var array<string, array{slug: string, title: string, cat: string, aud: string, text: string}>|null */
    private static ?array $articles = null;

    /** @return array<string, array{slug: string, title: string, cat: string, aud: string, text: string}> */
    public static function all(): array
    {
        if (self::$articles === null) {
            $list = json_decode((string) @file_get_contents(resource_path('help/articles.json')), true) ?: [];
            self::$articles = collect($list)->filter(fn ($a) => is_array($a) && isset($a['slug'], $a['title'], $a['text']))->keyBy('slug')->all();
        }

        return self::$articles;
    }

    /**
     * Los artículos pedidos (por slug) que existen; si no llega ninguno, los 3 más parecidos a la pregunta.
     *
     * @param  list<string>  $slugs
     * @return list<array{slug: string, title: string, cat: string, aud: string, text: string}>
     */
    public static function pick(array $slugs, string $question): array
    {
        $all = self::all();
        $chosen = array_values(array_filter(array_map(fn ($s) => $all[(string) $s] ?? null, array_slice(array_unique($slugs), 0, 3))));

        return $chosen !== [] ? $chosen : self::search($question);
    }

    /** @return list<array{slug: string, title: string, cat: string, aud: string, text: string}> los 3 que más palabras comparten */
    public static function search(string $question, int $limit = 3): array
    {
        // Raíz corta de cada palabra («importo» e «importar» comparten «impor»), sin las palabras que no dicen nada.
        $words = array_values(array_unique(array_map(fn ($w) => mb_substr($w, 0, max(3, min(6, mb_strlen($w) - 1))),
            array_filter(preg_split('/[^\pL\pN]+/u', Str::lower(Str::ascii($question))) ?: [], fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true)))));
        if ($words === []) {
            return [];
        }
        $scored = [];
        foreach (self::all() as $a) {
            $title = Str::lower(Str::ascii($a['title']));
            $text = Str::lower(Str::ascii($a['text']));
            $score = 0;
            foreach ($words as $w) {
                $score += (str_contains($title, $w) ? 4 : 0) + min(3, substr_count($text, $w));
            }
            if ($score > 0) {
                $scored[] = [$score, $a];
            }
        }
        usort($scored, fn ($x, $y) => $y[0] <=> $x[0]);

        return array_map(fn ($s) => $s[1], array_slice($scored, 0, $limit));
    }

    /** Para las pruebas: vuelve a leer el archivo. */
    public static function forget(): void
    {
        self::$articles = null;
    }
}
