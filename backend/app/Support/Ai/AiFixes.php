<?php

namespace App\Support\Ai;

use App\Jobs\ProposeAiFix;
use App\Models\AiFixRequest;
use App\Models\AiObservation;
use App\Models\AiProvider;
use App\Models\AiReviewer;
use App\Models\AiVerificationFinding;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Code\GitHubClient;
use App\Support\Code\GitHubException;
use App\Support\Defects\Defects;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\Activities;
use App\Support\Security\ResultParser;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S50 (COR-01, COR-02, RN-234, DN-15) · Corrección asistida con IA. La IA recibe el problema confirmado y el archivo afectado
 * (sin claves, sin .env) y devuelve los archivos modificados. GestivaPro valida los límites ANTES de tocar GitHub; si algo
 * no cumple, no crea nada y dice por qué. Si cumple, crea la rama gestiva/correccion-<clave>-<n> desde la principal, sube los
 * archivos y abre el pull request con la etiqueta correccion-ia. Nunca escribe en la rama principal ni fusiona: el PR pasa
 * por su expediente y lo aprueba una persona distinta de quien la pidió; la IA que corrigió no revisa ese PR.
 */
class AiFixes
{
    public const USAGE = 'correccion';

    public const TEMPLATE = 'prompts/correccion_v1.md';

    public const LABEL = 'correccion-ia';

    /** Tamaño máximo de un archivo que se envía a la IA (decisión S50-4). */
    public const MAX_FILE_BYTES = 60_000;

    /** Freno: correcciones por proyecto y por día (decisión S50-7). */
    public const MAX_PER_DAY = 10;

    /** Categorías de hallazgo que se pueden corregir (decisión S50-2). */
    public const CATEGORIES = ['sast', 'dast', 'datos'];

    /** Rutas que nunca se tocan (RN-234). */
    private const FORBIDDEN = [
        '#(^|/)database/migrations/#i', '#(^|/)migrations?/#i', '#(^|/)\.github/#i', '#(^|/)\.env[^/]*$#i',
        '#(^|/)(composer\.(json|lock)|package(-lock)?\.json|npm-shrinkwrap\.json|yarn\.lock|pnpm-lock\.yaml|bun\.lockb?)$#i',
        '#(^|/)(requirements[^/]*\.txt|Pipfile(\.lock)?|poetry\.lock|pyproject\.toml|go\.(mod|sum)|Gemfile(\.lock)?|Cargo\.(toml|lock)|pubspec\.(yaml|lock))$#i',
        '#\.(pem|key|p12|pfx|jks)$#i',
    ];

    /** Una prueba nueva solo puede ir en una carpeta o archivo de pruebas. */
    private const TEST_PATH = '#((^|/)(tests?|__tests__|spec|e2e)/|\.(test|spec)\.[a-z]+$|Test\.php$)#i';

    public function __construct(private readonly AiClient $client, private readonly AiBudget $budget, private readonly OrgSettings $settings, private readonly AuditLogger $audit) {}

    /** @return array{max_files: int, max_lines: int} */
    public function limits(): array
    {
        $s = $this->settings->get('ai_fix');

        return ['max_files' => max(1, min(10, (int) ($s['max_files'] ?? 5))), 'max_lines' => max(10, min(500, (int) ($s['max_lines'] ?? 200)))];
    }

