<?php

namespace App\Support\Ai;

use App\Http\Controllers\Api\AiSettingsController;
use App\Jobs\CrossReviewDelivery;
use App\Models\AcceptanceCriterion;
use App\Models\AiEvaluation;
use App\Models\AiObservation;
use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\Delivery;
use App\Models\DeliveryTask;
use App\Models\Issue;
use App\Models\QaTestCase;
use App\Models\User;
use App\Support\Code\CoAuthors;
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
 *  - S42-3: si la organización eligió otras IA, revisan después en segundo plano (revisión o en paralelo). Sus observaciones
 *    cuelgan de la revisión principal (la que mira la puerta de entrega) y su consumo se registra aparte («sup_cruzada»).
 */
class Supervisor
{
    public const MAX_FILES = 20;

    public const MAX_DIFF_CHARS = 60_000;

    /** Uso con que se registra el consumo de las otras IA (la puerta mira solo la revisión principal). */
    public const CROSS_USAGE = 'sup_cruzada';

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
        $this->budget->assertAvailable($delivery->project_id);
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
        $mainLabel = ['id' => null, 'name' => 'IA principal', 'provider' => (string) $provider->provider, 'model' => (string) $provider->model];
        AiObservation::where('evaluation_id', $evaluation->id)->update(['found_by' => json_encode([$mainLabel])]);
        Activities::log($delivery->project, null, 'delivery.supervisor', 'El supervisor IA revisó el expediente '.$delivery->label().': '.count($valid ?? []).' observaciones'.($independent ? '' : ' (revisión no independiente)'));
        $this->gate->evaluate($delivery, refresh: false);
        if ($valid !== null && AiSettingsController::supervisorCross()['reviewers'] !== []) {
            CrossReviewDelivery::dispatch((string) $delivery->org_id, $delivery->id, $evaluation->id)->onConnection(config('queue.default') === 'sync' ? 'sync' : Verification::QUEUE);
        }

