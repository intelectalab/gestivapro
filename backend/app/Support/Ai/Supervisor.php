<?php

namespace App\Support\Ai;

use App\Models\AcceptanceCriterion;
use App\Models\AiObservation;
use App\Models\AiProvider;
use App\Models\Delivery;
use App\Models\DeliveryTask;
use App\Models\Issue;
use App\Models\QaTestCase;
use App\Models\User;
use App\Support\Code\GitHubClient;
use App\Support\Delivery\DeliveryGate;
use App\Support\Projects\Activities;
use App\Support\Security\ResultParser;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S30 (SUP-02, RN-171, RN-172): el supervisor IA revisa el cambio de un pull request.
 *  - Envía el diff de hasta 20 archivos (sin dependencias ni archivos generados), los criterios de las incidencias y las
 *    reglas; todo pasa antes por el limpiador de secretos y de datos personales. Nunca el repositorio completo.
 *  - Su salida se valida contra el esquema: lo que no cumple se descarta y queda registrado. No aprueba ni cambia estados.
 *  - Independencia: si usa el mismo proveedor o modelo con que se programa (ajuste del proyecto o trailers Co-Authored-By),
 *    el expediente muestra «Revisión no independiente» y el control no cuenta como cumplido.
 *  - PRU-03: también propone casos de prueba (quedan en borrador hasta que una persona los aprueba).
 */
class Supervisor
{
    public const MAX_FILES = 20;

    public const MAX_DIFF_CHARS = 60_000;

    private const SKIP = '#(^|/)(vendor|node_modules|dist|build|\.git)/|\.(lock|min\.js|map|png|jpe?g|gif|svg|pdf|zip)$|package-lock\.json$|composer\.lock$#i';

    public function __construct(private readonly AiClient $client, private readonly AiBudget $budget, private readonly DeliveryGate $gate) {}

    public static function provider(string $usage): AiProvider
    {
        $provider = AiProvider::where('usage', $usage)->first();
        if (! $provider?->ready()) {
            throw new RuntimeException(match ($usage) {
                'supervisor' => 'El supervisor IA está apagado: lo activa el Administrador en Configuración › IA.',
                'revisor' => 'El segundo revisor (verificación cruzada) está apagado: lo activa el Administrador en Configuración › IA.',
                default => 'Las propuestas con IA están apagadas: las activa el Administrador en Configuración › IA.',
            });
        }
        if (! $provider->policy_accepted_at) {
            throw new RuntimeException('Falta que un administrador acepte la política de datos de este proveedor (qué se envía y cuánto lo guarda).');
        }

        return $provider;
    }

    /** Revisa el commit vigente del expediente y guarda sus observaciones. */
    public function review(Delivery $delivery, ?User $user): int
    {
        $provider = self::provider('supervisor');
        $this->budget->assertAvailable();
        if (! $delivery->head_sha || ! $delivery->pr_number) {
            throw new RuntimeException('El supervisor revisa pull requests con su commit.');
        }
        $repo = $this->gate->repository($delivery);
        if (! $repo || ! $repo->token_encrypted) {
            throw new RuntimeException('El proyecto no tiene GitHub conectado: el supervisor necesita leer el cambio del PR (permiso «Contents: read»).');
        }
        $github = new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name);
        try {
            $files = $github->pullFiles((int) $delivery->pr_number);
            $commits = $github->pullCommits((int) $delivery->pr_number);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo leer el cambio del PR en GitHub. Revisa que el token tenga «Contents: read».');
        }
        $delivery->forceFill(['changed_files' => array_values(array_map(fn ($f) => (string) $f['filename'], $files))])->save();

