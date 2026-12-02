<?php

namespace App\Support\Ai;

use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Support\Security\ResultParser;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S42-2 · Varias IA que se supervisan entre ellas (lo usan el análisis con IA y el supervisor de pull requests).
 *  - Modo «revision» (S39): la IA principal busca y las demás confirman o rechazan lo que encontró.
 *  - Modo «paralelo»: todas analizan lo mismo por su cuenta; lo que encuentran varias se junta en una sola observación
 *    (mismo archivo y línea cercana) y cada IA vota lo que encontraron las otras. Quien lo encontró cuenta como «confirma».
 *  - Resultado: confirmada si confirman más de la mitad de las IA que participan, rechazada si rechazan más de la mitad,
 *    sin_revisar si nadie opinó y empate en lo demás.
 */
class CrossReview
{
    public const MODES = ['revision' => 'Revisión: la principal busca y las demás confirman', 'paralelo' => 'En paralelo: todas analizan y se votan entre ellas'];

    /** Líneas de distancia para considerar que dos IA hablan del mismo problema en un archivo. */
    private const SAME_LINE = 3;

    public function __construct(private readonly AiClient $client) {}

    /**
     * Participantes: la IA principal (clave «p») y las otras IA elegidas (clave «r{id}»).
     *
     * @param  Collection<int, AiReviewer>  $reviewers
     * @return list<array{key: string, provider: AiProvider, label: array{id: int|null, name: string, provider: string, model: string}, reviewer: AiReviewer|null}>
     */
    public static function participants(AiProvider $main, Collection $reviewers): array
    {
        $list = [['key' => 'p', 'provider' => $main, 'label' => ['id' => null, 'name' => 'IA principal', 'provider' => (string) $main->provider, 'model' => (string) $main->model], 'reviewer' => null]];
        foreach ($reviewers as $r) {
            $list[] = ['key' => 'r'.$r->id, 'provider' => $r->asProvider(), 'label' => $r->label(), 'reviewer' => $r];
        }

        return $list;
    }

    /**
     * Junta lo que encontró cada IA: una observación por problema, con quiénes la encontraron.
     *
     * @param  array<string, list<array<string, mixed>>>  $found  clave del participante => observaciones
     * @return list<array{row: array<string, mixed>, found_by: list<string>}>
     */
    public static function merge(array $found): array
    {
        $groups = [];
        foreach ($found as $key => $rows) {
            foreach ($rows as $row) {
                $match = null;
                foreach ($groups as $i => $g) {
                    if (! in_array($key, $g['found_by'], true) && self::same($g['row'], $row)) {
                        $match = $i;
                        break;
                    }
                }
                if ($match === null) {
                    $groups[] = ['row' => $row, 'found_by' => [$key]];
                } else {
                    $groups[$match]['found_by'][] = $key;
                    // Se queda la severidad más alta que vio alguna.
                    if (self::rank($row['severity'] ?? null) < self::rank($groups[$match]['row']['severity'] ?? null)) {
                        $groups[$match]['row']['severity'] = $row['severity'];
                    }
                }
            }
        }

        return $groups;
    }

    /**
     * Le pregunta a una IA qué opina de una lista de observaciones (con el mismo material que se analizó).
     * Devuelve la respuesta cruda (para registrar el consumo) y los votos válidos por número de la lista (desde 0).
     *
     * @param  list<string>  $lines
     * @param  list<int|null>  $findingIds  si la observación es sobre un hallazgo, la IA debe repetir su número
     * @return array{template: string, input: string, result: array{text: string, input_tokens: int, output_tokens: int, ms: int}, valid: bool, votes: array<int, array{verdict: string, evidence: string}>}
     */
    public function ask(AiProvider $provider, string $input, array $lines, array $findingIds = []): array
    {
        $template = (string) file_get_contents(resource_path('prompts/segunda_opinion_v1.md'));
        $list = collect($lines)->values()->map(fn (string $l, int $i) => ($i + 1).'. '.$l)->implode("\n");
        $full = $input."\n\n=== Observaciones de otra IA ===\n".$list;
        $result = $this->client->complete($provider, $template, $full, 3000);
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $result['text']) ?? $result['text']), true);
        $valid = is_array($json) && is_array($json['reviews'] ?? null);
        $votes = [];
        foreach ($valid ? $json['reviews'] : [] as $review) {
            $n = is_array($review) && is_numeric($review['n'] ?? null) ? (int) $review['n'] - 1 : -1;
            if ($n < 0 || $n >= count($lines) || isset($votes[$n]) || ! in_array($review['verdict'] ?? null, ['confirma', 'rechaza', 'no_se_puede'], true)) {
                continue;
            }
            // Sobre un hallazgo, la respuesta debe decir de cuál habla; si no coincide, se descarta (S38).
            if (($findingIds[$n] ?? null) && (int) ($review['finding'] ?? 0) !== (int) $findingIds[$n]) {
                continue;
            }
            $votes[$n] = ['verdict' => $review['verdict'], 'evidence' => ResultParser::cleanAiOutput(Str::limit((string) ($review['evidence'] ?? ''), 3000, '…'))];
        }

        return ['template' => $template, 'input' => $full, 'result' => $result, 'valid' => $valid, 'votes' => $votes];
    }

    /** Una línea por observación para mandarla a votar. */
    public static function line(array $row, string $clean): string
    {
        $file = ! empty($row['file']) ? Verification::clean((string) $row['file']).(! empty($row['line']) ? ':'.$row['line'] : '').' · ' : '';

        return (! empty($row['finding_id']) ? "Hallazgo {$row['finding_id']} · " : '').'['.($row['severity'] ?? 'media').'] '.$file.(! empty($row['ai_verdict']) ? "opinión: {$row['ai_verdict']} · " : '').$clean;
    }

    /** @param  array{confirma: int, rechaza: int, no_se_puede: int}  $votes */
    public static function consensus(array $votes, int $total): string
    {
        return match (true) {
            $total < $votes['confirma'] * 2 => 'confirmada',
            $total < $votes['rechaza'] * 2 => 'rechazada',
            array_sum($votes) === 0 => 'sin_revisar',
            default => 'empate',
        };
    }

    /** El modo pedido, o «revision» si no se pidió uno válido. */
    public static function mode(mixed $mode): string
    {
        return is_string($mode) && isset(self::MODES[$mode]) ? $mode : 'revision';
    }

    /** Si una IA lista dejó de estarlo durante la corrida, no se usa. */
    public static function assertReady(array $participant): void
    {
        if ($participant['reviewer'] && ! $participant['reviewer']->ready()) {
            throw new RuntimeException('se apagó o perdió su clave o su política.');
        }
    }

    private static function same(array $a, array $b): bool
    {
        if (! empty($a['finding_id']) || ! empty($b['finding_id'])) {
            return (int) ($a['finding_id'] ?? 0) === (int) ($b['finding_id'] ?? 0);
        }
        $fa = strtolower(trim((string) ($a['file'] ?? '')));
        $fb = strtolower(trim((string) ($b['file'] ?? '')));
        if ($fa === '' || $fa !== $fb) {
            return false;
        }
        if (empty($a['line']) || empty($b['line'])) {
            return ($a['kind'] ?? null) === ($b['kind'] ?? null) && empty($a['line']) && empty($b['line']);
        }

        return abs((int) $a['line'] - (int) $b['line']) <= self::SAME_LINE;
    }

    private static function rank(?string $severity): int
    {
        return ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3][$severity ?? ''] ?? 4;
    }
}