    public static function forbidden(string $path): bool
    {
        foreach (self::FORBIDDEN as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * El problema a corregir, si se puede corregir. Lanza RuntimeException con el motivo si no.
     *
     * @return array{kind: string, id: int, finding: ?Finding, title: string, detail: string, severity: string, file: string, line: ?int}
     */
    public function source(Project $project, string $kind, int $id): array
    {
        if ($kind === 'hallazgo') {
            $f = Finding::where('project_id', $project->id)->find($id) ?? throw new RuntimeException('No encontramos ese hallazgo en el proyecto.');
            if ($f->category === 'secreto') {
                throw new RuntimeException('Una clave expuesta no se corrige con IA: hay que cambiarla (rotarla) en el servicio que la emitió y luego quitarla del código y del historial.');
            }
            if ($f->category === 'sca') {
                throw new RuntimeException('Las dependencias vulnerables las actualizan Dependabot o Renovate: la corrección con IA no toca archivos de dependencias.');
            }
            if (! in_array($f->category, self::CATEGORIES, true)) {
                throw new RuntimeException('Este tipo de hallazgo no tiene un archivo del repositorio que corregir.');
            }
            if (! in_array($f->status, ['nuevo', 'en_correccion'], true)) {
                throw new RuntimeException('Solo se corrigen hallazgos abiertos.');
            }
            if (! $f->file) {
                throw new RuntimeException('El hallazgo no dice en qué archivo está: no hay qué corregir.');
            }

            return ['kind' => 'hallazgo', 'id' => $f->id, 'finding' => $f, 'title' => (string) $f->title, 'detail' => trim(($f->rule_id ? "Regla {$f->rule_id}. " : '').($f->cwe ? "{$f->cwe}. " : '').(string) $f->description),
                'severity' => (string) $f->severity, 'file' => (string) $f->file, 'line' => $f->line ? (int) $f->line : null];
        }
        if ($kind === 'observacion') {
            $o = AiObservation::whereIn('delivery_id', Delivery::where('project_id', $project->id)->select('id'))->find($id) ?? throw new RuntimeException('No encontramos esa observación en el proyecto.');
            $this->assertConfirmed((string) $o->status, $o->file);

            return ['kind' => 'observacion', 'id' => $o->id, 'finding' => null, 'title' => Str::limit((string) ($o->requirement ?: $o->evidence), 150), 'detail' => trim($o->evidence."\n".$o->reproduction),
                'severity' => (string) $o->severity, 'file' => (string) $o->file, 'line' => $o->line ? (int) $o->line : null];
        }
        if ($kind === 'verificacion') {
            $v = AiVerificationFinding::whereHas('verification', fn ($q) => $q->where('project_id', $project->id))->find($id) ?? throw new RuntimeException('No encontramos esa observación en el proyecto.');
            $this->assertConfirmed((string) $v->status, $v->file);

            return ['kind' => 'verificacion', 'id' => $v->id, 'finding' => $v->finding_id ? Finding::where('project_id', $project->id)->find($v->finding_id) : null,
                'title' => Str::limit((string) ($v->requirement ?: $v->evidence), 150), 'detail' => trim($v->evidence."\n".$v->reproduction),
                'severity' => (string) $v->severity, 'file' => (string) $v->file, 'line' => $v->line ? (int) $v->line : null];
        }

        throw new RuntimeException('Elige un hallazgo o una observación.');
    }

    /** El repositorio del proyecto con la corrección permitida y un token que escribe; si no, explica qué falta. */
    public function repository(Project $project): Repository
    {
        $repo = Repository::where('project_id', $project->id)->first();
        if (! $repo || ! $repo->hasToken()) {
            throw new RuntimeException('El proyecto no tiene GitHub conectado con un token: conéctalo en Código › Conexión.');
        }
        if (! $repo->token_can_write) {
            throw new RuntimeException('El token del repositorio solo lee. Dale permiso «Contents: Read and write» y «Pull requests: Read and write» en GitHub y vuelve a sincronizar.');
        }
        if (! ($repo->options['ai_fix'] ?? false)) {
            throw new RuntimeException('Las correcciones con IA están apagadas en este repositorio: el líder las enciende en Seguridad › Correcciones IA («Permitir correcciones con IA»).');
        }

        return $repo;
    }

    /** Frenos antes de pedir (decisión S50-7). */
    public function assertCanRequest(Project $project, string $kind, int $id): void
    {
        if ($project->isArchived()) {
            throw new RuntimeException('El proyecto está archivado: es de solo lectura.');
        }
        if (AiFixRequest::where('project_id', $project->id)->where('source_kind', $kind)->where('source_id', $id)->whereIn('status', AiFixRequest::ACTIVE)->exists()) {
            throw new RuntimeException('Ya hay una corrección en curso para esto: revísala en Seguridad › Correcciones IA.');
        }
        if (AiFixRequest::where('project_id', $project->id)->where('created_at', '>=', today())->count() >= self::MAX_PER_DAY) {
            throw new RuntimeException('El proyecto ya pidió '.self::MAX_PER_DAY.' correcciones hoy. Vuelve a intentarlo mañana.');
        }
    }

    /** La IA que escribe: la elegida entre «Otras IA» o, de fábrica, el supervisor (decisión S50-3). */
    public function provider(?int $reviewerId): AiProvider
    {
        if ($reviewerId) {
            $r = AiReviewer::find($reviewerId);
            if (! $r?->ready()) {
                throw new RuntimeException('Esa IA no está lista (apagada, sin clave o sin la política de datos aceptada).');
            }

            return $r->asProvider();
        }

        return Supervisor::provider('supervisor');
    }

    /**
     * Costo estimado: el archivo afectado va de ida y vuelta, más la plantilla.
     *
     * @param  array<string, mixed>  $source
     * @return array{tokens: int, usd: float|null, file_bytes: int}
     */
    public function estimate(Repository $repo, array $source, AiProvider $provider): array
    {
        $file = $this->readFile($repo, (string) $source['file']);
        $template = (int) (strlen((string) file_get_contents(resource_path(self::TEMPLATE))) / 3.5);
        $in = $template + (int) (strlen($file['content']) / 3.5) + 600;
        $out = (int) (strlen($file['content']) * 1.15 / 3.5) + 400;
        $price = Providers::price((string) $provider->provider, $provider->model, $provider->price_in, $provider->price_out);

        return ['tokens' => $in + $out, 'usd' => $price ? round(($in * $price[0] + $out * $price[1]) / 1_000_000, 4) : null, 'file_bytes' => $file['size']];
    }

    /** Pide la corrección (queda «pedida» y la cola «ia» la hace). */
    public function request(Project $project, string $kind, int $id, ?int $reviewerId, User $user): AiFixRequest
    {
        $source = $this->source($project, $kind, $id);
        $repo = $this->repository($project);
        $this->assertCanRequest($project, $kind, $id);
        $provider = $this->provider($reviewerId);
        $this->budget->assertAvailable($project->id);
        $estimate = $this->estimate($repo, $source, $provider);
        $this->budget->assertEstimateFits($project->id, $estimate['tokens']);

        $fix = new AiFixRequest(['project_id' => $project->id, 'repository_id' => $repo->id, 'source_kind' => $kind, 'source_id' => $id, 'finding_id' => $source['finding']?->id,
            'requested_by' => $user->id, 'reviewer_id' => $reviewerId, 'ai_provider' => (string) $provider->provider, 'ai_model' => (string) $provider->model, 'status' => 'pedida',
            'title' => Str::limit($source['title'], 190), 'files' => [$source['file']]]);
        $fix->org_id = $project->org_id;
        $fix->save();
        $this->audit->record('ai.fix_request', 'Pidió una corrección con IA para «'.Str::limit($source['title'], 80)."» en {$project->key}", $fix);
        Activities::log($project, null, 'ai.fix', 'Pidió una corrección con IA: '.Str::limit($source['title'], 120));
        ProposeAiFix::dispatch($project->org_id, $fix->id)->onConnection(Verification::connection())->onQueue('ia')->afterCommit();

        return $fix;
    }

    /** La hace la cola «ia»: IA → validación → rama, archivos y PR. Nunca deja nada a medias en GitHub si la validación falla. */
    public function run(AiFixRequest $fix): void
    {
        if ($fix->status !== 'pedida') {
            return;
        }
        $project = $fix->project;
        try {
            $source = $this->source($project, $fix->source_kind, (int) $fix->source_id);
            $repo = $this->repository($project);
            $provider = $this->provider($fix->reviewer_id);
            $this->budget->assertAvailable($project->id);
            $original = $this->readFile($repo, $source['file']);
        } catch (Throwable $e) {
            $this->fail($fix, $e instanceof RuntimeException || $e instanceof GitHubException ? $e->getMessage() : 'No se pudo preparar la corrección.');

            return;
        }

        $template = (string) file_get_contents(resource_path(self::TEMPLATE));
        $input = $this->input($source, $original['content']);
        try {
            $result = $this->client->complete($provider, $template, $input, 12000);
        } catch (Throwable $e) {
            $this->fail($fix, 'La IA no respondió: '.Str::limit($e->getMessage(), 300));

            return;
        }
        $this->budget->record($provider, self::USAGE, ['project_id' => $project->id, 'prompt_hash' => hash('sha256', $template), 'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'], 'status' => 'ok', 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 60_000, '')], 'user_id' => $fix->requested_by]);
        $fix->forceFill(['input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens']])->save();

        try {
            $plan = $this->validate($result['text'], [$source['file'] => $original['content']]);
        } catch (RuntimeException $e) {
            $this->fail($fix, $e->getMessage());

            return;
        }

        $client = $this->github($repo);
        $branch = GitHubClient::FIX_BRANCH_PREFIX.Str::lower(Str::slug($project->key)).'-'.$fix->id;
        $created = false;
        try {
            if (! $client->createBranch($branch, $repo->default_branch)) {
                throw new RuntimeException("La rama {$branch} ya existe en GitHub: bórrala o pide la corrección otra vez.");
            }
            $created = true;
            foreach ($plan['files'] as $f) {
                $current = $f['path'] === $source['file'] ? $original : $this->readFile($repo, $f['path'], allowMissing: true);
                $client->putFile($f['path'], $f['content'], $branch, '[Corrección IA] '.Str::limit($plan['title'], 60), $current['sha'] ?? null);
            }
            $pr = $client->createPullRequest($branch, $repo->default_branch, '[Corrección IA] '.Str::limit($plan['title'], 150), $this->body($fix, $source, $plan, $provider));
        } catch (Throwable $e) {
            if ($created) {
                try {
                    $client->deleteBranch($branch); // no queda una rama a medias
                } catch (Throwable) {
                    // Si no se pudo borrar, el error lo dice y la rama se reconoce por su prefijo.
                }
            }
            $this->fail($fix, $e instanceof RuntimeException || $e instanceof GitHubException ? $e->getMessage() : 'GitHub no aceptó el cambio.', $created ? null : $branch);

            return;
        }
        try {
            $client->addLabels($pr['number'], [self::LABEL]);
        } catch (Throwable) {
            // La etiqueta ayuda a filtrar en GitHub; sin ella el PR sigue siendo válido.
        }

        $fix->forceFill(['status' => 'pr_abierto', 'branch' => $branch, 'pr_number' => $pr['number'], 'pr_url' => Str::limit($pr['url'], 290, ''), 'title' => Str::limit($plan['title'], 190),
            'summary' => $plan['summary'], 'risks' => $plan['risks'], 'test_plan' => $plan['test'], 'files' => array_column($plan['files'], 'path'), 'lines_changed' => $plan['lines'], 'error' => null])->save();
        if ($source['finding'] && $source['finding']->status === 'nuevo') {
            $source['finding']->forceFill(['status' => 'en_correccion'])->save();
        }
        $this->audit->record('ai.fix_pr', "La corrección con IA abrió el PR #{$pr['number']} en {$project->key}", $fix);
        Activities::log($project, null, 'ai.fix', "Corrección con IA: PR #{$pr['number']} abierto en la rama {$branch}");
    }

    /**
     * Valida la respuesta de la IA con los límites de RN-234. Lanza RuntimeException con el motivo.
     *
     * @param  array<string, string>  $given  ruta => contenido original de los archivos que se le dieron
     * @return array{title: string, summary: string, risks: string, test: string, files: list<array{path: string, content: string}>, lines: int}
     */
    public function validate(string $text, array $given): array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        if (! is_array($json) || ! is_bool($json['possible'] ?? null)) {
            throw new RuntimeException('La respuesta de la IA no tenía el formato esperado: no se creó nada.');
        }
        if (! $json['possible']) {
            throw new RuntimeException('La IA dice que no se puede corregir así: '.Str::limit(ResultParser::cleanAiOutput((string) ($json['reason'] ?? '')), 600));
        }
        $limits = $this->limits();
        $files = collect((array) ($json['files'] ?? []))->filter(fn ($f) => is_array($f) && is_string($f['path'] ?? null) && is_string($f['content'] ?? null))
            ->map(fn ($f) => ['path' => ltrim(str_replace('\\', '/', $f['path']), '/'), 'content' => $f['content']])->values();
        if ($files->isEmpty()) {
            throw new RuntimeException('La IA no devolvió ningún archivo: no se creó nada.');
        }
        if ($files->count() > $limits['max_files']) {
            throw new RuntimeException("La corrección cambia {$files->count()} archivos y el máximo es {$limits['max_files']}: no se creó nada.");
        }
        $lines = 0;
        foreach ($files as $f) {
            $path = $f['path'];
            if ($path === '' || str_contains($path, '..') || str_contains($path, "\0")) {
                throw new RuntimeException("La ruta «{$path}» no es válida: no se creó nada.");
            }
            if (self::forbidden($path)) {
                throw new RuntimeException("La corrección toca «{$path}», que nunca se cambia con IA (migraciones, .github/, dependencias o .env): no se creó nada.");
            }
            if (! array_key_exists($path, $given) && ! preg_match(self::TEST_PATH, $path)) {
                throw new RuntimeException("La corrección toca «{$path}», que no se le dio a la IA (solo puede cambiar el archivo afectado o agregar una prueba): no se creó nada.");
            }
            if (strlen($f['content']) > self::MAX_FILE_BYTES * 2) {
                throw new RuntimeException("El archivo «{$path}» que devolvió la IA es demasiado grande: no se creó nada.");
            }
            $lines += self::changedLines($given[$path] ?? '', $f['content']);
        }
        if ($lines > $limits['max_lines']) {
            throw new RuntimeException("La corrección cambia {$lines} líneas y el máximo es {$limits['max_lines']}: no se creó nada.");
        }
        if ($lines === 0) {
            throw new RuntimeException('La IA devolvió los archivos sin cambios: no se creó nada.');
        }

        return [
            'title' => Str::limit(ResultParser::cleanAiOutput((string) ($json['title'] ?? 'Corrección')), 150) ?: 'Corrección',
            'summary' => Str::limit(ResultParser::cleanAiOutput((string) ($json['summary'] ?? '')), 2000),
            'risks' => Str::limit(ResultParser::cleanAiOutput((string) ($json['risks'] ?? '')), 2000),
            'test' => Str::limit(ResultParser::cleanAiOutput((string) ($json['test'] ?? '')), 2000),
            'files' => $files->all(), 'lines' => $lines,
        ];
    }

    /** Líneas cambiadas: las que se quitan o se agregan (diferencia de multiconjuntos, tomando la mayor). */
    public static function changedLines(string $before, string $after): int
    {
        $count = fn (string $text) => array_count_values(array_map('rtrim', preg_split('/\R/', $text) ?: []));
        $a = $count($before);
        $b = $count($after);
        $removed = 0;
        $added = 0;
        foreach ($a as $line => $n) {
            $removed += max(0, $n - ($b[$line] ?? 0));
        }
        foreach ($b as $line => $n) {
            $added += max(0, $n - ($a[$line] ?? 0));
        }

        return max($added, $removed);
    }

    /** COR-02: el estado del PR sincronizado actualiza la corrección. */
    public function syncPull(Repository $repo, RepoPullRequest $pr): void
    {
        $fix = AiFixRequest::where('repository_id', $repo->id)->where('pr_number', $pr->number)->whereIn('status', AiFixRequest::ACTIVE)->first();
        if (! $fix) {
            return;
        }
        if ($pr->state === 'fusionado') {
            $fix->forceFill(['status' => 'fusionada', 'merged_at' => $pr->merged_at ?? now()])->save();
            if ($fix->finding_id && ($f = Finding::find($fix->finding_id)) && in_array($f->status, ['nuevo', 'en_correccion'], true)) {
                // SEC-09: queda «Corregido (por verificar)»; el próximo escaneo de la rama principal lo cierra o lo reabre.
                $f->forceFill(['status' => 'corregido', 'fixed_at' => now()])->save();
            }
            Activities::log($fix->project, null, 'ai.fix', "Se fusionó la corrección con IA del PR #{$pr->number}");
        } elseif ($pr->state === 'cerrado') {
            $fix->forceFill(['status' => 'cerrada', 'closed_at' => $pr->closed_at ?? now()])->save();
        }
    }

    /** COR-02: el líder cierra la corrección sin fusionar, con motivo; con «aprender», queda un borrador en errores recurrentes. */
    public function close(AiFixRequest $fix, string $reason, bool $learn, User $user): AiFixRequest
    {
        if (in_array($fix->status, ['fusionada'], true)) {
            throw new RuntimeException('Esta corrección ya se fusionó.');
        }
        $pattern = null;
        if ($learn) {
            $project = $fix->project;
            $pattern = app(Defects::class)->create($project, $fix->source_kind === 'hallazgo' ? 'hallazgo' : 'manual', $fix->source_kind === 'hallazgo' ? (int) $fix->source_id : null, [
                'title' => Str::limit('Corrección con IA descartada: '.$fix->title, 190), 'root_cause' => Str::limit($reason, 1000),
                'pattern' => Str::limit('Archivos: '.implode(', ', (array) $fix->files).'. '.((string) $fix->summary ?: (string) $fix->title), 1000),
                'impact' => in_array($fix->finding_id ? Finding::whereKey($fix->finding_id)->value('severity') : null, ['critica', 'alta', 'media', 'baja'], true) ? Finding::whereKey($fix->finding_id)->value('severity') : 'media',
                'fix' => Str::limit((string) $fix->summary, 2000) ?: null, 'lesson' => Str::limit($reason, 1000),
            ], $user);
        }
        $fix->forceFill(['status' => in_array($fix->status, ['pedida', 'fallida'], true) ? $fix->status : 'cerrada', 'close_reason' => Str::limit($reason, 990), 'learned' => $learn,
            'defect_pattern_id' => $pattern?->id, 'closed_by' => $user->id, 'closed_at' => $fix->closed_at ?? now()])->save();
        $this->audit->record('ai.fix_close', 'Cerró sin fusionar la corrección con IA «'.Str::limit((string) $fix->title, 80).'»'.($learn ? ' y la mandó a errores recurrentes' : ''), $fix);

        return $fix;
    }

    /** ¿Esta entrega es el PR de una corrección con IA? */
    public static function forDelivery(Delivery $delivery): ?AiFixRequest
    {
        if (! $delivery->source_branch || ! str_starts_with((string) $delivery->source_branch, GitHubClient::FIX_BRANCH_PREFIX)) {
            return null;
        }

        return AiFixRequest::where('project_id', $delivery->project_id)->where('branch', $delivery->source_branch)->latest('id')->first();
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function input(array $source, string $content): string
    {
        $parts = ['Problema confirmado ('.($source['kind'] === 'hallazgo' ? 'hallazgo de un escáner' : 'observación confirmada por una persona').", severidad {$source['severity']}):"];
        $parts[] = 'Título: '.Verification::clean(Str::limit($source['title'], 300));
        $parts[] = 'Detalle: '.Verification::clean(Str::limit($source['detail'], 3000));
        $parts[] = 'Archivo: '.$source['file'].($source['line'] ? " (línea {$source['line']})" : '');
        $parts[] = "\n--- Archivo completo: {$source['file']}\n".Verification::clean($content);

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $plan
     */
    private function body(AiFixRequest $fix, array $source, array $plan, AiProvider $provider): string
    {
        $what = $source['kind'] === 'hallazgo' ? 'Hallazgo' : 'Observación confirmada';
        $label = (Providers::LIST[$provider->provider]['label'] ?? $provider->provider).' · '.$provider->model;

        return implode("\n", [
            '> Corrección propuesta por IA desde GestivaPro. **No la fusiona nadie automáticamente:** la revisa el supervisor con otra IA y la aprueba una persona distinta de quien la pidió.',
            '',
            "**{$what} que corrige:** ".Str::limit(Verification::clean($source['title']), 200)." (severidad {$source['severity']}, `{$source['file']}`".($source['line'] ? " línea {$source['line']}" : '').')',
            '',
            '### Qué cambió', $plan['summary'] ?: '—',
            '', '### Riesgos', $plan['risks'] ?: '—',
            '', '### Cómo probarlo', $plan['test'] ?: '—',
            '', '### Archivos', ...array_map(fn ($f) => "- `{$f['path']}`", $plan['files']),
            '', "Líneas cambiadas: {$plan['lines']}. Escrita por: {$label}. Pedido n.º {$fix->id}.",
        ]);
    }

    /** @return array{content: string, sha: string, size: int}|null */
    private function readFile(Repository $repo, string $path, bool $allowMissing = false): ?array
    {
        if (self::forbidden($path)) {
            throw new RuntimeException("El archivo «{$path}» nunca se corrige con IA (migraciones, .github/, dependencias o .env).");
        }
        $file = $this->github($repo)->fileWithSha($path, $repo->default_branch, self::MAX_FILE_BYTES);
        if (! $file && ! $allowMissing) {
            throw new RuntimeException("No se pudo leer «{$path}» en la rama {$repo->default_branch}, o pasa de ".(self::MAX_FILE_BYTES / 1000).' KB: la corrección con IA no lo envía.');
        }

        return $file;
    }

    private function github(Repository $repo): GitHubClient
    {
        return new GitHubClient((string) $repo->token_encrypted, $repo->owner, $repo->name);
    }

    private function fail(AiFixRequest $fix, string $message, ?string $branch = null): void
    {
        $fix->forceFill(['status' => 'fallida', 'error' => Str::limit($message, 490), 'branch' => $branch ?? $fix->branch])->save();
        Activities::log($fix->project, null, 'ai.fix', 'La corrección con IA no se creó: '.Str::limit($message, 200));
    }

    private function assertConfirmed(string $status, ?string $file): void
    {
        if ($status !== 'confirmada') {
            throw new RuntimeException('Solo se corrigen observaciones que una persona confirmó.');
        }
        if (! $file) {
            throw new RuntimeException('La observación no dice en qué archivo está: no hay qué corregir.');
        }
    }
}