        $template = (string) file_get_contents(resource_path('prompts/supervisor_v1.md'));
        $input = $this->input($delivery, $files);
        $independent = $this->independent($delivery, $provider, $commits);
        try {
            $result = $this->client->complete($provider, $template, $input, 6000);
        } catch (RuntimeException $e) {
            $this->budget->record($provider, 'supervisor', ['project_id' => $delivery->project_id, 'delivery_id' => $delivery->id, 'prompt_hash' => hash('sha256', $template), 'head_sha' => $delivery->head_sha, 'independent' => $independent, 'status' => 'error', 'error' => Str::limit($e->getMessage(), 490), 'input' => $input, 'user_id' => $user?->id]);
            throw $e;
        }
        [$valid, $discarded] = $this->validate($result['text']);
        $evaluation = $this->budget->record($provider, 'supervisor', [
            'project_id' => $delivery->project_id, 'delivery_id' => $delivery->id, 'prompt_hash' => hash('sha256', $template), 'head_sha' => $delivery->head_sha,
            'independent' => $independent, 'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'],
            'status' => $valid === null ? 'descartada' : 'ok', 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 50_000, ''), 'discarded' => $discarded], 'user_id' => $user?->id,
            'error' => $valid === null ? 'La respuesta no cumplía el esquema JSON: se descartó.' : null,
        ]);
        foreach ($valid ?? [] as $o) {
            $o = array_map(fn ($v) => is_string($v) ? ResultParser::cleanAiOutput($v) : $v, $o); // S34: filtro de salida
            $obs = new AiObservation($o + ['evaluation_id' => $evaluation->id, 'delivery_id' => $delivery->id, 'head_sha' => $delivery->head_sha, 'status' => 'por_verificar']);
            $obs->org_id = $delivery->org_id;
            $obs->save();
        }
        Activities::log($delivery->project, null, 'delivery.supervisor', 'El supervisor IA revisó el expediente '.$delivery->label().': '.count($valid ?? []).' observaciones'.($independent ? '' : ' (revisión no independiente)'));
        $this->gate->evaluate($delivery, refresh: false);

        return count($valid ?? []);
    }

    /** Lo único que sale hacia el proveedor: diff recortado y limpio, criterios y reglas. */
    public function input(Delivery $delivery, array $files): string
    {
        $parts = ["Pull request #{$delivery->pr_number}: ".($delivery->title ?? '')];
        $issueIds = DeliveryTask::where('delivery_id', $delivery->id)->pluck('issue_id');
        foreach (Issue::whereIn('id', $issueIds->all() ?: [0])->get() as $issue) {
            $parts[] = "\nIncidencia {$delivery->project->key}-{$issue->number}: {$issue->title}";
            foreach (AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->get() as $c) {
                $parts[] = "  - Criterio #{$c->id}: {$c->text}";
            }
        }
        $parts[] = "\nCambio (diff de hasta ".self::MAX_FILES.' archivos):';
        $budget = self::MAX_DIFF_CHARS;
        foreach (array_slice(array_values(array_filter($files, fn ($f) => ! preg_match(self::SKIP, (string) ($f['filename'] ?? '')))), 0, self::MAX_FILES) as $f) {
            $patch = ResultParser::maskPersonalData(ResultParser::redactText((string) ($f['patch'] ?? '')));
            $chunk = "\n--- {$f['filename']} ({$f['status']})\n".Str::limit($patch, max(0, $budget), "\n[recortado]");
            $budget -= strlen($chunk);
            $parts[] = $chunk;
            if ($budget <= 0) {
                break;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Valida la salida contra el esquema. Devuelve [observaciones válidas o null si nada sirve, cuántas se descartaron].
     *
     * @return array{0: list<array<string, mixed>>|null, 1: int}
     */
    public function validate(string $text): array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        if (! is_array($json) || ! isset($json['observations']) || ! is_array($json['observations'])) {
            return [null, 0];
        }
        $ok = [];
        $discarded = 0;
        foreach (array_slice($json['observations'], 0, 50) as $o) {
            if (! is_array($o) || ! in_array($o['kind'] ?? null, ['sospecha', 'mejora'], true) || ! in_array($o['severity'] ?? null, ['critica', 'alta', 'media', 'baja'], true)
                || ! in_array($o['certainty'] ?? null, ['alta', 'media', 'baja'], true) || trim((string) ($o['evidence'] ?? '')) === '') {
                $discarded++;

                continue;
            }
            $ok[] = [
                'kind' => $o['kind'], 'severity' => $o['severity'], 'certainty' => $o['certainty'],
                'requirement' => Str::limit((string) ($o['requirement'] ?? ''), 490, '') ?: null,
                'file' => Str::limit((string) ($o['file'] ?? ''), 490, '') ?: null,
                'line' => isset($o['line']) && is_numeric($o['line']) ? (int) $o['line'] : null,
                'evidence' => Str::limit((string) $o['evidence'], 5000, '…'),
                'reproduction' => Str::limit((string) ($o['reproduction'] ?? ''), 3000, '…') ?: null,
                'suggested_test' => Str::limit((string) ($o['suggested_test'] ?? ''), 3000, '…') ?: null,
            ];
        }

        return [$ok, $discarded];
    }

    /** RN-171: ¿el supervisor es distinto de la IA con que se programó? */
    public function independent(Delivery $delivery, AiProvider $provider, array $commits): bool
    {
        $generator = strtolower((string) DeliveryGate::settings($delivery->project_id)->generator_ai);
        $mine = [strtolower((string) $provider->provider), strtolower((string) $provider->model)];
        if ($generator !== '' && collect($mine)->contains(fn ($m) => $m !== '' && str_contains($generator, $m))) {
            return false;
        }
        $trailers = collect($commits)->map(fn ($c) => strtolower((string) ($c['commit']['message'] ?? '')))->filter(fn ($m) => str_contains($m, 'co-authored-by'))->implode("\n");
        $names = ['anthropic' => ['claude', 'anthropic'], 'openai' => ['openai', 'chatgpt', 'gpt', 'codex'], 'google' => ['gemini', 'google']];

        return ! collect($names[$provider->provider] ?? [])->contains(fn ($n) => str_contains($trailers, $n));
    }

    /** PRU-03: propone casos de prueba para una incidencia; quedan en borrador. */
    public function proposeCases(Issue $issue, User $user): int
    {
        $provider = self::provider('pruebas');
        $this->budget->assertAvailable();
        $criteria = AcceptanceCriterion::where('issue_id', $issue->id)->orderBy('position')->get();
        $template = (string) file_get_contents(resource_path('prompts/casos_v1.md'));
        $input = "Historia {$issue->project->key}-{$issue->number}: {$issue->title}\n\n".ResultParser::maskPersonalData(ResultParser::redactText(Str::limit((string) $issue->description, 4000)))
            ."\n\nCriterios:\n".$criteria->map(fn ($c) => "- #{$c->id}: {$c->text}")->implode("\n");
        $result = $this->client->complete($provider, $template, $input, 4000);
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $result['text']) ?? ''), true);
        $cases = is_array($json['cases'] ?? null) ? array_slice($json['cases'], 0, 12) : null;
        $this->budget->record($provider, 'pruebas', ['project_id' => $issue->project_id, 'prompt_hash' => hash('sha256', $template), 'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'], 'status' => $cases === null ? 'descartada' : 'ok', 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 30_000, '')], 'user_id' => $user->id]);
        $ids = $criteria->pluck('id')->all();
        $made = 0;
        foreach ($cases ?? [] as $c) {
            if (! is_array($c) || trim((string) ($c['title'] ?? '')) === '') {
                continue;
            }
            $case = new QaTestCase(['project_id' => $issue->project_id, 'issue_id' => $issue->id, 'criterion_id' => in_array((int) ($c['criterion_id'] ?? 0), $ids, true) ? (int) $c['criterion_id'] : null,
                'title' => Str::limit((string) $c['title'], 250, ''), 'kind' => 'manual', 'steps' => Str::limit((string) ($c['steps'] ?? ''), 5000, ''), 'expected' => Str::limit((string) ($c['expected'] ?? ''), 2000, ''),
                'status' => 'borrador', 'origin' => 'ia', 'created_by' => $user->id]);
            $case->org_id = $issue->org_id;
            $case->save();
            $made++;
        }

        return $made;
    }
}
