<?php

namespace App\Support\Ai;

use App\Jobs\ReviewFindings;
use App\Jobs\VerifyIssueProgress;
use App\Models\AcceptanceCriterion;
use App\Models\AiProvider;
use App\Models\AiReviewedFile;
use App\Models\AiReviewer;
use App\Models\AiVerification;
use App\Models\AiVerificationFinding;
use App\Models\AiVerificationItem;
use App\Models\AiVerificationPart;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Code\GitHubClient;
use App\Support\Kits\KitProgress;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\Activities;
use App\Support\Security\ResultParser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * S37 · Verificación con IA (D-37-1 a D-37-9).
 *
 * B «avance»: por cada incidencia terminada de una versión o sprint (hasta 50), ¿lo que pedía se ve en el código de sus
 * commits y pull requests? Las que no tienen código vinculado se marcan sin llamar a la IA. Cada incidencia es un trabajo
 * de la cola «ia» (una consulta), porque el servidor corta los pedidos a los 120 s.
 *
 * A «completa»: el runner de código (versión 1.1.0 o más) clona el repositorio, lo parte por módulos y entrega cada parte;
 * GestivaPro la limpia de claves y datos personales y la manda a la IA con la clave de la organización (que nunca sale del
 * servidor). Cada parte es un trabajo de la cola «ia». Hasta 40 partes de 60 000 caracteres.
 *
 * S38 «hallazgos»: la IA opina sobre hallazgos REALES de los escaneos (abiertos, con su fragmento ya limpio): si parecen
 * reales o falsos positivos y cómo corregirlos. De a 5 por consulta, hasta 40. No inventa hallazgos ni los cambia.
 *
 * S38-3 verificación cruzada (opcional en «completa» y «hallazgos»): el segundo revisor (otra IA, Configuración › IA ›
 * «Segundo revisor») recibe el MISMO material y las observaciones de la primera, y confirma o rechaza cada una.
 *
 * Todas usan la IA configurada para el supervisor (su política de datos ya aceptada) y el tope mensual de tokens; antes
 * de correr se muestra la estimación y se pide confirmación. Nada cambia el estado de una incidencia: decide una persona.
 */
class Verification
{
    public const USAGE = 'verificacion';

    /** Nombre de cada modo para la actividad del proyecto. */
    public const LABELS = ['avance' => 'Verificación del avance con IA', 'completa' => 'Análisis del código con IA', 'hallazgos' => 'Análisis de ciberseguridad con IA', 'kit' => 'Avance del kit con IA'];

    /** Nombre del análisis según su tipo y enfoque (S39-3: «pantallas» es la revisión completa enfocada en el frontend). */
    public static function label(string $kind, array $scope = []): string
    {
        return $kind === 'completa' && ($scope['focus'] ?? null) === 'pantallas' ? 'Análisis de pantallas con IA' : (self::LABELS[$kind] ?? 'Análisis con IA');
    }

    /**
     * S39-1 · Las IA revisoras elegidas para un análisis: de la organización, listas (encendidas, con clave y política) y
     * como mucho AiReviewer::MAX_PER_RUN. Si alguna no está lista, no se corre.
     *
     * @param  list<int|string>  $ids
     * @return Collection<int, AiReviewer>
     */
    public static function reviewers(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > AiReviewer::MAX_PER_RUN) {
            throw new RuntimeException('Elige hasta '.AiReviewer::MAX_PER_RUN.' otras IA por análisis.');
        }
        $found = $ids === [] ? collect() : AiReviewer::whereIn('id', $ids)->orderBy('id')->get();
        if ($found->count() !== count($ids) || $found->contains(fn (AiReviewer $r) => ! $r->ready())) {
            throw new RuntimeException('Alguna de las otras IA elegidas no existe o no está lista (encendida, con clave y política aceptada): revisa Configuración › IA › Otras IA.');
        }

