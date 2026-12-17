<?php

namespace App\Support\Kits;

use App\Jobs\VerifyKitStory;
use App\Models\AcceptanceCriterion;
use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\ScanRunner;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\Version;
use App\Support\Ai\AiBudget;
use App\Support\Ai\AiClient;
use App\Support\Ai\CrossReview;
use App\Support\Ai\ProjectCapReached;
use App\Support\Ai\Verification;
use App\Support\Security\ResultParser;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S47 (KIT-04) · «Avance del kit»: cuánto de cada historia vigente del kit está programado.
 *
 * 1. Evidencia sin IA. Con un runner de código 1.2.0 o más nuevo (S47-3), el runner clona el repositorio y por cada
 *    historia busca los archivos que citan su código (ENT-01) y los que tienen las palabras más específicas de sus
 *    criterios (tablas, rutas, clases, comandos); hasta 10 archivos y 30 000 caracteres por historia. Sin ese runner, se
 *    usan los commits y pull requests vinculados a la historia (KIT-03).
 * 2. Sin evidencia → «sin_evidencia», sin gastar IA. Si los archivos son los mismos que en la corrida anterior, se reusa
 *    su veredicto (S47-5).
 * 3. Una consulta por historia en la cola «ia» (prompts/avance_kit_v1.md). Con otras IA, cada una evalúa por su cuenta y
 *    cada criterio queda cumplido si lo ve la mayoría.
 * 4. Nada cambia el estado de una incidencia (RN-232): una persona marca «De acuerdo» o «No de acuerdo».
 */
class KitProgress
{
    public const MAX_FILES = 10;

    public const MAX_CHARS = 30_000;

    /** Versión mínima del runner de código que sabe buscar la evidencia del kit. */
    public const RUNNER_VERSION = '1.2.0';

    /** Un runner cuenta como disponible si se reportó en este lapso. */
    private const RUNNER_FRESH_MINUTES = 30;

    /** Historias que el runner entrega por pedido. */
    public const STORIES_PER_POST = 10;

    private const TEMPLATE = 'prompts/avance_kit_v1.md';

    private const CHARS_PER_TOKEN = 3.5;

    private const OUTPUT_TOKENS = 1200;

    /** Palabras que no ayudan a encontrar código. */
    private const STOP = ['como', 'para', 'cada', 'desde', 'hasta', 'sobre', 'entre', 'tiene', 'queda', 'quedan', 'puede', 'pueden', 'todos', 'todas', 'otro', 'otra', 'esta', 'este', 'esto', 'solo', 'sólo', 'nunca', 'siempre', 'cuando', 'donde', 'prueba', 'pruebas', 'sistema', 'usuario', 'datos', 'proyecto', 'proyectos', 'nuevo', 'nueva', 'nuevos', 'nuevas', 'según', 'también', 'después', 'antes', 'mismo', 'misma', 'true', 'false', 'null'];

    public function __construct(
        private readonly Verification $verification,
        private readonly AiClient $client,
        private readonly AiBudget $budget,
    ) {}

    /**
     * Historias vigentes del kit, en el orden del kit, con sus criterios vigentes.
     *
     * @param  list<string>|null  $versions  nombres de versión (null = todas)
     * @return Collection<int, Issue>
     */
    public function stories(Project $project, ?array $versions = null): Collection
    {
        return Issue::with('criteria')->where('project_id', $project->id)->whereNotNull('kit_code')->where('kit_status', 'vigente')
            ->when($versions !== null, fn ($q) => $q->whereIn('version_id', Version::where('project_id', $project->id)->whereIn('name', $versions)->select('id')))
            ->orderBy('number')->get();
    }

    /** @return list<string> versiones que tienen historias vigentes del kit */
    public function versions(Project $project): array
    {
        return Version::where('project_id', $project->id)
            ->whereIn('id', Issue::where('project_id', $project->id)->whereNotNull('kit_code')->where('kit_status', 'vigente')->select('version_id'))
            ->orderBy('name')->pluck('name')->all();
    }