        return count($valid ?? []);
    }

    /**
     * S42-3 · Las otras IA del supervisor revisan el mismo material que la IA principal (lo que quedó guardado en su
     * evaluación). Revisión: votan lo que encontró la principal. En paralelo: también buscan por su cuenta, se juntan las
     * repetidas y cada IA (la principal incluida) vota lo que encontraron las demás.
     */
    public function crossReview(Delivery $delivery, int $evaluationId): void
    {
        $main = AiEvaluation::where('delivery_id', $delivery->id)->where('usage', 'supervisor')->find($evaluationId);
        $cfg = AiSettingsController::supervisorCross();
        if (! $main || $main->status !== 'ok' || $main->head_sha !== $delivery->head_sha || ! $main->input || $cfg['reviewers'] === []) {
            return; // ya hay un commit más nuevo, o la entrada se borró por antigüedad
        }
        // S47 (IAJ-01, RN-233): las otras IA del mismo proveedor que la del programador no revisan.
        $generators = Independence::forDelivery($delivery);
        $reviewers = AiReviewer::whereIn('id', $cfg['reviewers'])->orderBy('id')->get()
            ->filter(fn (AiReviewer $r) => $r->ready() && ! Independence::excludes($generators, (string) $r->provider, $r->model))->take(app(ReviewerRules::class)->get()['max_per_pr'])->values();
        if ($reviewers->isEmpty()) {
            return;
        }
        $participants = CrossReview::participants(self::provider('supervisor'), $reviewers);
        $labels = collect($participants)->keyBy('key')->map(fn ($p) => $p['label']);
        $input = (string) $main->input;
        $template = (string) file_get_contents(resource_path('prompts/supervisor_v1.md'));
        $existing = AiObservation::where('evaluation_id', $main->id)->orderBy('id')->get();
        $active = ['p'];
        $found = ['p' => $existing->map(fn (AiObservation $o) => $o->only(['kind', 'severity', 'certainty', 'requirement', 'file', 'line', 'evidence', 'reproduction', 'suggested_test']) + ['_id' => $o->id])->all()];

        if ($cfg['mode'] === 'paralelo') {
            foreach ($participants as $p) {
                if (! $p['reviewer']) {
                    continue;
                }
                try {
                    CrossReview::assertReady($p);
                    $this->budget->assertAvailable($delivery->project_id);
                    $result = $this->client->complete($p['provider'], $template, $input, 6000);
                    [$valid] = $this->validate($result['text']);
                    $this->recordCross($p['provider'], $delivery, $template, $input, $result, $valid === null ? 'descartada' : 'ok');
                    if ($valid === null) {
                        continue;
                    }
                    $found[$p['key']] = array_map(fn (array $o) => array_map(fn ($v) => is_string($v) ? ResultParser::cleanAiOutput($v) : $v, $o), $valid);
                    $active[] = $p['key'];
                } catch (Throwable) {
                    // Si una IA falla, las demás siguen; la falla queda en su registro de consumo cuando hubo respuesta.
                }
            }
        } else {
            $active = array_merge($active, $reviewers->map(fn (AiReviewer $r) => 'r'.$r->id)->all());
            $found = ['p' => $found['p']];
        }

        // Junta las repetidas: las de la principal ya existen; las nuevas se crean colgando de la revisión principal.
        $rows = [];
        $foundBy = [];
        foreach (CrossReview::merge($found) as $group) {
            $by = array_map(fn ($k) => $labels[$k], $group['found_by']);
            if (isset($group['row']['_id'])) {
                $obs = $existing->firstWhere('id', $group['row']['_id']);
                $obs->forceFill(['found_by' => $by, 'severity' => $group['row']['severity']])->save();
            } else {
                $data = $group['row'];
                unset($data['_id']);
                $obs = new AiObservation($data + ['evaluation_id' => $main->id, 'delivery_id' => $delivery->id, 'head_sha' => $delivery->head_sha, 'status' => 'por_verificar', 'found_by' => $by]);
                $obs->org_id = $delivery->org_id;
                $obs->save();
            }
            $rows[] = $obs;
            $foundBy[] = $group['found_by'];
        }

        // Votación: cada IA activa opina de lo que no encontró ella.
        $opinions = array_fill(0, count($rows), []);
        $cross = app(CrossReview::class);
        foreach ($participants as $p) {
            $mine = array_values(array_filter(array_keys($rows), fn ($i) => ! in_array($p['key'], $foundBy[$i], true)));
            if (! in_array($p['key'], $active, true) || $mine === []) {
                continue;
            }
            try {
                CrossReview::assertReady($p);
                $this->budget->assertAvailable($delivery->project_id);
                $lines = array_map(fn ($i) => CrossReview::line($rows[$i]->only(['severity', 'file', 'line']), (string) $rows[$i]->evidence), $mine);
                $answer = $cross->ask($p['provider'], $input, $lines);
                $this->recordCross($p['provider'], $delivery, $answer['template'], $answer['input'], $answer['result'], $answer['valid'] ? 'ok' : 'descartada');
                foreach ($answer['votes'] as $n => $vote) {
                    $opinions[$mine[$n]][$p['key']] = $p['label'] + $vote;
                }
            } catch (Throwable) {
                // sigue con las demás
            }
        }
        foreach ($rows as $i => $obs) {
            $list = array_values($opinions[$i]);
            $votes = ['confirma' => count($foundBy[$i]), 'rechaza' => 0, 'no_se_puede' => 0];
            foreach ($list as $o) {
                $votes[$o['verdict']]++;
            }
            $obs->forceFill(['second_opinion' => $list, 'consensus' => CrossReview::consensus($votes, count($active))])->save();
        }
        Activities::log($delivery->project, null, 'delivery.supervisor', 'Las otras IA revisaron el expediente '.$delivery->label().' ('.($cfg['mode'] === 'paralelo' ? 'en paralelo' : 'revisión').', '.count($active).' IA): '.count($rows).' observaciones');
        $this->gate->evaluate($delivery, refresh: false);
    }

    private function recordCross(AiProvider $provider, Delivery $delivery, string $template, string $input, array $result, string $status): void
    {
        $this->budget->record($provider, self::CROSS_USAGE, ['project_id' => $delivery->project_id, 'delivery_id' => $delivery->id, 'prompt_hash' => hash('sha256', $template), 'head_sha' => $delivery->head_sha,
            'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'], 'status' => $status,
            'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 30_000, '')]]);
    }

    /** Lo único que sale hacia el proveedor: diff recortado y limpio, criterios y reglas. */
    public function input(Delivery $delivery, array $files): string
    {
        $parts = ["Pull request #{$delivery->pr_number}: ".($delivery->title ?? '')];
        $issueIds = DeliveryTask::where('delivery_id', $delivery->id)->pluck('issue_id');
        foreach (Issue::whereIn('id', $issueIds->all() ?: [0])->get() as $issue) {
            $parts[] = "\nIncidencia {$delivery->project->key}-{$issue->number}: {$issue->title}";
            foreach (AcceptanceCriterion::where('issue_id', $issue->id)->whereNull('retired_at')->orderBy('position')->get() as $c) {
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

    /**
     * RN-171 y S47 (IAJ-01, RN-233): ¿el supervisor es distinto de la IA con que se programó? No lo es si su proveedor
     * está entre los del programador o si los commits del PR la firman como coautora (Co-Authored-By).
     */
    public function independent(Delivery $delivery, AiProvider $provider, array $commits): bool
    {
        $family = Independence::family((string) $provider->provider, $provider->model);
        if (in_array($family, Independence::forDelivery($delivery), true)) {
            return false;
        }
        $coauthors = collect($commits)->flatMap(fn ($c) => CoAuthors::detect((string) ($c['commit']['message'] ?? '')))->unique()->all();

        return ! in_array($family, $coauthors, true);
    }

    /** PRU-03: propone casos de prueba para una incidencia; quedan en borrador. */
    public function proposeCases(Issue $issue, User $user): int
    {
        $provider = self::provider('pruebas');
        $this->budget->assertAvailable($issue->project_id);
        $criteria = AcceptanceCriterion::where('issue_id', $issue->id)->whereNull('retired_at')->orderBy('position')->get();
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