        return $found;
    }

    /** Conexión de cola propia (retry_after de 7 minutos: cada consulta puede tardar varios minutos). */
    public const QUEUE = 'ia';

    public const MAX_ISSUES = 50;

    public const MAX_FILES_PER_ISSUE = 10;

    public const MAX_CHARS_PER_ISSUE = 30_000;

    public const MAX_PARTS = 40;

    /** D-GRA-1: tope de una revisión pedida con «Revisar todo» (una sola corrida y un solo informe). */
    public const MAX_WHOLE_PARTS = 600;

    public const PART_CHARS = ReviewScope::PART_CHARS;

    /** Runner que elige los archivos con las reglas de ReviewScope y manda la huella de cada uno. */
    public const RUNNER_VERSION = '1.6.0';

    /** D-GRA-3: horas que se espera la respuesta de un lote (el proveedor lo cierra a las 24). */
    public const ECONOMIC_HOURS = 30;

    /** S51 (runner 1.3.0): bytes que el runner deja para «[Fragmento de …: líneas X a Y de Z]» en cada trozo. */
    public const FRAGMENT_HEADER = 200;

    public const MAX_FILE_BYTES = 200_000;

    public const MAX_REQUIREMENTS = 100;

    /** Archivos por parte (como corta el runner). */
    public const MAX_FILES_PER_PART = 150;

    /** Lo que no se revisa: librerías externas, archivos generados, imágenes y archivos de dependencias. */
    public const SKIP = '#(^|/)(vendor|node_modules|dist|build|coverage|storage|\.git|\.idea|\.vscode|__pycache__)/|\.(lock|min\.js|min\.css|map|png|jpe?g|gif|svg|ico|webp|pdf|zip|gz|tar|woff2?|ttf|eot|mp4|mp3|exe|dll|so|bin|jar|class|pyc|docx?|xlsx?|pptx?)$|(^|/)(package-lock\.json|composer\.lock|yarn\.lock|pnpm-lock\.yaml)$|(^|/)(\.env(\..*)?|\.npmrc|\.pypirc|\.netrc|id_rsa|id_ed25519|id_ecdsa|credentials[^/]*\.json|[^/]*\.(pem|key|p12|pfx|jks|keystore|crt|cer|der))$#i';

    /** La corrida se detiene si lo gastado pasa este múltiplo de lo estimado (por ejemplo, un runner que reenvía partes). */
    public const MAX_OVERSPEND = 1.5;

    /** S38-2: hallazgos por corrida y por consulta, y caracteres del fragmento de cada uno. */
    /** S41: largo máximo del enfoque opcional que escribe quien pide la revisión. */
    public const MAX_NOTE = 300;

    public const MAX_FINDINGS = 40;

    public const FINDINGS_PER_PART = 5;

    private const SNIPPET_CHARS = 4000;

    /**
     * Caracteres por token (código en español e inglés) y respuesta esperada por consulta. S51: medidos en la revisión de
     * Tecsur del 17/12/2026 (una parte de 60 KB eran ~25 000 tokens y la respuesta llenaba los 6000 de tope) y, con
     * el tope nuevo, en las dos de Payroll (RRHH, 18/12/2026): 8540 de respuesta por parte normal y 14 870 por parte grande.
     */
    private const CHARS_PER_TOKEN = 2.8;

    private const OUTPUT_TOKENS = 5000;

    /** Respuesta esperada por parte normal en la revisión del código (medida en Payroll). */
    private const NORMAL_OUTPUT_TOKENS = 8500;

    /** D-GRA-4: en las partes grandes, respuesta esperada, tope de la respuesta y observaciones por parte. */
    private const LARGE_OUTPUT_TOKENS = 15000;

    private const LARGE_PART_OUTPUT_TOKENS = 24000;

    private const LARGE_OBSERVATIONS = 30;

    /**
     * S51 · Tope de la respuesta de una parte. En Claude Opus 5.5 lo que la IA razona también cuenta en este tope: con 6000
     * se cortaban o volvían vacías 9 de 11 respuestas.
     */
    public const PART_OUTPUT_TOKENS = 16000;

    public const FINDINGS_OUTPUT_TOKENS = 12000;

    public function __construct(private readonly AiClient $client, private readonly AiBudget $budget, private readonly OrgSettings $settings, private readonly EconomicBatches $batches) {}

    // ———————————————————————————————————————————— estimación

    /**
     * B: incidencias terminadas del alcance y cuánto costaría verificarlas.
     *
     * @param  array{version_id?: int|null, sprint_id?: int|null}  $scope
     * @return array<string, mixed>
     */
    public function estimateProgress(Project $project, array $scope): array
    {
        $issues = $this->progressIssues($project, $scope);
        $links = IssueCodeLink::whereIn('issue_id', $issues->pluck('id')->all() ?: [0])->get()->groupBy('issue_id');
        $prs = RepoPullRequest::whereIn('id', $links->flatten()->pluck('pull_request_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');
        $withCode = 0;
        $in = 0;
        foreach ($issues as $issue) {
            $own = $links[$issue->id] ?? collect();
            if ($own->isEmpty()) {
                continue;
            }
            $withCode++;
            $changed = $own->pluck('pull_request_id')->filter()->sum(fn ($id) => (($prs[$id]->additions ?? 0) + ($prs[$id]->deletions ?? 0)) * 60);
            $chars = min(self::MAX_CHARS_PER_ISSUE, max(6000, (int) $changed)) + strlen((string) $issue->description) + 2000;
            $in += (int) ceil($chars / self::CHARS_PER_TOKEN);
        }

        return $this->withCost(['issues' => $issues->count(), 'with_code' => $withCode, 'without_code' => $issues->count() - $withCode, 'parts' => $withCode]
            + $this->spread(collect(), 'revision', $in, $withCode * self::OUTPUT_TOKENS, $withCode));
    }

    /**
     * A: partes y costo de la revisión completa, sin clonar (lista de archivos de GitHub o del ZIP guardado).
     *
     * @param  list<string>  $folders
     * @return array<string, mixed>
     */
    public function estimateFull(Project $project, SecAsset $asset, array $folders, ?Collection $reviewers = null, string $mode = 'revision', array $options = [], ?AiProvider $main = null): array
    {
        $rules = ReviewScope::from($options);
        $screens = $rules->focus === 'pantallas';
        $known = $rules->known($asset);
        $folders = self::normalizeFolders($folders);
        $secondary = [];
        $unchanged = 0;
        $files = [];
        foreach ($this->assetFiles($project, $asset) as $f) {
            if (! self::reviewable($f['path'], $f['size'])) {
                continue;
            }
            $mine = self::inFolders($f['path'], $folders);
            if ($kind = $rules->secondary($f['path'], $f['size'])) {
                $secondary[$kind] = ($secondary[$kind] ?? 0) + ($mine ? 1 : 0);

                continue;
            }
            if (isset($known[$f['path']], $f['sha']) && $known[$f['path']] === $f['sha']) {
                $unchanged += $mine ? 1 : 0;
                if ($rules->changedOnly) {
                    continue;
                }
            }
            $files[] = $f;
        }
        // D-CIB-4: en «Pantallas», sin carpetas elegidas se usan las que tienen pantallas; si no se encuentran, hay que elegir.
        $detected = $screens && $folders === [] ? ScreenFolders::detect($files) : [];
        $folders = $folders ?: $detected;
        $chosen = array_values(array_filter($files, fn ($f) => self::inFolders($f['path'], $folders)));
        $chars = array_sum(array_column($chosen, 'size'));
        $partChars = $rules->partChars();
        $parts = self::countParts($chosen, $partChars);
        $top = [];
        foreach ($files as $f) {
            $dir = str_contains($f['path'], '/') ? strstr($f['path'], '/', true) : '(raíz)';
            $top[$dir] = ($top[$dir] ?? 0) + $f['size'];
        }
        arsort($top);
        $secondary = array_filter($secondary);
        arsort($secondary);

        $reviewers ??= collect();
        $in = (int) ceil($chars / self::CHARS_PER_TOKEN) + $parts * 3000;

        return $this->withCost([
            'files' => count($chosen), 'chars' => $chars, 'parts' => $parts, 'too_big' => $parts > self::MAX_PARTS, 'over_limit' => $parts > self::MAX_WHOLE_PARTS, 'cross' => $reviewers->isNotEmpty(), 'reviewers' => $reviewers->count(),
            'folders' => collect($top)->take(30)->map(fn ($size, $dir) => ['folder' => $dir, 'parts' => max(1, (int) ceil($size / $partChars))])->values()->all(),
            'subfolders' => (object) self::subfolders($files, 4, $partChars),
            // D-GRA-2 y D-GRA-5: lo que quedó fuera por tipo y lo que sigue igual desde la última revisión.
            'secondary' => (object) $secondary, 'unchanged' => $unchanged, 'options' => $rules->toArray(),
            'detected' => $detected, 'needs_folders' => $screens && $folders === [] && $files !== [],
        ] + $this->spread($reviewers, $mode, $in, $parts * ($rules->large ? self::LARGE_OUTPUT_TOKENS : self::NORMAL_OUTPUT_TOKENS), $parts, $main, $rules->economic ? EconomicBatches::DISCOUNT : 1.0));
    }

    /**
     * S38-2: hallazgos abiertos (con las severidades elegidas) y cuánto costaría revisarlos; con segundo revisor, el doble.
     *
     * @param  array{severities?: list<string>, reviewers?: list<int>}  $scope
     * @return array<string, mixed>
     */
    public function estimateFindings(Project $project, array $scope): array
    {
        ['take' => $findings, 'open' => $open, 'reviewed' => $reviewed] = $this->openFindings($project, $scope);
        $chars = $findings->sum(fn (Finding $f) => min(self::SNIPPET_CHARS, strlen((string) $f->snippet)) + strlen((string) $f->title) + min(1500, strlen((string) $f->description)) + 300
            + ($f->package ? FindingContext::PACKAGE_CHARS : (FindingContext::readsCode($f) ? FindingContext::CODE_CHARS : 0)));
        $parts = (int) ceil($findings->count() / self::FINDINGS_PER_PART);
        $in = (int) ceil(($chars + $parts * 3500) / self::CHARS_PER_TOKEN);
        $reviewers = self::reviewers((array) ($scope['reviewers'] ?? []));

        return $this->withCost(['findings' => $findings->count(), 'open' => $open, 'reviewed' => $reviewed, 'left' => $open - $reviewed - $findings->count(), 'parts' => $parts, 'cross' => $reviewers->isNotEmpty(), 'reviewers' => $reviewers->count()]
            + $this->spread($reviewers, CrossReview::mode($scope['mode'] ?? null), $in, $parts * self::OUTPUT_TOKENS, $parts));
    }

    /**
     * D-CIB-2 y D-CIB-3 · Los que tocan en esta corrida (hasta 40): los que no tienen opinión o cambiaron desde que la tienen.
     * Con «again» entran todos: primero los que no tienen opinión y luego los de opinión más antigua.
     *
     * @param  array{severities?: list<string>, again?: bool}  $scope
     * @return array{take: Collection<int, Finding>, open: int, reviewed: int} reviewed = los que se saltan por tener opinión
     */
    private function openFindings(Project $project, array $scope): array
    {
        $severities = array_values(array_intersect((array) ($scope['severities'] ?? []), array_keys(Finding::LEVELS_NAMES))) ?: ['critica', 'alta'];

        $open = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->whereIn('severity', $severities)
            ->orderByRaw("case severity when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end")->orderBy('id')->get();
        // Última opinión de cada uno, con la huella que tenía. Las de antes de D-CIB no llevan huella: se vuelven a revisar.
        $last = AiVerificationFinding::whereIn('finding_id', $open->pluck('id'))->whereNotNull('finding_sha')->orderBy('id')->get(['id', 'finding_id', 'finding_sha'])->keyBy('finding_id');
        [$done, $fresh] = $open->partition(fn (Finding $f) => $last->get($f->id)?->finding_sha === self::findingSha($f));
        $again = ! empty($scope['again']);
        $take = $again ? $fresh->values()->concat($done->sortBy(fn (Finding $f) => $last[$f->id]->id)->values()) : $fresh;

        return ['take' => $take->take(self::MAX_FINDINGS)->values(), 'open' => $open->count(), 'reviewed' => $again ? 0 : $done->count()];
    }

    /** Huella de lo que importa de un hallazgo. Sin la línea: que el código se mueva no lo cambia. */
    public static function findingSha(Finding $f): string
    {
        return hash('sha256', (string) json_encode([$f->severity, $f->title, $f->file, $f->snippet, $f->description, $f->package, $f->package_version, $f->fixed_version], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    // ———————————————————————————————————————————— inicio

    /**
     * Crea la corrida después de que la persona confirmó la estimación.
     *
     * @param  array<string, mixed>  $scope
     */
    public function start(Project $project, string $kind, array $scope, User $user): AiVerification
    {
        // S49 (IAJ-02): un perfil puede poner de principal a una de las otras IA en vez del supervisor.
        $preferred = isset($scope['main_pref']) ? AiReviewer::find((int) $scope['main_pref']) : null;
        $preferred = $preferred?->ready() ? $preferred : null;
        unset($scope['main_pref']);
        $provider = $preferred ? $preferred->asProvider() : Supervisor::provider('supervisor');
        $chosen = $kind === 'avance' ? collect() : self::reviewers((array) ($scope['reviewers'] ?? []))->reject(fn (AiReviewer $r) => $r->id === $preferred?->id)->values();
        // S47 (IAJ-01, RN-233): nunca revisa la IA con la que programa el equipo.
        $generators = Independence::generators($project->id);
        if ($bad = $chosen->first(fn (AiReviewer $r) => Independence::excludes($generators, (string) $r->provider, $r->model))) {
            throw new RuntimeException("«{$bad->name}» no puede revisar: ".Independence::reason((string) $bad->provider, $bad->model));
        }
        $who = Independence::resolve($provider, $chosen, $generators);
        $provider = $who['main'];
        $reviewers = $who['reviewers'];
        $mainReviewer = $who['main_reviewer'] ?? ($who['swapped'] ? null : $preferred);
        $scope['main_reviewer_id'] = $mainReviewer?->id;
        $scope['main_label'] = $mainReviewer?->label();
        // S49 (IAJ-02): si al saltar la IA del programador quedaron menos IA de las que pide el perfil, no es independiente.
        $scope['independent'] = $who['independent'] && ! ($scope['profile']['short'] ?? false);
        $scope['generators'] = $generators;
        $scope['reviewers'] = $reviewers->pluck('id')->all();
        $scope['cross'] = $reviewers->isNotEmpty();
        // S42-2: «en paralelo» necesita al menos otra IA; sin otras, es la revisión de siempre.
        $scope['mode'] = $kind !== 'avance' && $reviewers->isNotEmpty() ? CrossReview::mode($scope['mode'] ?? null) : 'revision';
        if ($kind === 'completa') {
            $rules = ReviewScope::from($scope);
            $scope = $rules->toArray() + $scope;
            if ($rules->economic && (! EconomicBatches::supports($provider) || $reviewers->isNotEmpty())) {
                throw new RuntimeException('El modo económico solo funciona con Claude (Anthropic) como IA principal y sin otras IA. Quita las otras IA o el modo económico.');
            }
            if ($rules->large && ($provider->is_local || $reviewers->contains(fn (AiReviewer $r) => (bool) $r->asProvider()->is_local))) {
                throw new RuntimeException('Las partes grandes pueden no caber en una IA local: usa las partes normales.');
            }
            $scope['focus'] = ($scope['focus'] ?? 'codigo') === 'pantallas' ? 'pantallas' : 'codigo';
            $note = isset($scope['note']) ? self::clean(Str::limit(trim((string) $scope['note']), self::MAX_NOTE, '')) : '';
            $scope['note'] = $note !== '' ? $note : null;
        }
        $this->budget->assertAvailable($project->id);

        return DB::transaction(fn () => $this->startLocked($project, $kind, $scope, $user, $provider, $reviewers));
    }

    /** @param  array<string, mixed>  $scope */
    private function startLocked(Project $project, string $kind, array $scope, User $user, AiProvider $provider, Collection $reviewers): AiVerification
    {
        Project::whereKey($project->id)->lockForUpdate()->first(); // dos pedidos a la vez no crean dos corridas
        if (AiVerification::where('project_id', $project->id)->where('kind', $kind)->whereIn('status', ['en_cola', 'corriendo'])->exists()) {
            throw new RuntimeException('Ya hay una verificación de este tipo en curso en el proyecto. Espera a que termine o detenla.');
        }
        $asset = null;
        if ($kind === 'completa') {
            $asset = SecAsset::where('project_id', $project->id)->whereIn('kind', ['repo', 'zip'])->where('active', true)->find((int) ($scope['asset_id'] ?? 0));
            if (! $asset) {
                throw new RuntimeException('Elige el repositorio o el ZIP del proyecto que se va a revisar (Seguridad › Activos).');
            }
            $scope['folders'] = self::normalizeFolders((array) ($scope['folders'] ?? []));
            $estimate = $this->estimateFull($project, $asset, $scope['folders'], $reviewers, $scope['mode'], $scope, $provider);
            if ($estimate['needs_folders']) {
                throw new RuntimeException('No encontramos las carpetas de las pantallas en este repositorio: elígelas en Análisis con IA › Pantallas.');
            }
            $scope['folders'] = $scope['folders'] ?: $estimate['detected'];
            if ($estimate['parts'] === 0) {
                throw $estimate['unchanged'] > 0 && $scope['changed_only']
                    ? new NothingToReview('No cambió ningún archivo desde la última revisión: no hay nada nuevo que revisar.')
                    : new RuntimeException('No hay archivos de código para revisar con esas carpetas.');
            }
            if ($estimate['over_limit']) {
                throw new RuntimeException("El código son {$estimate['parts']} partes y el máximo es ".self::MAX_WHOLE_PARTS.': usa partes grandes o elige solo algunas carpetas.');
            }
            if ($estimate['too_big'] && ! $scope['whole']) {
                throw new RuntimeException("El código son {$estimate['parts']} partes: para más de ".self::MAX_PARTS.' usa «Revisar todo» o elige solo algunas carpetas.');
            }
            if (ScanJob::where('asset_id', $asset->id)->whereIn('status', ['en_cola', 'corriendo'])->exists()) {
                throw new RuntimeException('Ese activo ya tiene un escaneo en cola o corriendo: espera a que termine.');
            }
        } elseif ($kind === 'hallazgos') {
            $estimate = $this->estimateFindings($project, $scope);
            if ($estimate['findings'] === 0) {
                throw new NothingToReview($estimate['reviewed'] > 0
                    ? 'Todos los hallazgos abiertos con esas prioridades ya tienen opinión y no cambiaron: no hay nada nuevo que revisar.'
                    : 'No hay hallazgos abiertos con esas severidades.');
            }
        } elseif ($kind === 'kit') {
            $estimate = app(KitProgress::class)->estimate($project, $scope, $reviewers, $provider);
            if ($estimate['stories'] === 0) {
                throw new RuntimeException('No hay historias vigentes del kit en esas versiones: importa el kit en Proyecto › Importar kit.');
            }
            $scope['evidence'] = $estimate['evidence'];
            $scope['asset_id'] = $estimate['asset_id'];
        } else {
            $estimate = $this->estimateProgress($project, $scope);
            if ($estimate['issues'] === 0) {
                throw new RuntimeException('No hay incidencias terminadas en esa versión o sprint.');
            }
        }
        $cap = $this->budget->cap();
        if ($cap > 0 && $this->budget->usedThisMonth() + $estimate['tokens'] > $cap) {
            throw new RuntimeException('La estimación ('.number_format($estimate['tokens'], 0, ',', '.').' tokens) pasaría el tope mensual de IA de la organización. Elige un alcance menor o pide al Administrador que suba el tope.');
        }
        $this->budget->assertEstimateFits($project->id, (int) $estimate['tokens']);

        $verification = new AiVerification([
            'project_id' => $project->id, 'kind' => $kind, 'status' => 'en_cola', 'scope' => $scope, 'requested_by' => $user->id,
            'estimate_tokens' => $estimate['tokens'], 'estimate_usd' => $estimate['usd'], 'parts_total' => $estimate['parts'],
            'summary' => ['provider' => $provider->provider, 'model' => $provider->model, 'mode' => $scope['mode'] ?? 'revision', 'reviewers' => $reviewers->map(fn (AiReviewer $r) => $r->label())->values()->all(), 'by_ai' => $estimate['by_ai'] ?? [],
                // S47 (IAJ-01): quién hizo el trabajo principal y si la revisión fue independiente (RN-233).
                'independent' => $scope['independent'], 'main' => $scope['main_label'] ?? null, 'generators' => $scope['generators'] ?? [],
                // S49 (IAJ-02): perfil con el que corrió y las IA que se saltaron por ser la del programador.
                'profile' => $scope['profile'] ?? null],
        ]);
        $verification->org_id = $project->org_id;
        $verification->save();

        if ($kind === 'completa') {
            $this->queueRunnerJob($verification, $asset, $user);
        } elseif ($kind === 'hallazgos') {
            $this->queueFindings($verification, $project, $scope);
        } elseif ($kind === 'kit') {
            app(KitProgress::class)->queue($verification, $project, $scope, $user);
        } else {
            $this->queueProgress($verification, $project, $scope);
        }
        Activities::log($project, null, 'ai.verification', self::label($kind, $scope).': pedido ('.number_format($estimate['tokens'], 0, ',', '.').' tokens estimados'.($reviewers->isNotEmpty() ? ', con '.$reviewers->count().' otra(s) IA'.(($scope['mode'] ?? '') === 'paralelo' ? ' en paralelo' : '') : '').')');

        return $verification->fresh();
    }

    private function queueProgress(AiVerification $verification, Project $project, array $scope): void
    {
        $issues = $this->progressIssues($project, $scope);
        $linked = IssueCodeLink::whereIn('issue_id', $issues->pluck('id')->all() ?: [0])->pluck('issue_id')->unique()->flip();
        $pending = [];
        foreach ($issues as $issue) {
            $item = new AiVerificationItem(['verification_id' => $verification->id, 'issue_id' => $issue->id, 'verdict' => $linked->has($issue->id) ? 'pendiente' : 'sin_codigo',
                'note' => $linked->has($issue->id) ? null : 'No tiene commits ni pull requests vinculados (se vinculan escribiendo la clave de la incidencia en el commit o el PR).']);
            $item->org_id = $verification->org_id;
            $item->save();
            if ($item->verdict === 'pendiente') {
                $pending[] = $item->id;
            }
        }
        // Primero «corriendo» y el total; después la cola (si la cola corre al instante, encuentra la corrida lista).
        $verification->forceFill(['status' => $pending !== [] ? 'corriendo' : 'terminado', 'parts_total' => count($pending), 'started_at' => now(), 'finished_at' => $pending !== [] ? null : now()])->save();
        if ($pending === []) {
            $this->summarize($verification);

            return;
        }
        foreach ($pending as $itemId) {
            VerifyIssueProgress::dispatch($verification->org_id, $itemId)->onConnection(self::connection())->onQueue('ia')->afterCommit();
        }
    }

    private function queueFindings(AiVerification $verification, Project $project, array $scope): void
    {
        $chunks = $this->openFindings($project, $scope)['take']->pluck('id')->chunk(self::FINDINGS_PER_PART)->map(fn ($c) => $c->values()->all())->values();
        $verification->forceFill(['status' => 'corriendo', 'parts_total' => $chunks->count(), 'started_at' => now()])->save();
        foreach ($chunks as $i => $ids) {
            // D-TAR: qué hallazgos van en cada grupo, para poder pausar y seguir con los que faltan.
            $part = new AiVerificationPart(['verification_id' => $verification->id, 'number' => $i + 1, 'status' => 'pendiente', 'files' => $ids]);
            $part->org_id = $verification->org_id;
            $part->save();
            ReviewFindings::dispatch($verification->org_id, $verification->id, $i + 1, $ids)->onConnection(self::connection())->onQueue('ia')->afterCommit();
        }
    }

    public function queueRunnerJob(AiVerification $verification, SecAsset $asset, User $user): void
    {
        $job = new ScanJob([
            'project_id' => $asset->project_id, 'asset_id' => $asset->id, 'source' => 'manual', 'status' => 'en_cola', 'scope' => 'revision',
            'engines' => ['revision_ia'], 'timeout_min' => 60, 'requested_by' => $user->id,
            'branch' => $asset->kind === 'repo' ? ($asset->branch ?: null) : null, 'queued_at' => now(),
        ]);
        $job->org_id = $asset->org_id;
        $job->appendLog("En cola (revisión completa con IA, pedida por {$user->name}) · lo toma un runner de código ".self::RUNNER_VERSION.' o más nuevo');
        $job->save();
        $verification->forceFill(['scan_job_id' => $job->id])->save();
    }

    // ———————————————————————————————————————————— B: una incidencia

    public function verifyIssue(AiVerificationItem $item): void
    {
        $verification = $item->verification;
        if (! $verification || $verification->status !== 'corriendo' || $item->verdict !== 'pendiente') {
            return;
        }
        $issue = Issue::with('project')->find($item->issue_id);
        try {
            $provider = $this->mainProvider($verification);
            $this->budget->assertAvailable($verification->project_id);
            $this->assertWithinEstimate($verification);
            if (! $issue) {
                throw new RuntimeException('La incidencia ya no existe.');
            }
            $criteria = AcceptanceCriterion::where('issue_id', $issue->id)->whereNull('retired_at')->orderBy('position')->get();
            $template = (string) file_get_contents(resource_path('prompts/verificacion_avance_v1.md'));
            $input = $this->issueInput($issue, $criteria, $this->issueFiles($issue));
            $result = $this->client->complete($provider, $template, $input, 4000);
            $parsed = $this->parseProgress($result['text'], $criteria->pluck('text', 'id')->all());
            $this->record($provider, $verification, $template, $input, $result, $parsed === null ? 'descartada' : 'ok');
            if ($parsed === null) {
                throw new RuntimeException('La respuesta de la IA no tenía el formato pedido: se descartó.');
            }
            $item->forceFill(['verdict' => $parsed['verdict'], 'criteria' => $parsed['criteria'], 'note' => $parsed['note']])->save();
        } catch (ProjectCapReached $e) {
            $this->stopForCap($verification, $e->getMessage()); // la incidencia queda pendiente: se revisa al reanudar

            return;
        } catch (Throwable $e) {
            $item->forceFill(['verdict' => 'error', 'note' => Str::limit(self::safeMessage($e) ?? 'No se pudo verificar esta incidencia.', 480)])->save();
        }
        $this->partDone($verification);
    }

    /** @return list<array{name: string, patch: string}> */
    public function issueFiles(Issue $issue): array
    {
        $repo = Repository::where('project_id', $issue->project_id)->first();
        if (! $repo || ! $repo->token_encrypted) {
            throw new RuntimeException('El proyecto no tiene GitHub conectado: hace falta para leer el código de los commits y pull requests.');
        }
        $github = new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name);
        $links = IssueCodeLink::where('issue_id', $issue->id)->get();
        $files = [];
        foreach (RepoPullRequest::whereIn('id', $links->pluck('pull_request_id')->filter()->all() ?: [0])->orderByDesc('number')->limit(3)->get() as $pr) {
            foreach ($github->pullFiles((int) $pr->number) as $f) {
                $files[] = ['name' => (string) $f['filename'], 'patch' => (string) ($f['patch'] ?? '')];
            }
        }
        if ($files === []) {
            foreach (RepoCommit::whereIn('id', $links->pluck('commit_id')->filter()->all() ?: [0])->orderByDesc('committed_at')->limit(5)->get() as $commit) {
                foreach ($github->commitFiles((string) $commit->sha) as $f) {
                    $files[] = ['name' => (string) $f['filename'], 'patch' => (string) ($f['patch'] ?? '')];
                }
            }
        }

        return array_slice(array_values(array_filter($files, fn ($f) => ! preg_match(self::SKIP, $f['name']))), 0, self::MAX_FILES_PER_ISSUE);
    }

    /** Lo único que sale hacia el proveedor en B: la incidencia, sus criterios y el código cambiado, limpio. */
    public function issueInput(Issue $issue, Collection $criteria, array $files): string
    {
        $parts = ["Incidencia {$issue->project->key}-{$issue->number}: ".self::clean((string) $issue->title)];
        if (trim((string) $issue->description) !== '') {
            $parts[] = 'Descripción: '.Str::limit(self::clean((string) $issue->description), 4000);
        }
        foreach ($criteria as $c) {
            $parts[] = "  - Criterio #{$c->id}: ".self::clean((string) $c->text);
        }
        $parts[] = "\nCódigo cambiado (hasta ".self::MAX_FILES_PER_ISSUE.' archivos):';
        $budget = self::MAX_CHARS_PER_ISSUE;
        foreach ($files as $f) {
            $chunk = "\n--- ".self::clean($f['name'])."\n".Str::limit(self::clean($f['patch']), max(0, $budget), "\n[recortado]");
            $budget -= strlen($chunk);
            $parts[] = $chunk;
            if ($budget <= 0) {
                break;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<int, string>  $criteria  id => texto
     * @return array{verdict: string, criteria: list<array<string, mixed>>, note: string|null}|null
     */
    public function parseProgress(string $text, array $criteria): ?array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        if (! is_array($json) || ! in_array($json['verdict'] ?? null, ['cumple', 'parcial', 'no_visto'], true)) {
            return null;
        }
        $rows = [];
        foreach (array_slice((array) ($json['criteria'] ?? []), 0, 50) as $c) {
            $id = is_array($c) && isset($c['id']) && is_numeric($c['id']) ? (int) $c['id'] : 0;
            if (! isset($criteria[$id]) || ! is_bool($c['met'] ?? null)) {
                continue; // solo criterios de esta incidencia
            }
            $rows[$id] = ['id' => $id, 'text' => $criteria[$id], 'met' => $c['met'],
                'evidence' => ResultParser::cleanAiOutput(Str::limit((string) ($c['evidence'] ?? ''), 2000, '…')),
                'file' => Str::limit((string) ($c['file'] ?? ''), 490, '') ?: null,
                'line' => isset($c['line']) && is_numeric($c['line']) ? (int) $c['line'] : null];
        }
        // Los criterios que la IA no menciona quedan sin evidencia (no cumplidos), para que se vean.
        foreach ($criteria as $id => $textCriterion) {
            $rows[$id] ??= ['id' => $id, 'text' => $textCriterion, 'met' => false, 'evidence' => 'La IA no lo evaluó.', 'file' => null, 'line' => null];
        }
        $verdict = $json['verdict'];
        if ($rows !== []) { // el veredicto no puede contradecir los criterios
            $met = count(array_filter($rows, fn ($r) => $r['met']));
            $verdict = $met === count($rows) ? 'cumple' : ($met === 0 ? 'no_visto' : 'parcial');
        }

        return ['verdict' => $verdict, 'criteria' => array_values($rows), 'note' => ResultParser::cleanAiOutput(Str::limit((string) ($json['note'] ?? ''), 2000, '…')) ?: null];
    }

    // ———————————————————————————————————————————— A: una parte del repositorio

    /**
     * El runner entrega una parte: se limpia y queda en la cola «ia». Devuelve false si ya se había recibido.
     *
     * @param  list<array{path: string, content: string}>  $files
     */
    public function receivePart(AiVerification $verification, int $index, int $total, array $files): bool
    {
        $raw = array_sum(array_map(fn ($f) => strlen((string) $f['content']), $files));
        $limit = ReviewScope::from((array) $verification->scope)->partChars() * 1.2;
        if ($raw > $limit) {
            // Se corta antes de limpiar (no se procesa de más) y se dice qué archivo la agranda.
            $biggest = collect($files)->sortByDesc(fn ($f) => strlen((string) $f['content']))->first();
            throw new RuntimeException('La parte '.$index.' pesa '.(int) round($raw / 1000).' KB y el máximo es '.(int) ($limit / 1000).' KB; el archivo más grande es «'
                .Str::limit((string) ($biggest['path'] ?? ''), 200).'» ('.(int) round(strlen((string) ($biggest['content'] ?? '')) / 1000).' KB). Actualiza el runner de código a la versión '.self::RUNNER_VERSION.', que parte los archivos grandes.');
        }
        $clean = [];
        $prints = [];
        foreach ($files as $f) {
            $path = (string) $f['path'];
            if (! preg_match(self::SKIP, $path)) {
                $prints[] = ['path' => $path, 'sha' => $f['sha'] ?? null, 'piece' => (int) ($f['piece'] ?? 1), 'pieces' => (int) ($f['pieces'] ?? 1)];
                $clean[] = ['path' => $path, 'content' => self::clean((string) $f['content'])];
            }
        }
        $duplicate = false;
        DB::transaction(function () use ($verification, $index, $total, $clean, $prints, &$duplicate): void {
            $run = AiVerification::whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $received = array_map('intval', (array) ($run->parts_received ?? []));
            // D-TAR: si se reanudó, las partes de antes de la pausa ya cuentan.
            $base = RunControl::base($run);
            if ($received === []) {
                if ($total > RunControl::maxParts($run)) {
                    throw new RuntimeException("El runner armó {$total} partes y lo estimado eran ".max(0, $run->parts_total - $base).': la revisión se detuvo para no gastar de más.');
                }
            } elseif ($base + $total !== $run->parts_total) {
                throw new RuntimeException('El runner cambió el número de partes a mitad de la revisión: se detuvo.');
            }
            if ($index < 1 || $index > $total) {
                throw new RuntimeException("La parte {$index} no existe (son {$total}).");
            }
            if ($run->runner_done) {
                throw new RuntimeException('El runner ya había avisado que terminó: no se reciben más partes.');
            }
            if (in_array($index, $received, true)) {
                $duplicate = true; // un reintento del runner (por ejemplo, tras un corte de red): no se cobra dos veces

                return;
            }
            $received[] = $index;
            $run->forceFill(['status' => 'corriendo', 'parts_total' => $base + $total, 'parts_received' => $received, 'started_at' => $run->started_at ?? now()])->save();
            $part = AiVerificationPart::firstOrNew(['verification_id' => $run->id, 'number' => RunControl::offset($run) + $index]);
            $part->org_id = $run->org_id;
            $part->forceFill(['status' => 'pendiente', 'files' => $prints])->save();
            app(RunControl::class)->queuePart($run, $part, $clean);
        });

        return ! $duplicate;
    }

    /** @param  list<array{path: string, content: string}>  $files */
    public function reviewPart(AiVerification $verification, int $index, array $files): void
    {
        if ($verification->status !== 'corriendo' || ! app(RunControl::class)->claim($verification, $index)) {
            return;
        }
        try {
            $provider = $this->mainProvider($verification);
            $this->budget->assertAvailable($verification->project_id);
            $this->assertWithinEstimate($verification);
            $screens = ($verification->scope['focus'] ?? null) === 'pantallas';
            $requirements = $screens ? collect() : $this->requirements($verification->project);
            $template = (string) file_get_contents(resource_path($screens ? 'prompts/revision_pantallas_v1.md' : 'prompts/revision_completa_v1.md'));
            $rules = ReviewScope::from((array) $verification->scope);
            $tokens = $rules->large ? self::LARGE_PART_OUTPUT_TOKENS : self::PART_OUTPUT_TOKENS;
            $input = $this->partInput($requirements, $files, $index, $verification->parts_total, $verification->scope['note'] ?? null, $rules->large ? self::LARGE_OBSERVATIONS : null);
            if (CrossReview::mode($verification->scope['mode'] ?? null) === 'paralelo') {
                $complete = $this->parallelPart($verification, $provider, $template, $input, $requirements, $screens, "Parte {$index}", $index, $tokens);
                $this->closePart($verification, $index, $complete);
                $this->partDone($verification);

                return;
            }
            if ($rules->economic) {
                // D-GRA-3: queda en el lote del proveedor; collectEconomic recoge la respuesta y cierra la parte.
                $batch = $this->batches->submit($provider, $template, $input, $tokens, self::customId($verification, $index));
                AiVerificationPart::where('verification_id', $verification->id)->where('number', $index)->update(['status' => 'enviada', 'batch_id' => $batch, 'submitted_at' => now()]);

                return;
            }
            $result = $this->client->complete($provider, $template, $input, $tokens, $rules->large ? 300 : 180);
            $rows = $this->applyPart($verification, $provider, $template, $input, $result, $requirements, $screens, $index);
            $this->secondOpinion($verification, $input, $rows, "Parte {$index}");
        } catch (ProjectCapReached $e) {
            app(RunControl::class)->unclaim($verification, $index);
            $this->stopForCap($verification, $e->getMessage());

            return;
        } catch (Throwable $e) {
            $this->closePart($verification, $index, false);
            $this->partError($verification, "Parte {$index}: ".Str::limit(self::safeMessage($e) ?? 'no se pudo revisar.', 300));
        }
        $this->partDone($verification);
    }

    /**
     * Guarda lo que respondió la IA para una parte: requisitos y observaciones por verificar.
     *
     * @param  array{text: string, input_tokens: int, output_tokens: int, ms: int, truncated?: bool}  $result
     * @return list<AiVerificationFinding>
     */
    private function applyPart(AiVerification $verification, AiProvider $provider, string $template, string $input, array $result, Collection $requirements, bool $screens, int $index, bool $economic = false): array
    {
        [$json, $text, $incomplete] = self::readPart($result);
        [$observations] = is_array($json) ? app(Supervisor::class)->validate($text) : [[]];
        $this->record($provider, $verification, $template, $input, $result, is_array($json) ? ($incomplete ? 'incompleta' : 'ok') : 'descartada', $economic);
        if (! is_array($json)) {
            throw new RuntimeException("La respuesta de la IA para la parte {$index} ".self::discardReason($result));
        }
        if ($incomplete) {
            $this->partError($verification, "Parte {$index}: la respuesta de la IA llegó incompleta; se guardaron las ".count($observations ?? []).' observaciones completas.');
        }
        if (! $screens) {
            $this->applyRequirements($verification, $requirements, (array) ($json['requirements'] ?? []));
        }
        $rows = [];
        foreach ($observations ?? [] as $o) {
            $o = array_map(fn ($v) => is_string($v) ? ResultParser::cleanAiOutput($v) : $v, $o);
            $finding = new AiVerificationFinding($o + ['verification_id' => $verification->id, 'part' => $index, 'status' => 'por_verificar']);
            $finding->org_id = $verification->org_id;
            $finding->save();
            $rows[] = $finding;
        }
        $this->closePart($verification, $index, ! $incomplete);

        return $rows;
    }

    /** D-GRA-5: la parte terminó. Si se leyó completa, sus archivos quedan como revisados en esa versión. */
    private function closePart(AiVerification $verification, int $index, bool $complete): void
    {
        $part = AiVerificationPart::where('verification_id', $verification->id)->where('number', $index)->first();
        if (! $part) {
            return;
        }
        $part->forceFill(['status' => $complete ? 'ok' : 'error'])->save();
        $asset = (int) ($verification->scope['asset_id'] ?? 0);
        if (! $complete || ! SecAsset::whereKey($asset)->where('kind', 'repo')->exists()) {
            return;
        }
        $files = collect($part->files)->filter(fn ($f) => ! empty($f['sha']));
        // Un archivo partido cuenta cuando todos sus trozos se revisaron (pueden ir en partes distintas).
        $done = $files->every(fn ($f) => $f['pieces'] <= 1) ? collect() : AiVerificationPart::where('verification_id', $verification->id)->where('status', 'ok')->get()
            ->flatMap(fn (AiVerificationPart $p) => $p->files)->filter(fn ($f) => $f['pieces'] > 1)->groupBy('path')->map(fn ($g) => $g->pluck('piece')->unique()->count());
        $focus = ReviewScope::from((array) $verification->scope)->focus;
        $rows = $files->filter(fn ($f) => $f['pieces'] <= 1 || ($done[$f['path']] ?? 0) >= $f['pieces'])->unique('path')->map(fn ($f) => [
            'org_id' => $verification->org_id, 'asset_id' => $asset, 'focus' => $focus,
            'path' => $f['path'], 'sha' => $f['sha'], 'verification_id' => $verification->id, 'reviewed_at' => now(),
        ])->values()->all();
        if ($rows !== []) {
            AiReviewedFile::upsert($rows, ['asset_id', 'focus', 'path'], ['sha', 'verification_id', 'reviewed_at']);
        }
    }

    // ———————————————————————————————————————————— D-GRA-3: modo económico

    private static function customId(AiVerification $verification, int $index): string
    {
        return "v{$verification->id}-p{$index}";
    }

    /** Barrido (cada 5 minutos): recoge las respuestas listas de los lotes y los borra del proveedor. */
    public function collectEconomic(): int
    {
        $collected = 0;
        $parts = AiVerificationPart::with('verification.project')->whereNotNull('batch_id')->where('batch_deleted', false)->orderBy('id')->limit(self::MAX_WHOLE_PARTS)->get();
        foreach ($parts as $part) {
            try {
                $collected += $this->collectPart($part) ? 1 : 0;
            } catch (Throwable $e) {
                // Un corte de red o una clave cambiada: se reintenta en el próximo barrido, hasta ECONOMIC_HOURS.
                if ($part->submitted_at?->lt(now()->subHours(self::ECONOMIC_HOURS))) {
                    $this->giveUp($part, self::safeMessage($e) ?? 'no se pudo recoger la respuesta.');
                }
            }
        }

        return $collected;
    }

    private function collectPart(AiVerificationPart $part): bool
    {
        $run = $part->verification;
        $provider = $this->mainProvider($run);
        $batch = (string) $part->batch_id;
        if (! EconomicBatches::supports($provider)) {
            // Cambiaron de proveedor mientras se esperaba: la clave del nuevo nunca se manda a Anthropic.
            throw new RuntimeException('la IA principal ya no es de Anthropic y no se pudo recoger la respuesta.');
        }
        if ($part->status !== 'enviada') {
            $part->forceFill(['batch_deleted' => $this->batches->delete($provider, $batch)])->save();

            return false;
        }
        // D-TAR: detenida, se pide cancelar lo que falte; lo que el proveedor ya respondió se cobra, así que se guarda. En
        // pausa se espera lo que ya se pidió.
        $wanted = in_array($run->status, ['en_cola', 'corriendo', 'en_tope', 'pausado'], true);
        $result = $this->batches->collect($provider, $batch, self::customId($run, $part->number));
        if ($result === null) {
            if (! $wanted) {
                $this->batches->cancel($provider, $batch);
            } elseif ($part->submitted_at?->lt(now()->subHours(self::ECONOMIC_HOURS))) {
                $this->giveUp($part, 'el proveedor no respondió a tiempo.');
            }

            return false;
        }
        // Solo un proceso cierra la parte, aunque dos barridos la vean lista a la vez.
        if (AiVerificationPart::whereKey($part->id)->where('status', 'enviada')->update(['status' => 'recogida']) === 0) {
            return false;
        }
        $screens = ($run->scope['focus'] ?? null) === 'pantallas';
        $template = (string) file_get_contents(resource_path($screens ? 'prompts/revision_pantallas_v1.md' : 'prompts/revision_completa_v1.md'));
        $input = "Parte {$part->number} (modo económico; el código no se guarda): ".collect($part->files)->pluck('path')->implode(', ');
        try {
            if ($result['error'] !== null) {
                if ($result['input_tokens'] > 0) {
                    $this->record($provider, $run, $template, $input, $result, 'descartada', true);
                }
                throw new RuntimeException($result['error']);
            }
            $this->applyPart($run, $provider, $template, $input, $result, $screens ? collect() : $this->requirements($run->project), $screens, $part->number, true);
        } catch (Throwable $e) {
            $this->closePart($run, $part->number, false);
            if ($wanted) {
                $this->partError($run, "Parte {$part->number}: ".Str::limit(self::safeMessage($e) ?? 'no se pudo revisar.', 300));
            }
        }
        // Una parte cancelada al detener no cuenta como revisada.
        if ($wanted || $part->refresh()->status === 'ok') {
            $this->partDone($run);
        }
        if (! $run->fresh()->isOpen()) {
            $this->recount($run->fresh());
        }
        $part->refresh()->forceFill(['batch_deleted' => $this->batches->delete($provider, $batch)])->save();

        return true;
    }

    private function giveUp(AiVerificationPart $part, string $why): void
    {
        $waiting = AiVerificationPart::whereKey($part->id)->where('status', 'enviada')->update(['status' => 'error']);
        AiVerificationPart::whereKey($part->id)->update(['batch_deleted' => true]);
        if ($waiting) {
            $this->partError($part->verification, "Parte {$part->number}: ".Str::limit($why, 300));
            $this->partDone($part->verification);
        }
    }

    // ———————————————————————————————————————————— S38-2: hallazgos reales

    /** @param  list<int>  $findingIds */
    public function reviewFindings(AiVerification $verification, int $index, array $findingIds): void
    {
        if ($verification->status !== 'corriendo' || ! app(RunControl::class)->claim($verification, $index)) {
            return;
        }
        try {
            $provider = $this->mainProvider($verification);
            $this->budget->assertAvailable($verification->project_id);
            $this->assertWithinEstimate($verification);
            $findings = Finding::where('project_id', $verification->project_id)->whereIn('id', $findingIds)->orderBy('id')->get()->keyBy('id');
            if ($findings->isEmpty()) {
                throw new RuntimeException('Esos hallazgos ya no existen.');
            }
            $template = (string) file_get_contents(resource_path('prompts/revision_hallazgos_v2.md'));
            $input = $this->findingsInput($findings, app(FindingContext::class)->for($findings));
            if (CrossReview::mode($verification->scope['mode'] ?? null) === 'paralelo') {
                $this->parallelFindings($verification, $provider, $template, $input, $findings, $index);
                $this->closePart($verification, $index, true);
                $this->partDone($verification);

                return;
            }
            $result = $this->client->complete($provider, $template, $input, self::FINDINGS_OUTPUT_TOKENS);
            $parsed = $this->parseFindings($result['text'], $findings);
            $this->record($provider, $verification, $template, $input, $result, $parsed === null ? 'descartada' : 'ok');
            if ($parsed === null) {
                throw new RuntimeException("La respuesta de la IA para el grupo {$index} no tenía el formato pedido: se descartó.");
            }
            if (($missing = $findings->count() - count($parsed)) > 0) {
                $this->partError($verification, "Grupo {$index}: la IA no opinó sobre ".($missing === 1 ? '1 hallazgo: entra' : "{$missing} hallazgos: entran").' en la próxima corrida.');
            }
            $rows = [];
            foreach ($parsed as $o) {
                $row = new AiVerificationFinding($o + ['verification_id' => $verification->id, 'part' => $index, 'status' => 'por_verificar']);
                $row->org_id = $verification->org_id;
                $row->save();
                $rows[] = $row;
            }
            $this->secondOpinion($verification, $input, $rows, "Grupo {$index}");
            $this->closePart($verification, $index, true);
        } catch (ProjectCapReached $e) {
            app(RunControl::class)->unclaim($verification, $index);
            $this->stopForCap($verification, $e->getMessage());

            return;
        } catch (Throwable $e) {
            $this->closePart($verification, $index, false);
            $this->partError($verification, "Grupo {$index}: ".Str::limit(self::safeMessage($e) ?? 'no se pudo revisar.', 300));
        }
        $this->partDone($verification);
    }

    /**
     * @param  Collection<int, Finding>  $findings
     * @param  array<int, string>  $context  lo que agrega FindingContext, ya limpio
     */
    public function findingsInput(Collection $findings, array $context = []): string
    {
        $parts = ['Hallazgos de los escaneos del proyecto:'];
        foreach ($findings as $f) {
            $parts[] = "\n--- Hallazgo {$f->id} · {$f->severity} · motor {$f->engine}".($f->rule_id ? ' · regla '.self::clean((string) $f->rule_id) : '').($f->cwe ? " · {$f->cwe}" : '');
            $parts[] = 'Título: '.self::clean((string) $f->title);
            $parts[] = 'Lugar: '.self::clean((string) ($f->file ?: $f->location ?: $f->package ?: '(sin archivo)')).($f->line ? ":{$f->line}" : '');
            if ($f->description) {
                $parts[] = 'Descripción: '.self::clean(Str::limit((string) $f->description, 1500, '…'));
            }
            $parts[] = "Fragmento:\n".($f->snippet ? self::clean(Str::limit((string) $f->snippet, self::SNIPPET_CHARS, '…')) : ($f->package ? '(es de una librería: no hay fragmento)' : '(el escaneo no guardó fragmento)'));
            if (isset($context[$f->id])) {
                $parts[] = $context[$f->id];
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Solo opiniones sobre los hallazgos que se mandaron (por su número); lo demás se descarta.
     *
     * @param  Collection<int, Finding>  $findings
     * @return list<array<string, mixed>>|null
     */
    public function parseFindings(string $text, Collection $findings): ?array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        // Si la respuesta llegó cortada, se rescatan las opiniones completas.
        $json = is_array($json) ? $json : self::repairTruncated($text, ['findings']);
        if (! is_array($json) || ! isset($json['findings']) || ! is_array($json['findings'])) {
            return null;
        }
        $out = [];
        foreach ($json['findings'] as $o) {
            $finding = is_array($o) && is_numeric($o['id'] ?? null) ? ($findings[(int) $o['id']] ?? null) : null;
            if (! $finding || isset($out[$finding->id]) || ! in_array($o['verdict'] ?? null, ['real', 'falso_positivo', 'dudoso'], true) || trim((string) ($o['evidence'] ?? '')) === '') {
                continue;
            }
            $out[$finding->id] = [
                'finding_id' => $finding->id, 'finding_sha' => self::findingSha($finding), 'ai_verdict' => $o['verdict'], 'kind' => 'hallazgo',
                'severity' => in_array($o['severity'] ?? null, ['critica', 'alta', 'media', 'baja'], true) ? $o['severity'] : $finding->severity,
                'certainty' => in_array($o['certainty'] ?? null, ['alta', 'media', 'baja'], true) ? $o['certainty'] : 'media',
                'requirement' => Str::limit((string) $finding->title, 490, ''), 'file' => Str::limit((string) $finding->file, 490, '') ?: null, 'line' => $finding->line,
                'evidence' => ResultParser::cleanAiOutput(Str::limit((string) $o['evidence'], 5000, '…')),
                'reproduction' => ResultParser::cleanAiOutput(Str::limit((string) ($o['fix'] ?? ''), 3000, '…')) ?: null,
                'suggested_test' => ResultParser::cleanAiOutput(Str::limit((string) ($o['suggested_test'] ?? ''), 3000, '…')) ?: null,
            ];
        }

        return array_values($out);
    }

    // ———————————————————————————————————————————— S39: IA revisoras y consenso por mayoría

    /**
     * Cada IA revisora elegida recibe el mismo material y las observaciones de la IA principal, y dice de cada una
     * «confirma», «rechaza» o «no se puede saber». Consenso: si confirman más de la mitad de las revisoras → confirmada;
     * si rechazan más de la mitad → rechazada; si ninguna respondió → sin_revisar; si no → empate. Si una revisora
     * falla, se anota en la corrida y las demás siguen.
     *
     * @param  list<AiVerificationFinding>  $rows
     */
    private function secondOpinion(AiVerification $verification, string $input, array $rows, string $where): void
    {
        $reviewers = $this->scopeReviewers($verification);
        if ($reviewers->isEmpty() || $rows === []) {
            return;
        }
        $lines = array_map(fn (AiVerificationFinding $r) => CrossReview::line($r->only(['finding_id', 'severity', 'file', 'line', 'ai_verdict']), (string) $r->evidence), $rows);
        $ids = array_map(fn (AiVerificationFinding $r) => $r->finding_id, $rows);
        $opinions = array_fill(0, count($rows), []);
        $cross = app(CrossReview::class);

        foreach (CrossReview::participants($this->mainProvider($verification), $reviewers) as $p) {
            if (! $p['reviewer']) {
                continue;
            }
            try {
                CrossReview::assertReady($p);
                $this->budget->assertAvailable($verification->project_id);
                $this->assertWithinEstimate($verification);
                $answer = $cross->ask($p['provider'], $input, $lines, $ids);
                $this->record($p['provider'], $verification, $answer['template'], $answer['input'], $answer['result'], $answer['valid'] ? 'ok' : 'descartada');
                if (! $answer['valid']) {
                    throw new RuntimeException('la respuesta no tenía el formato pedido.');
                }
                foreach ($answer['votes'] as $n => $vote) {
                    $opinions[$n][$p['key']] = $p['label'] + $vote;
                }
            } catch (Throwable $e) {
                $this->partError($verification, "{$where} (otra IA «".Str::limit($p['label']['name'], 60).'»): '.Str::limit(self::safeMessage($e) ?? 'no respondió.', 300));
            }
        }

        $total = $reviewers->count();
        foreach ($rows as $i => $row) {
            $list = array_values($opinions[$i]);
            $votes = ['confirma' => 0, 'rechaza' => 0, 'no_se_puede' => 0];
            foreach ($list as $o) {
                $votes[$o['verdict']]++;
            }
            $row->forceFill(['second_opinion' => $list, 'consensus' => self::consensus($votes, $total)])->save();
        }
    }

    /**
     * S42-2 · Una parte del código en paralelo: cada IA la revisa por su cuenta, se juntan las observaciones repetidas
     * y cada IA vota las que encontraron las otras.
     */
    private function parallelPart(AiVerification $verification, AiProvider $provider, string $template, string $input, Collection $requirements, bool $screens, string $where, int $index, int $tokens): bool
    {
        $participants = CrossReview::participants($provider, $this->scopeReviewers($verification));
        $found = [];
        $complete = true;
        foreach ($participants as $p) {
            try {
                CrossReview::assertReady($p);
                $this->budget->assertAvailable($verification->project_id);
                $this->assertWithinEstimate($verification);
                $result = $this->client->complete($p['provider'], $template, $input, $tokens, $tokens > self::PART_OUTPUT_TOKENS ? 300 : 180);
                [$json, $text, $incomplete] = self::readPart($result);
                [$observations] = is_array($json) ? app(Supervisor::class)->validate($text) : [[]];
                $this->record($p['provider'], $verification, $template, $input, $result, is_array($json) ? ($incomplete ? 'incompleta' : 'ok') : 'descartada');
                if (! is_array($json)) {
                    throw new RuntimeException('la respuesta '.self::discardReason($result));
                }
                if ($incomplete) {
                    $complete = false;
                    $this->partError($verification, "{$where} («".Str::limit($p['label']['name'], 60).'»): la respuesta llegó incompleta; se guardaron las '.count($observations ?? []).' observaciones completas.');
                }
                if (! $screens) {
                    $this->applyRequirements($verification, $requirements, (array) ($json['requirements'] ?? []));
                }
                $found[$p['key']] = array_map(fn (array $o) => array_map(fn ($v) => is_string($v) ? ResultParser::cleanAiOutput($v) : $v, $o), $observations ?? []);
            } catch (Throwable $e) {
                $complete = false;
                $this->partError($verification, "{$where} («".Str::limit($p['label']['name'], 60).'»): '.Str::limit(self::safeMessage($e) ?? 'no se pudo revisar.', 300));
            }
        }
        if ($found === []) {
            throw new RuntimeException('ninguna IA pudo revisar esta parte.');
        }
        $labels = collect($participants)->keyBy('key')->map(fn ($p) => $p['label']);
        $rows = [];
        $foundBy = [];
        foreach (CrossReview::merge($found) as $group) {
            $finding = new AiVerificationFinding($group['row'] + ['verification_id' => $verification->id, 'part' => $index, 'status' => 'por_verificar',
                'found_by' => array_map(fn ($k) => $labels[$k], $group['found_by'])]);
            $finding->org_id = $verification->org_id;
            $finding->save();
            $rows[] = $finding;
            $foundBy[] = $group['found_by'];
        }
        $this->crossVote($verification, $participants, array_keys($found), $input, $rows, $foundBy, $where);

        return $complete;
    }

    /**
     * Cada IA que pudo analizar vota lo que encontraron las otras. Quien lo encontró cuenta como «confirma».
     *
     * @param  list<string>  $active  las IA que respondieron el análisis (las que fallaron no votan ni cuentan)
     * @param  list<AiVerificationFinding>  $rows
     * @param  list<list<string>>  $foundBy
     */
    private function crossVote(AiVerification $verification, array $participants, array $active, string $input, array $rows, array $foundBy, string $where): void
    {
        $opinions = array_fill(0, count($rows), []);
        $cross = app(CrossReview::class);
        foreach ($participants as $p) {
            $mine = array_values(array_filter(array_keys($rows), fn ($i) => ! in_array($p['key'], $foundBy[$i], true)));
            if (! in_array($p['key'], $active, true) || $mine === []) {
                continue;
            }
            try {
                CrossReview::assertReady($p);
                $this->budget->assertAvailable($verification->project_id);
                $this->assertWithinEstimate($verification);
                $lines = array_map(fn ($i) => CrossReview::line($rows[$i]->only(['finding_id', 'severity', 'file', 'line', 'ai_verdict']), (string) $rows[$i]->evidence), $mine);
                $answer = $cross->ask($p['provider'], $input, $lines);
                $this->record($p['provider'], $verification, $answer['template'], $answer['input'], $answer['result'], $answer['valid'] ? 'ok' : 'descartada');
                if (! $answer['valid']) {
                    throw new RuntimeException('la respuesta no tenía el formato pedido.');
                }
                foreach ($answer['votes'] as $n => $vote) {
                    $opinions[$mine[$n]][$p['key']] = $p['label'] + $vote;
                }
            } catch (Throwable $e) {
                $this->partError($verification, "{$where} (votación de «".Str::limit($p['label']['name'], 60).'»): '.Str::limit(self::safeMessage($e) ?? 'no respondió.', 300));
            }
        }
        foreach ($rows as $i => $row) {
            $list = array_values($opinions[$i]);
            $votes = ['confirma' => count($foundBy[$i]), 'rechaza' => 0, 'no_se_puede' => 0];
            foreach ($list as $o) {
                $votes[$o['verdict']]++;
            }
            $row->forceFill(['second_opinion' => $list, 'consensus' => self::consensus($votes, count($active))])->save();
        }
    }

    /**
     * S42-2 · Hallazgos en paralelo: cada IA dice por su cuenta si cada hallazgo es real, sin ver lo que dijeron las otras.
     * El resultado es la mayoría; la explicación y la corrección son las de una IA que votó como la mayoría.
     *
     * @param  Collection<int, Finding>  $findings
     */
    private function parallelFindings(AiVerification $verification, AiProvider $provider, string $template, string $input, Collection $findings, int $index): void
    {
        $participants = CrossReview::participants($provider, $this->scopeReviewers($verification));
        $answers = [];
        foreach ($participants as $p) {
            try {
                CrossReview::assertReady($p);
                $this->budget->assertAvailable($verification->project_id);
                $this->assertWithinEstimate($verification);
                $result = $this->client->complete($p['provider'], $template, $input, self::FINDINGS_OUTPUT_TOKENS);
                $parsed = $this->parseFindings($result['text'], $findings);
                $this->record($p['provider'], $verification, $template, $input, $result, $parsed === null ? 'descartada' : 'ok');
                if ($parsed === null) {
                    throw new RuntimeException('la respuesta no tenía el formato pedido: se descartó.');
                }
                $answers[$p['key']] = ['label' => $p['label'], 'rows' => collect($parsed)->keyBy('finding_id')->all()];
            } catch (Throwable $e) {
                $this->partError($verification, "Grupo {$index} («".Str::limit($p['label']['name'], 60).'»): '.Str::limit(self::safeMessage($e) ?? 'no se pudo revisar.', 300));
            }
        }
        if ($answers === []) {
            throw new RuntimeException('ninguna IA pudo revisar este grupo.');
        }
        $asVote = ['real' => 'confirma', 'falso_positivo' => 'rechaza', 'dudoso' => 'no_se_puede'];
        foreach ($findings as $finding) {
            $said = array_filter(array_map(fn ($a) => isset($a['rows'][$finding->id]) ? $a['label'] + ['row' => $a['rows'][$finding->id]] : null, $answers));
            if ($said === []) {
                continue;
            }
            $votes = ['confirma' => 0, 'rechaza' => 0, 'no_se_puede' => 0];
            $opinions = [];
            foreach ($said as $o) {
                $verdict = $asVote[$o['row']['ai_verdict']];
                $votes[$verdict]++;
                $opinions[] = ['id' => $o['id'], 'name' => $o['name'], 'provider' => $o['provider'], 'model' => $o['model'], 'verdict' => $verdict, 'opinion' => $o['row']['ai_verdict'], 'evidence' => $o['row']['evidence']];
            }
            $consensus = self::consensus($votes, count($answers));
            $majority = ['confirmada' => 'real', 'rechazada' => 'falso_positivo'][$consensus] ?? 'dudoso';
            $base = collect($said)->first(fn ($o) => $o['row']['ai_verdict'] === $majority) ?? reset($said);
            $row = new AiVerificationFinding(['ai_verdict' => $majority] + $base['row'] + ['verification_id' => $verification->id, 'part' => $index, 'status' => 'por_verificar',
                'second_opinion' => $opinions, 'consensus' => $consensus]);
            $row->org_id = $verification->org_id;
            $row->save();
        }
    }

    /** @return Collection<int, AiReviewer> las otras IA elegidas para la corrida (de la organización). */
    /**
     * S47 (IAJ-01): la IA que hace el trabajo principal de la corrida. Si la del supervisor es del mismo proveedor que la del
     * programador, la corrida guardó qué «otra IA» independiente la reemplaza.
     */
    public function mainProvider(AiVerification $verification): AiProvider
    {
        $id = (int) ($verification->scope['main_reviewer_id'] ?? 0);
        if ($id === 0) {
            return Supervisor::provider('supervisor');
        }
        $reviewer = AiReviewer::find($id);
        if (! $reviewer?->ready()) {
            throw new RuntimeException('La otra IA que hacía el trabajo principal (por ser independiente) se apagó o perdió su clave: revisa Configuración › IA › Otras IA.');
        }

        return $reviewer->asProvider();
    }

    public function scopeReviewers(AiVerification $verification): Collection
    {
        $ids = array_map('intval', (array) ($verification->scope['reviewers'] ?? []));

        return $ids === [] ? collect() : AiReviewer::whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * S42 · Tokens y costo estimados por IA. Revisión: la principal analiza y cada otra IA revisa con el mismo material.
     * En paralelo: cada IA analiza y además vota lo que encontraron las demás.
     *
     * @param  Collection<int, AiReviewer>  $reviewers
     * @return array{tokens: int, mode: string, by_ai: list<array<string, mixed>>}
     */
    public function spread(Collection $reviewers, string $mode, int $in, int $out, int $parts, ?AiProvider $main = null, float $discount = 1.0): array
    {
        $main ??= AiProvider::where('usage', 'supervisor')->first();
        $people = [['name' => 'IA principal', 'provider' => $main?->provider, 'model' => $main?->model,
            'price' => $main ? Providers::price((string) $main->provider, $main->model, $main->price_in, $main->price_out) : null]];
        foreach ($reviewers as $r) {
            $people[] = ['name' => (string) $r->name, 'provider' => $r->provider, 'model' => $r->model, 'price' => Providers::price((string) $r->provider, $r->model, $r->price_in, $r->price_out)];
        }
        $n = count($people);
        $parallel = $mode === 'paralelo' && $n > 1;
        $rows = [];
        foreach ($people as $p) {
            [$pin, $pout] = $parallel ? [2 * $in + ($n - 1) * $out, $out + $parts * 800] : [$in, $out];
            $rows[] = ['name' => $p['name'], 'provider' => $p['provider'], 'model' => $p['model'], 'input_tokens' => $pin, 'output_tokens' => $pout, 'tokens' => $pin + $pout,
                'price_in' => $p['price'][0] ?? null, 'price_out' => $p['price'][1] ?? null,
                'usd' => $p['price'] ? round($discount * ($pin * $p['price'][0] + $pout * $p['price'][1]) / 1_000_000, 2) : null];
        }

        return ['tokens' => array_sum(array_column($rows, 'tokens')), 'mode' => $parallel ? 'paralelo' : 'revision', 'by_ai' => $rows];
    }

    /** @param  array{confirma: int, rechaza: int, no_se_puede: int}  $votes */
    public static function consensus(array $votes, int $reviewers): string
    {
        return CrossReview::consensus($votes, $reviewers);
    }

    /** El runner terminó de entregar las partes (o el escaneo terminó sin entregarlas). */
    public function runnerFinished(AiVerification $verification, ?string $commit, int $parts): void
    {
        DB::transaction(function () use ($verification, $commit, $parts): void {
            $run = AiVerification::whereKey($verification->id)->lockForUpdate()->firstOrFail();
            $received = count((array) ($run->parts_received ?? []));
            $base = RunControl::base($run);
            // Una corrida reanudada a la que ya no le faltaba nada también termina.
            $run->forceFill(['commit_sha' => $commit, 'runner_done' => true, 'parts_total' => $base + $received, 'status' => $base > 0 ? 'corriendo' : $run->status])->save();
            if ($base + $received === 0) {
                $run->forceFill(['status' => 'fallo', 'finished_at' => now(), 'error' => 'El runner no encontró archivos de código para revisar.'])->save();
            } elseif ($parts !== $received) {
                $run->forceFill(['error' => "El runner dijo {$parts} partes y se recibieron {$received}: se revisa lo recibido."])->save();
            }
        });
        $this->maybeFinish($verification->fresh());
    }

    /** Un trabajo del runner terminó mal o venció: la verificación no queda abierta para siempre. */
    public function failForJob(ScanJob $job, string $reason): void
    {
        $run = AiVerification::where('scan_job_id', $job->id)->whereIn('status', ['en_cola', 'corriendo'])->first();
        if (! $run) {
            return;
        }
        if ($run->kind === 'kit') {
            // S47: lo ya entregado se sigue revisando; las historias sin evidencia quedan así y la corrida dice por qué.
            $run->forceFill(['error' => Str::limit($reason, 490)])->save();
            app(KitProgress::class)->runnerFinished($run, null);

            return;
        }
        if (($received = count((array) ($run->parts_received ?? []))) + RunControl::base($run) > 0) {
            // Lo ya entregado se sigue revisando; la revisión termina con lo que llegó.
            $run->forceFill(['status' => 'corriendo', 'runner_done' => true, 'parts_total' => RunControl::base($run) + $received, 'error' => Str::limit($reason, 490)])->save();
            $this->maybeFinish($run->fresh());

            return;
        }
        $run->forceFill(['status' => 'fallo', 'error' => Str::limit($reason, 490), 'finished_at' => now()])->save();
    }

    /** Barrido: corridas sin avance por más de 2 horas, o en cola sin runner por más de 24 horas, se cierran como fallo. */
    public static function sweep(): int
    {
        $stale = AiVerification::where(fn ($q) => $q->where('status', 'corriendo')->where('updated_at', '<', now()->subHours(2))
            // D-GRA-3: una corrida económica puede pasar horas esperando al proveedor.
            ->whereNotIn('id', AiVerificationPart::where('status', 'enviada')->select('verification_id')))
            ->orWhere(fn ($q) => $q->where('status', 'en_cola')->where('updated_at', '<', now()->subDay()))->get();
        foreach ($stale as $run) {
            $run->forceFill(['status' => 'fallo', 'finished_at' => now(), 'error' => $run->status === 'en_cola' ? 'Ningún runner de código '.self::RUNNER_VERSION.' la tomó en 24 horas.' : 'Se detuvo sin avance por más de 2 horas: lo revisado se conserva.'])->save();
            app(RunControl::class)->purge($run->id);
            if ($run->scan_job_id && ($job = ScanJob::find($run->scan_job_id)) && in_array($job->status, ['en_cola', 'corriendo'], true)) {
                $job->forceFill(['status' => 'cancelado', 'error' => 'La verificación se cerró por falta de avance.', 'finished_at' => now()])->save();
            }
        }

        return $stale->count();
    }

    /** Un trabajo de la cola murió sin terminar (tiempo máximo o error grave): cuenta como parte hecha con error. */
    public function jobFailed(int $verificationId, string $what, ?int $part = null): void
    {
        $run = AiVerification::find($verificationId);
        if ($run && $part !== null) {
            $this->closePart($run, $part, false);
        }
        if ($run && $run->status === 'corriendo') {
            $this->partError($run, $what);
            $this->partDone($run);
        }
    }

    /** Una parte que esperaba turno desapareció de la cola: no se puede revisar. */
    public function partLost(AiVerification $run, int $part): void
    {
        $this->closePart($run, $part, false);
        $this->partError($run, "Parte {$part}: se perdió mientras esperaba su turno.");
        $this->partDone($run);
    }

    // ———————————————————————————————————————————— cierre

    public function partDone(AiVerification $verification): void
    {
        AiVerification::whereKey($verification->id)->increment('parts_done');
        $this->maybeFinish($verification->fresh());
    }

    /**
     * S48 (IAJ-03, RN-235): el proyecto llegó a su tope propio. La corrida queda «Detenida por tope» con lo que alcanzó a
     * revisar; lo pendiente no se marca como error. Si había un runner trabajando, se le pide que pare.
     */
    public function stopForCap(AiVerification $verification, string $message): void
    {
        $updated = AiVerification::whereKey($verification->id)->where('status', 'corriendo')->update(['status' => 'en_tope', 'error' => Str::limit($message, 490)]);
        if ($updated && $verification->scan_job_id && ($job = ScanJob::find($verification->scan_job_id)) && in_array($job->status, ['en_cola', 'corriendo'], true)) {
            $job->status === 'en_cola'
                ? $job->forceFill(['status' => 'cancelado', 'error' => 'Detenido por el tope de IA del proyecto.', 'finished_at' => now()])->save()
                : $job->forceFill(['stop_requested_at' => now()])->save();
        }
        if ($updated) {
            Activities::log($verification->project, null, 'ai.verification', self::label($verification->kind, (array) $verification->scope).': detenida por el tope de IA del proyecto');
        }
    }

    /**
     * S48 (IAJ-03) y D-TAR: reanuda una corrida en pausa o detenida por tope, si hay tope disponible. Sigue solo con lo que
     * faltaba: por incidencia, por historia, por grupo de hallazgos o por parte del código (RunControl::resumeParts).
     */
    public function resume(AiVerification $run, User $user): void
    {
        if (! in_array($run->status, RunControl::RESUMABLE, true)) {
            throw new RuntimeException('Solo se reanuda un análisis en pausa o detenido por el tope de IA.');
        }
        $this->budget->assertAvailable($run->project_id);
        DB::transaction(function () use ($run, $user): void {
            Project::whereKey($run->project_id)->lockForUpdate()->first(); // como al iniciar: no quedan dos corridas a la vez
            $locked = AiVerification::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, RunControl::RESUMABLE, true)) {
                return;
            }
            if (AiVerification::where('project_id', $run->project_id)->where('kind', $run->kind)->whereKeyNot($run->id)->whereIn('status', ['en_cola', 'corriendo'])->exists()) {
                throw new RuntimeException('Ya hay otro análisis de este tipo en curso en el proyecto: espera a que termine o detenlo.');
            }
            if (in_array($run->kind, ['completa', 'hallazgos'], true)) {
                app(RunControl::class)->resumeParts($locked, $user);
                Activities::log($locked->project, null, 'ai.verification', self::label($locked->kind, (array) $locked->scope).": reanudada por {$user->name}");

                return;
            }
            $pending = AiVerificationItem::where('verification_id', $run->id)->where('verdict', 'pendiente')->get();
            $locked->forceFill(['status' => 'corriendo', 'error' => null])->save();
            if ($run->kind === 'kit') {
                app(KitProgress::class)->resume($locked, $pending, $user);
            } else {
                foreach ($pending as $item) {
                    VerifyIssueProgress::dispatch($locked->org_id, $item->id)->onConnection(self::connection())->onQueue('ia')->afterCommit();
                }
            }
            Activities::log($locked->project, null, 'ai.verification', self::label($locked->kind, (array) $locked->scope).": reanudada por {$user->name} ({$pending->count()} pendientes)");
        });
        $this->finishIfDone(AiVerification::findOrFail($run->id));
    }

    /** S47: revisa si la corrida ya terminó (por ejemplo, cuando el runner avisa que no entrega más). */
    public function finishIfDone(AiVerification $verification): void
    {
        $this->maybeFinish($verification->fresh());
    }

    private function maybeFinish(AiVerification $verification): void
    {
        if ($verification->status !== 'corriendo' || $verification->parts_done < $verification->parts_total) {
            return;
        }
        if (($verification->kind === 'completa' || ($verification->kind === 'kit' && ($verification->scope['evidence'] ?? null) === 'runner')) && ! $verification->runner_done) {
            return;
        }
        if ($verification->kind === 'completa') {
            AiVerificationItem::where('verification_id', $verification->id)->where('verdict', 'pendiente')->update(['verdict' => 'no_encontrado']);
        }
        $verification->forceFill(['status' => 'terminado', 'finished_at' => now()])->save();
        $this->summarize($verification);
    }

    public function summarize(AiVerification $verification): void
    {
        $counts = $this->recount($verification);
        if ($verification->project) {
            Activities::log($verification->project, null, 'ai.verification', self::label($verification->kind, (array) $verification->scope).': terminado'.($verification->kind === 'hallazgos' ? '' : ' · '.(collect($counts)->map(fn ($n, $v) => "{$n} {$v}")->implode(', ') ?: 'sin resultados')));
        }
    }

    /**
     * Cuenta lo que hay hasta ahora (también al pausar o detener).
     *
     * @return array<string, int> veredictos
     */
    public function recount(AiVerification $verification): array
    {
        $counts = AiVerificationItem::where('verification_id', $verification->id)->selectRaw('verdict, count(*) as n')->groupBy('verdict')->pluck('n', 'verdict')->map(fn ($n) => (int) $n)->all();
        $findings = AiVerificationFinding::where('verification_id', $verification->id)->selectRaw('severity, count(*) as n')->groupBy('severity')->pluck('n', 'severity')->map(fn ($n) => (int) $n)->all();
        $opinions = AiVerificationFinding::where('verification_id', $verification->id)->whereNotNull('ai_verdict')->selectRaw('ai_verdict, count(*) as n')->groupBy('ai_verdict')->pluck('n', 'ai_verdict')->map(fn ($n) => (int) $n)->all();
        $consensus = AiVerificationFinding::where('verification_id', $verification->id)->whereNotNull('consensus')->selectRaw('consensus, count(*) as n')->groupBy('consensus')->pluck('n', 'consensus')->map(fn ($n) => (int) $n)->all();
        // «Confirmada» quiere decir que la segunda IA está de acuerdo con la primera: se cuenta también por opinión (real o falso positivo).
        $agreed = AiVerificationFinding::where('verification_id', $verification->id)->where('consensus', 'confirmada')->whereNotNull('ai_verdict')->selectRaw('ai_verdict, count(*) as n')->groupBy('ai_verdict')->pluck('n', 'ai_verdict')->map(fn ($n) => (int) $n)->all();
        $fresh = AiVerification::whereKey($verification->id)->value('summary');
        $fresh = is_array($fresh) ? $fresh : (array) json_decode((string) $fresh, true);
        $verification->forceFill(['summary' => ['verdicts' => $counts, 'findings' => $findings, 'opinions' => $opinions, 'consensus' => $consensus, 'agreed' => $agreed] + $fresh])->save();

        return $counts;
    }

    // ———————————————————————————————————————————— apoyo

    /** Mensaje para mostrar: el de nuestras excepciones, nunca el de un error de base (lleva el SQL). */
    public static function safeMessage(Throwable $e): ?string
    {
        if ($e instanceof QueryException || $e instanceof \PDOException) {
            report($e);

            return null;
        }

        return $e instanceof RuntimeException ? $e->getMessage() : null;
    }

    /** Conexión para despachar: la propia «ia», salvo cuando la cola general es síncrona (pruebas). */
    public static function connection(): string
    {
        return config('queue.default') === 'sync' ? 'sync' : self::QUEUE;
    }

    public function assertWithinEstimate(AiVerification $verification): void
    {
        $used = (int) AiVerification::whereKey($verification->id)->value('tokens_used');
        if ($verification->estimate_tokens > 0 && $used > $verification->estimate_tokens * self::MAX_OVERSPEND) {
            throw new RuntimeException('Se gastó más de 1,5 veces lo estimado: no se hacen más consultas en esta corrida.');
        }
    }

    private function partError(AiVerification $verification, string $message): void
    {
        DB::transaction(function () use ($verification, $message): void {
            $run = AiVerification::whereKey($verification->id)->lockForUpdate()->first();
            if ($run) {
                $summary = (array) $run->summary;
                $summary['part_errors'] = array_slice([...((array) ($summary['part_errors'] ?? [])), $message], -20);
                $run->forceFill(['summary' => $summary])->save();
            }
        });
    }

    /** @return Collection<int, Issue> */
    private function progressIssues(Project $project, array $scope): Collection
    {
        return Issue::where('project_id', $project->id)
            ->whereHas('status', fn ($q) => $q->where('category', 'terminado'))
            ->when(! empty($scope['sprint_id']), fn ($q) => $q->where('sprint_id', (int) $scope['sprint_id']))
            ->when(empty($scope['sprint_id']) && ! empty($scope['version_id']), fn ($q) => $q->where('version_id', (int) $scope['version_id']))
            ->orderBy('number')->limit(self::MAX_ISSUES)->get();
    }

    /** @return Collection<int, Issue> requisitos del proyecto (incidencias de tipo «requisito») con sus criterios */
    private function requirements(Project $project): Collection
    {
        return Issue::with('criteria')->where('project_id', $project->id)->whereHas('type', fn ($q) => $q->where('key', 'requisito'))
            ->orderBy('number')->limit(self::MAX_REQUIREMENTS)->get();
    }

    /** Lo único que sale hacia el proveedor en A: los requisitos y los archivos de la parte, limpios. */
    public function partInput(Collection $requirements, array $files, int $index, int $total, ?string $note = null, ?int $observations = null): string
    {
        $parts = ["Parte {$index} de {$total} del código."];
        if ($note) {
            $parts[] = "\nEnfoque pedido por el equipo (pon atención especial a esto; no cambia el formato de la respuesta): ".self::clean($note);
        }
        if ($observations) {
            $parts[] = "\nEsta parte es grande: revisa todos los archivos con el mismo cuidado; aquí puedes dar hasta {$observations} observaciones.";
        }
        $parts[] = "\nRequisitos del proyecto:";
        foreach ($requirements as $r) {
            $parts[] = "- {$r->project->key}-{$r->number}: ".self::clean((string) $r->title);
            foreach ($r->criteria as $c) {
                $parts[] = '    · '.self::clean((string) $c->text);
            }
        }
        if ($requirements->isEmpty()) {
            $parts[] = '(el proyecto no tiene incidencias de tipo «requisito»: revisa solo calidad y seguridad)';
        }
        $parts[] = "\nArchivos de esta parte:";
        foreach ($files as $f) {
            $parts[] = "\n--- ".self::clean($f['path'])."\n{$f['content']}";
        }

        return implode("\n", $parts);
    }

    /** Un requisito queda con su mejor estado entre todas las partes: cubierto > parcial > (ninguna parte lo tocó) no encontrado. */
    private function applyRequirements(AiVerification $verification, Collection $requirements, array $reported): void
    {
        $byKey = $requirements->keyBy(fn (Issue $r) => strtoupper($r->project->key.'-'.$r->number));
        foreach (array_slice($reported, 0, self::MAX_REQUIREMENTS) as $row) {
            $issue = is_array($row) ? ($byKey[strtoupper(trim((string) ($row['key'] ?? '')))] ?? null) : null;
            if (! $issue || ! in_array($row['status'] ?? null, ['cubierto', 'parcial'], true)) {
                continue;
            }
            $item = AiVerificationItem::firstOrNew(['verification_id' => $verification->id, 'issue_id' => $issue->id]);
            $item->org_id = $verification->org_id;
            $rank = ['pendiente' => 0, 'no_encontrado' => 0, 'parcial' => 1, 'cubierto' => 2];
            if (($rank[$row['status']] ?? 0) >= ($rank[$item->verdict ?? 'pendiente'] ?? 0)) {
                $item->verdict = $row['status'];
            }
            $evidence = (array) ($item->criteria ?? []);
            $evidence[] = ['status' => $row['status'], 'evidence' => ResultParser::cleanAiOutput(Str::limit((string) ($row['evidence'] ?? ''), 1500, '…')), 'file' => Str::limit((string) ($row['file'] ?? ''), 490, '') ?: null];
            $item->criteria = array_slice($evidence, -10);
            $item->save();
        }
        // Los requisitos que ninguna parte mencionó quedan «pendiente» hasta el final, y ahí pasan a «no encontrado».
        foreach ($requirements as $r) {
            $item = AiVerificationItem::firstOrNew(['verification_id' => $verification->id, 'issue_id' => $r->id]);
            if (! $item->exists) {
                $item->org_id = $verification->org_id;
                $item->verdict = 'pendiente';
                $item->save();
            }
        }
    }

    public function record(AiProvider $provider, AiVerification $verification, string $template, string $input, array $result, string $status, bool $economic = false): void
    {
        $this->budget->record($provider, self::USAGE, ['economic' => $economic, 'project_id' => $verification->project_id, 'prompt_hash' => hash('sha256', $template), 'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'], 'status' => $status, 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 30_000, '')], 'user_id' => $verification->requested_by]);
        AiVerification::whereKey($verification->id)->increment('tokens_used', $result['input_tokens'] + $result['output_tokens']);
    }

    /** @param  array<string, mixed>  $estimate */
    public function withCost(array $estimate): array
    {
        $price = (float) ($this->settings->get('ai_budget')['usd_per_million'] ?? 0);
        $cap = $this->budget->cap();
        $byAi = $estimate['by_ai'] ?? [];
        $priced = $byAi !== [] && collect($byAi)->every(fn ($r) => $r['usd'] !== null);

        return $estimate + [
            'usd' => $priced ? round(array_sum(array_column($byAi, 'usd')), 2) : ($price > 0 ? round($estimate['tokens'] / 1_000_000 * $price, 2) : null),
            'month_used' => $this->budget->usedThisMonth(),
            'month_cap' => $cap,
        ];
    }

    /** @return list<array{path: string, size: int, sha?: string|null}> */
    private function assetFiles(Project $project, SecAsset $asset): array
    {
        if ($asset->kind === 'zip') {
            if (! $asset->file_path || ! Storage::disk('local')->exists($asset->file_path)) {
                throw new RuntimeException('Primero sube el ZIP del activo.');
            }
            $zip = new ZipArchive;
            if ($zip->open(Storage::disk('local')->path($asset->file_path)) !== true) {
                throw new RuntimeException('No se pudo leer el ZIP del activo.');
            }
            $files = [];
            for ($i = 0; $i < min($zip->numFiles, 20_000); $i++) {
                $stat = $zip->statIndex($i);
                if ($stat && ! str_ends_with((string) $stat['name'], '/')) {
                    $files[] = ['path' => (string) $stat['name'], 'size' => (int) $stat['size']];
                }
            }
            $zip->close();

            return $files;
        }
        $repo = Repository::where('project_id', $project->id)->first();
        if (! $repo || ! $repo->token_encrypted) {
            throw new RuntimeException('Conecta el repositorio de GitHub del proyecto (Código › Conexión) para estimar la revisión.');
        }
        try {
            $tree = (new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name))->tree($asset->branch ?: ($repo->default_branch ?: 'main'));
        } catch (Throwable) {
            throw new RuntimeException('No se pudo leer la lista de archivos del repositorio en GitHub.');
        }

        return $tree['files'];
    }

    /** ¿Este archivo entra en la revisión? Texto de código, fuera de lo excluido y de menos de 200 KB. */
    public static function reviewable(string $path, int $size): bool
    {
        return $size > 0 && $size <= self::MAX_FILE_BYTES && ! preg_match(self::SKIP, $path);
    }

    /**
     * Subcarpetas de cada carpeta que tiene más de una parte (hasta 4 niveles y 30 por carpeta, las más grandes primero):
     * así un repositorio con una carpeta enorme (por ejemplo apps con 79 partes) se puede revisar por tandas eligiendo
     * apps/web, apps/api… Los archivos sueltos dentro de la carpeta grande solo entran si se elige la carpeta entera.
     *
     * @param  list<array{path: string, size: int}>  $files
     * @return array<string, list<array{folder: string, parts: int}>>
     */
    public static function subfolders(array $files, int $maxDepth = 4, int $partChars = self::PART_CHARS): array
    {
        $sizes = [];
        foreach ($files as $f) {
            $dirs = explode('/', $f['path']);
            array_pop($dirs);
            for ($depth = 1; $depth <= min(count($dirs), $maxDepth); $depth++) {
                $dir = implode('/', array_slice($dirs, 0, $depth));
                $sizes[$dir] = ($sizes[$dir] ?? 0) + $f['size'];
            }
        }
        $parts = fn (int $size) => max(1, (int) ceil($size / $partChars));
        $children = [];
        foreach ($sizes as $dir => $size) {
            if (! str_contains($dir, '/')) {
                continue;
            }
            $parent = substr($dir, 0, (int) strrpos($dir, '/'));
            if ($parts($sizes[$parent]) > 1) {
                $children[$parent][$dir] = $size;
            }
        }
        $out = [];
        foreach ($children as $parent => $list) {
            arsort($list);
            $out[$parent] = collect($list)->take(30)->map(fn ($size, $dir) => ['folder' => (string) $dir, 'parts' => $parts($size)])->values()->all();
        }
        ksort($out);

        return $out;
    }

    /** @param  list<string>  $folders */
    public static function inFolders(string $path, array $folders): bool
    {
        if ($folders === []) {
            return true;
        }
        foreach ($folders as $folder) {
            if ($folder === '(raíz)' ? ! str_contains($path, '/') : str_starts_with($path, $folder.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $folders
     * @return list<string>
     */
    public static function normalizeFolders(array $folders): array
    {
        $clean = [];
        foreach (array_slice($folders, 0, 30) as $f) {
            $f = trim(str_replace('\\', '/', (string) $f), "/ \t");
            if ($f !== '' && ! str_contains($f, '..') && preg_match('#^[\w.\-/ ()áéíóúñÁÉÍÓÚÑ]{1,200}$#u', $f)) {
                $clean[] = $f;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Partes como las arma el runner: por carpeta de primer nivel, cortando cada 60 000 caracteres.
     *
     * @param  list<array{path: string, size: int}>  $files
     */
    public static function countParts(array $files, int $partChars = self::PART_CHARS): int
    {
        $byDir = [];
        foreach ($files as $f) {
            $dir = str_contains($f['path'], '/') ? strstr($f['path'], '/', true) : '';
            $byDir[$dir][] = $f['size'];
        }
        $parts = 0;
        foreach ($byDir as $sizes) {
            $current = 0;
            $count = 0;
            $parts++;
            foreach ($sizes as $size) {
                // S51 (runner 1.3.0): un archivo más grande que una parte se parte por líneas; los trozos llenos van solos
                // y el último sigue llenándose con los archivos siguientes, como hace el runner.
                if ($size > $partChars) {
                    if ($current > 0) {
                        $parts++;
                    }
                    $room = $partChars - self::FRAGMENT_HEADER;
                    $pieces = (int) ceil($size / $room);
                    $parts += $pieces - 1;
                    $current = $size - ($pieces - 1) * $room;
                    $count = 1;

                    continue;
                }
                if ($current > 0 && ($current + $size > $partChars || $count >= self::MAX_FILES_PER_PART)) {
                    $parts++;
                    $current = 0;
                    $count = 0;
                }
                $current += $size;
                $count++;
            }
        }

        return $parts;
    }

    /**
     * S51 · Lee la respuesta de una parte. Si llegó cortada (tope de salida), rescata los requisitos y las observaciones
     * que alcanzaron a llegar completas en vez de descartar toda la parte.
     *
     * @param  array{text: string, truncated?: bool}  $result
     * @return array{0: array<string, mixed>|null, 1: string, 2: bool} [JSON, texto para validar, ¿incompleta?]
     */
    public static function readPart(array $result): array
    {
        $text = (string) $result['text'];
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        if (is_array($json)) {
            return [$json, $text, false];
        }
        $repaired = self::repairTruncated($text);
        if ($repaired === null) {
            return [null, $text, (bool) ($result['truncated'] ?? false)];
        }

        return [$repaired, (string) json_encode($repaired, JSON_UNESCAPED_UNICODE), true];
    }

    /**
     * Arma de nuevo un JSON cortado: de cada lista conocida («requirements», «observations») toma solo los objetos que
     * llegaron completos. null si no hay nada que rescatar.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>|null
     */
    public static function repairTruncated(string $text, array $keys = ['requirements', 'observations']): ?array
    {
        $out = [];
        foreach ($keys as $key) {
            if (! preg_match('/"'.$key.'"\s*:\s*\[/', $text, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $items = [];
            $depth = 0;
            $start = null;
            $inString = false;
            $escaped = false;
            $length = strlen($text);
            for ($i = $m[0][1] + strlen($m[0][0]); $i < $length; $i++) {
                $c = $text[$i];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($c === '\\') {
                        $escaped = true;
                    } elseif ($c === '"') {
                        $inString = false;
                    }

                    continue;
                }
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === '{') {
                    if ($depth === 0) {
                        $start = $i;
                    }
                    $depth++;
                } elseif ($c === '}') {
                    $depth--;
                    if ($depth === 0 && $start !== null) {
                        $item = json_decode(substr($text, $start, $i - $start + 1), true);
                        if (is_array($item)) {
                            $items[] = $item;
                        }
                        $start = null;
                    }
                } elseif ($c === ']' && $depth === 0) {
                    break; // la lista terminó entera
                }
            }
            $out[$key] = $items;
        }

        return array_sum(array_map('count', $out)) > 0 ? $out + ['requirements' => [], 'observations' => []] : null;
    }

    /** Por qué se descartó una respuesta, en palabras de la pantalla. */
    private static function discardReason(array $result): string
    {
        if (($result['truncated'] ?? false) && trim((string) $result['text']) === '') {
            return 'se descartó: la IA usó todo su espacio de respuesta razonando y no alcanzó a escribir.';
        }

        return ($result['truncated'] ?? false) ? 'se cortó antes de terminar y no traía nada completo: se descartó.' : 'no tenía el formato pedido: se descartó.';
    }

    public static function clean(string $text): string
    {
        $text = ResultParser::maskPersonalData(ResultParser::redactText($text));

        // Valores sin comillas de variables con nombre de secreto (DB_PASSWORD=abc123, API_TOKEN: xyz).
        return (string) preg_replace('/^([+\-\s]*[A-Za-z0-9_.]*(?:KEY|SECRET|TOKEN|PASSWORD|PASSWD|PWD|PASS|CREDENTIAL|PRIVATE)[A-Za-z0-9_.]*\s*[=:]\s*)(?![\'"]?\[)(\S.*)$/mi', '$1[oculto]', $text);
    }
}