    /** Repositorio del proyecto que puede leer un runner de código 1.2.0, si hay uno en línea. */
    public function runnerAsset(Project $project): ?SecAsset
    {
        $asset = SecAsset::where('project_id', $project->id)->where('kind', 'repo')->where('active', true)->orderBy('id')->first();
        if (! $asset) {
            return null;
        }
        $orgId = $project->org_id;
        $ready = app(OrgContext::class)->runAsSystem(fn () => ScanRunner::where('kind', 'codigo')->where('status', 'activo')
            ->where(fn ($q) => $q->whereNull('org_id')->orWhere('org_id', $orgId))
            ->where('last_seen_at', '>=', now()->subMinutes(self::RUNNER_FRESH_MINUTES))->get(['version'])
            ->contains(fn (ScanRunner $r) => version_compare((string) $r->version, self::RUNNER_VERSION, '>=')));

        return $ready ? $asset : null;
    }

    /**
     * Cuánto costaría y cómo se buscará la evidencia.
     *
     * @param  array<string, mixed>  $scope
     * @param  Collection<int, AiReviewer>  $reviewers
     * @return array<string, mixed>
     */
    public function estimate(Project $project, array $scope, ?Collection $reviewers = null, ?AiProvider $main = null): array
    {
        $versions = isset($scope['versions']) && is_array($scope['versions']) ? array_values(array_map('strval', $scope['versions'])) : null;
        $stories = $this->stories($project, $versions);
        $asset = $this->runnerAsset($project);
        $linked = IssueCodeLink::whereIn('issue_id', $stories->pluck('id')->all() ?: [0])->pluck('issue_id')->unique()->flip();
        $candidates = $asset ? $stories->count() : $stories->filter(fn (Issue $i) => $linked->has($i->id))->count();
        $in = 0;
        foreach ($stories as $story) {
            if (! $asset && ! $linked->has($story->id)) {
                continue;
            }
            $chars = (int) (self::MAX_CHARS * 0.7) + strlen((string) $story->description) + $story->criteria->sum(fn ($c) => strlen((string) $c->text)) + 2500;
            $in += (int) ceil($chars / self::CHARS_PER_TOKEN);
        }
        $reviewers ??= collect();
        $spread = $this->verification->spread($reviewers, $reviewers->isNotEmpty() ? 'paralelo' : 'revision', $in, $candidates * self::OUTPUT_TOKENS, $candidates, $main);

        return $this->verification->withCost([
            'stories' => $stories->count(), 'with_links' => $linked->count(), 'candidates' => $candidates, 'parts' => $stories->count(),
            'evidence' => $asset ? 'runner' : 'enlaces', 'asset_id' => $asset?->id, 'versions' => $this->versions($project),
            'reviewers' => $reviewers->count(),
        ] + $spread);
    }

    /**
     * Crea una fila por historia y pone a buscar la evidencia: el runner o, sin él, los commits y PR vinculados.
     *
     * @param  array<string, mixed>  $scope
     */
    public function queue(AiVerification $run, Project $project, array $scope, User $user): void
    {
        $versions = isset($scope['versions']) && is_array($scope['versions']) ? array_values(array_map('strval', $scope['versions'])) : null;
        $stories = $this->stories($project, $versions);
        $linked = IssueCodeLink::whereIn('issue_id', $stories->pluck('id')->all() ?: [0])->pluck('issue_id')->unique()->flip();
        $runner = ($scope['evidence'] ?? null) === 'runner';
        $toAi = [];
        $payload = [];
        foreach ($stories as $story) {
            $withoutEvidence = ! $runner && ! $linked->has($story->id);
            $item = new AiVerificationItem([
                'verification_id' => $run->id, 'issue_id' => $story->id, 'verdict' => $withoutEvidence ? 'sin_evidencia' : 'pendiente',
                'note' => $withoutEvidence ? 'No tiene commits ni pull requests con su código y no hay un runner de código '.self::RUNNER_VERSION.' para buscar en el repositorio.' : null,
                'missing' => $withoutEvidence ? 'No se encontró código de esta historia.' : null,
            ]);
            $item->org_id = $run->org_id;
            $item->save();
            if ($withoutEvidence) {
                continue;
            }
            $runner ? $payload[] = ['item_id' => $item->id, 'code' => (string) $story->kit_code, 'terms' => self::terms($story)] : $toAi[] = $item->id;
        }
        $done = $stories->count() - count($toAi) - count($payload);
        $run->forceFill(['status' => 'corriendo', 'parts_total' => $stories->count(), 'parts_done' => $done, 'started_at' => now(), 'runner_done' => ! $runner])->save();

        if ($runner) {
            $this->runnerJob($run, (int) $scope['asset_id'], $payload, $user);
        }
        foreach ($toAi as $itemId) {
            VerifyKitStory::dispatch($run->org_id, $itemId, null)->onConnection(Verification::connection())->onQueue('ia')->afterCommit();
        }
        if ($stories->count() === $done && ! $runner) {
            $run->forceFill(['status' => 'terminado', 'finished_at' => now()])->save();
            $this->verification->summarize($run);
        }
    }

    /**
     * S48 (IAJ-03): sigue una corrida detenida por tope con sus historias pendientes (con runner, se vuelve a buscar su
     * evidencia, que no se guarda).
     *
     * @param  Collection<int, AiVerificationItem>  $pending
     */
    public function resume(AiVerification $run, Collection $pending, User $user): void
    {
        if ($pending->isEmpty()) {
            $run->forceFill(['runner_done' => true])->save();

            return;
        }
        if (($run->scope['evidence'] ?? null) !== 'runner') {
            foreach ($pending as $item) {
                VerifyKitStory::dispatch($run->org_id, $item->id, null)->onConnection(Verification::connection())->onQueue('ia')->afterCommit();
            }

            return;
        }
        $stories = Issue::with('criteria')->whereIn('id', $pending->pluck('issue_id'))->get()->keyBy('id');
        $payload = [];
        foreach ($pending as $item) {
            $item->forceFill(['evidence_hash' => null, 'evidence_files' => null])->save();
            if ($story = $stories[$item->issue_id] ?? null) {
                $payload[] = ['item_id' => $item->id, 'code' => (string) $story->kit_code, 'terms' => self::terms($story)];
            }
        }
        $run->forceFill(['runner_done' => false])->save();
        $this->runnerJob($run, (int) $run->scope['asset_id'], $payload, $user);
    }

    /** Pone en cola el trabajo del runner que busca la evidencia de estas historias. */
    private function runnerJob(AiVerification $run, int $assetId, array $payload, User $user): void
    {
        $asset = SecAsset::where('project_id', $run->project_id)->findOrFail($assetId);
        $job = new ScanJob([
            'project_id' => $run->project_id, 'asset_id' => $asset->id, 'source' => 'manual', 'status' => 'en_cola', 'scope' => 'revision',
            'engines' => ['kit_ia'], 'timeout_min' => 60, 'requested_by' => $user->id, 'branch' => $asset->branch ?: null, 'queued_at' => now(),
        ]);
        $job->org_id = $run->org_id;
        $job->appendLog("En cola (avance del kit con IA, pedido por {$user->name}) · lo toma un runner de código ".self::RUNNER_VERSION.' o más nuevo');
        $job->save();
        $run->forceFill(['scan_job_id' => $job->id, 'scope' => array_merge((array) $run->scope, ['stories' => $payload])])->save();
    }

    /**
     * El runner entrega la evidencia de algunas historias. Lo que no trae archivos queda «sin_evidencia»; lo que trae
     * los mismos archivos que la corrida anterior reusa su veredicto; lo demás va a la cola «ia».
     *
     * @param  list<array{item_id: int, files: list<array{path: string, content: string, source: string}>}>  $stories
     */
    public function receiveEvidence(AiVerification $run, array $stories): int
    {
        $expected = collect((array) ($run->scope['stories'] ?? []))->pluck('item_id')->map(fn ($id) => (int) $id)->flip();
        $queued = 0;
        foreach ($stories as $s) {
            $itemId = (int) $s['item_id'];
            if (! $expected->has($itemId)) {
                continue; // solo las historias que se le pidieron
            }
            DB::transaction(function () use ($run, $itemId, $s, &$queued): void {
                $item = AiVerificationItem::where('verification_id', $run->id)->lockForUpdate()->find($itemId);
                if (! $item || $item->verdict !== 'pendiente' || $item->evidence_hash !== null) {
                    return; // ya recibida (reintento del runner)
                }
                $files = $this->cleanFiles($s['files']);
                $hash = hash('sha256', json_encode(array_map(fn ($f) => [$f['path'], $f['content']], $files)));
                $item->forceFill(['evidence_hash' => $hash, 'evidence_files' => array_map(fn ($f) => ['path' => $f['path'], 'source' => $f['source']], $files)]);
                if ($files === []) {
                    $item->forceFill(['verdict' => 'sin_evidencia', 'note' => 'No se encontró en el repositorio ningún archivo que cite su código ni las palabras de sus criterios.', 'missing' => 'No se encontró código de esta historia.'])->save();
                    $this->verification->partDone($run);

                    return;
                }
                if ($previous = $this->previous($run, (int) $item->issue_id, $hash)) {
                    $item->forceFill(['verdict' => $previous->verdict, 'criteria' => $previous->criteria, 'note' => $previous->note, 'missing' => $previous->missing, 'reused' => true])->save();
                    $this->verification->partDone($run);

                    return;
                }
                $item->save();
                VerifyKitStory::dispatch($run->org_id, $item->id, $files)->onConnection(Verification::connection())->onQueue('ia')->afterCommit();
                $queued++;
            });
        }

        return $queued;
    }

    /** El runner terminó de buscar: lo que no entregó queda «sin_evidencia». */
    public function runnerFinished(AiVerification $run, ?string $commit): void
    {
        DB::transaction(function () use ($run, $commit): void {
            $locked = AiVerification::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->runner_done) {
                return;
            }
            $missing = AiVerificationItem::where('verification_id', $run->id)->where('verdict', 'pendiente')->whereNull('evidence_hash')->get();
            foreach ($missing as $item) {
                $item->forceFill(['verdict' => 'sin_evidencia', 'note' => 'El runner no entregó evidencia de esta historia.', 'missing' => 'No se encontró código de esta historia.'])->save();
            }
            $locked->forceFill(['runner_done' => true, 'commit_sha' => $commit && preg_match('/^[0-9a-f]{40}$/i', $commit) ? strtolower($commit) : $locked->commit_sha, 'parts_done' => $locked->parts_done + $missing->count()])->save();
        });
        $this->verification->finishIfDone(AiVerification::findOrFail($run->id));
    }

    /**
     * Evalúa una historia con la IA principal (y las otras IA, si se eligieron).
     *
     * @param  list<array{path: string, content: string, source: string}>|null  $files  null = buscar en los commits y PR vinculados
     */
    public function verifyStory(AiVerificationItem $item, ?array $files): void
    {
        $run = $item->verification;
        if (! $run || $run->status !== 'corriendo' || $item->verdict !== 'pendiente') {
            return;
        }
        try {
            $story = Issue::with('project')->find($item->issue_id);
            if (! $story) {
                throw new RuntimeException('La historia ya no existe.');
            }
            if ($files === null) {
                $files = $this->linkedFiles($story);
                $item->forceFill(['evidence_files' => array_map(fn ($f) => ['path' => $f['path'], 'source' => $f['source']], $files)])->save();
                if ($files === []) {
                    $item->forceFill(['verdict' => 'sin_evidencia', 'note' => 'Sus commits y pull requests no tienen archivos de código para revisar.', 'missing' => 'No se encontró código de esta historia.'])->save();
                    $this->verification->partDone($run);

                    return;
                }
            }
            $criteria = AcceptanceCriterion::where('issue_id', $story->id)->whereNull('retired_at')->orderBy('position')->get();
            $texts = $criteria->pluck('text', 'id')->all();
            $template = (string) file_get_contents(resource_path(self::TEMPLATE));
            $input = $this->input($story, $criteria, $files);
            $participants = CrossReview::participants($this->verification->mainProvider($run), $this->verification->scopeReviewers($run));
            $answers = [];
            $errors = [];
            foreach ($participants as $p) {
                try {
                    CrossReview::assertReady($p);
                    $this->budget->assertAvailable($run->project_id);
                    $this->verification->assertWithinEstimate($run);
                    $result = $this->client->complete($p['provider'], $template, $input, 4000);
                    $parsed = $this->parse($result['text'], $texts);
                    $this->verification->record($p['provider'], $run, $template, $input, $result, $parsed === null ? 'descartada' : 'ok');
                    $parsed === null ? $errors[] = "{$p['label']['name']}: la respuesta no tenía el formato pedido" : $answers[$p['key']] = $parsed + ['label' => $p['label']];
                } catch (ProjectCapReached $e) {
                    throw $e;
                } catch (Throwable $e) {
                    if ($p['key'] === 'p' && count($participants) === 1) {
                        throw $e;
                    }
                    $errors[] = "{$p['label']['name']}: ".(Verification::safeMessage($e) ?? 'no respondió');
                }
            }
            if ($answers === []) {
                throw new RuntimeException($errors[0] ?? 'La respuesta de la IA no tenía el formato pedido: se descartó.');
            }
            $final = $this->combine($answers, $texts);
            $note = trim(implode("\n", array_filter([$final['note'], $errors !== [] ? 'Sin respuesta: '.implode('; ', $errors) : null])));
            $item->forceFill(['verdict' => $final['verdict'], 'criteria' => $final['criteria'], 'note' => Str::limit($note, 2000, '…') ?: null, 'missing' => Str::limit($final['missing'], 1000, '…') ?: null])->save();
        } catch (ProjectCapReached $e) {
            // S48 (IAJ-03): queda pendiente; al reanudar se vuelve a buscar su evidencia.
            $item->forceFill(['evidence_hash' => null])->save();
            $this->verification->stopForCap($run, $e->getMessage());

            return;
        } catch (Throwable $e) {
            $item->forceFill(['verdict' => 'error', 'note' => Str::limit(Verification::safeMessage($e) ?? 'No se pudo verificar esta historia.', 480)])->save();
        }
        $this->verification->partDone($run);
    }

    /**
     * Respuesta de la IA → veredicto por criterio. «hecho/parcial/pendiente» del kit se guardan como cumple/parcial/no_visto.
     *
     * @param  array<int, string>  $criteria  id => texto
     * @return array{verdict: string, criteria: list<array<string, mixed>>, missing: string, note: ?string}|null
     */
    public function parse(string $text, array $criteria): ?array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        $map = ['hecho' => 'cumple', 'cumple' => 'cumple', 'parcial' => 'parcial', 'pendiente' => 'no_visto', 'no_visto' => 'no_visto'];
        if (! is_array($json) || ! isset($map[$json['verdict'] ?? null])) {
            return null;
        }
        $base = $this->verification->parseProgress(json_encode(['verdict' => $map[$json['verdict']]] + $json), $criteria);
        if ($base === null) {
            return null;
        }

        return $base + ['missing' => ResultParser::cleanAiOutput(Str::limit((string) ($json['missing'] ?? ''), 1000, '…'))];
    }

    /**
     * Varias IA: cada criterio queda cumplido si lo ve más de la mitad; el veredicto sale de los criterios.
     *
     * @param  array<string, array<string, mixed>>  $answers
     * @param  array<int, string>  $criteria
     * @return array{verdict: string, criteria: list<array<string, mixed>>, missing: string, note: ?string}
     */
    public function combine(array $answers, array $criteria): array
    {
        if (count($answers) === 1) {
            $only = reset($answers);

            return ['verdict' => $only['verdict'], 'criteria' => $only['criteria'], 'missing' => (string) $only['missing'], 'note' => $only['note']];
        }
        $rows = [];
        foreach (array_keys($criteria) as $id) {
            $votes = [];
            $evidence = null;
            foreach ($answers as $a) {
                $c = collect($a['criteria'])->firstWhere('id', $id);
                $votes[$a['label']['name']] = (bool) ($c['met'] ?? false);
                if ($c && ($c['met'] ?? false) && ! $evidence) {
                    $evidence = $c;
                }
            }
            $met = count(array_filter($votes)) * 2 > count($votes);
            $source = $met ? $evidence : collect(reset($answers)['criteria'])->firstWhere('id', $id);
            $rows[] = ['id' => $id, 'text' => $criteria[$id], 'met' => $met, 'evidence' => $source['evidence'] ?? '', 'file' => $source['file'] ?? null, 'line' => $source['line'] ?? null, 'votes' => $votes];
        }
        $metCount = count(array_filter($rows, fn ($r) => $r['met']));
        $verdict = $rows === [] ? reset($answers)['verdict'] : ($metCount === count($rows) ? 'cumple' : ($metCount === 0 ? 'no_visto' : 'parcial'));
        $first = reset($answers);

        return ['verdict' => $verdict, 'criteria' => $rows, 'missing' => (string) $first['missing'],
            'note' => trim(implode("\n", array_filter(array_map(fn ($a) => $a['note'] ? $a['label']['name'].': '.$a['note'] : null, $answers)))) ?: null];
    }

    /**
     * Palabras para buscar la historia en el código: lo que está entre `comillas`, nombres con guion bajo, CamelCase,
     * rutas, clases con :: y comandos (tfa:algo). Hasta 12.
     *
     * @return list<string>
     */
    public static function terms(Issue $story): array
    {
        $text = $story->title.' '.$story->criteria->pluck('text')->implode(' ');
        $found = [];
        preg_match_all('/`([^`]{3,60})`/u', $text, $m);
        foreach ($m[1] as $t) {
            $found[] = trim($t);
        }
        preg_match_all('/(?<![\w\/.-])([a-z]+(?:_[a-z0-9]+)+|[A-Z][a-z0-9]+(?:[A-Z][a-z0-9]+)+|[a-z]+:[a-z][a-z-]+|\/[a-z0-9_{}\-]+(?:\/[a-z0-9_{}\-]+)+|[\w-]+\.(?:php|tsx?|py|md|ya?ml|json|sql))(?![\w])/u', $text, $m);
        foreach ($m[1] as $t) {
            $found[] = $t;
        }
        $found = array_filter(array_map(fn ($t) => trim($t, " .,;:()«»\"'"), $found), fn ($t) => mb_strlen($t) >= 4 && ! in_array(Str::lower($t), self::STOP, true) && ! preg_match('/\s{2,}/', $t));

        return array_slice(array_values(array_unique($found)), 0, 12);
    }

    /** @return list<array{path: string, content: string, source: string}> archivos de los commits y PR vinculados */
    private function linkedFiles(Issue $story): array
    {
        $files = [];
        foreach ($this->verification->issueFiles($story) as $f) {
            $files[] = ['path' => (string) $f['name'], 'content' => (string) $f['patch'], 'source' => 'vinculado'];
        }

        return $this->cleanFiles($files);
    }

    /**
     * Sin rutas ni archivos que no se revisan, sin claves ni datos personales y con el tope de caracteres.
     *
     * @param  list<array<string, mixed>>  $files
     * @return list<array{path: string, content: string, source: string}>
     */
    private function cleanFiles(array $files): array
    {
        $out = [];
        $budget = self::MAX_CHARS;
        foreach (array_slice($files, 0, self::MAX_FILES) as $f) {
            $path = Str::limit(str_replace('\\', '/', (string) ($f['path'] ?? '')), 300, '');
            if ($path === '' || str_contains($path, '..') || preg_match(Verification::SKIP, $path) || $budget <= 0) {
                continue;
            }
            $content = Str::limit(Verification::clean((string) ($f['content'] ?? '')), $budget, "\n[recortado]");
            $budget -= strlen($content);
            $out[] = ['path' => $path, 'content' => $content, 'source' => in_array($f['source'] ?? '', ['codigo', 'palabras', 'vinculado'], true) ? $f['source'] : 'palabras'];
        }

        return $out;
    }

    /** El veredicto de la corrida anterior para la misma historia, si se juzgó con los mismos archivos. */
    private function previous(AiVerification $run, int $issueId, string $hash): ?AiVerificationItem
    {
        return AiVerificationItem::where('issue_id', $issueId)->where('evidence_hash', $hash)->whereIn('verdict', ['cumple', 'parcial', 'no_visto'])
            ->whereHas('verification', fn ($q) => $q->where('project_id', $run->project_id)->where('kind', 'kit')->where('id', '<', $run->id))
            ->orderByDesc('id')->first();
    }

    /**
     * Lo único que sale hacia la IA: la historia, sus criterios y los archivos, limpios.
     *
     * @param  Collection<int, AcceptanceCriterion>  $criteria
     * @param  list<array{path: string, content: string, source: string}>  $files
     */
    private function input(Issue $story, Collection $criteria, array $files): string
    {
        $parts = ["Historia {$story->kit_code}: ".Verification::clean((string) $story->title)];
        if (trim((string) $story->description) !== '') {
            $parts[] = 'Descripción: '.Str::limit(Verification::clean((string) $story->description), 3000);
        }
        $parts[] = 'Criterios de aceptación:';
        foreach ($criteria as $c) {
            $parts[] = "  - Criterio #{$c->id}: ".Verification::clean((string) $c->text);
        }
        $parts[] = "\nArchivos relacionados (hasta ".self::MAX_FILES.'):';
        foreach ($files as $f) {
            $why = ['codigo' => 'cita el código de la historia', 'palabras' => 'tiene palabras de sus criterios', 'vinculado' => 'cambiado en un commit o PR de la historia'][$f['source']];
            $parts[] = "\n--- {$f['path']} ({$why})\n{$f['content']}";
        }

        return implode("\n", $parts);
    }
}
