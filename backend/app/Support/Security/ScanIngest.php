<?php

namespace App\Support\Security;

use App\Jobs\ProcessScan;
use App\Models\Finding;
use App\Models\FindingOccurrence;
use App\Models\ScanArtifact;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\VulnIntel;
use App\Support\AiAppSec\AiAppTests;
use App\Support\Automation\Automations;
use App\Support\Defects\Defects;
use App\Support\Delivery\Deliveries;
use App\Support\Delivery\DeliverySettings;
use App\Support\Delivery\Findings;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use App\Support\Sbom\Sbom;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recibe los archivos de resultados de un escaneo (del CI, subidos a mano o del runner):
 *  1. los guarda tal cual, fuera de la carpeta pública, con su huella (se conservan 180 días);
 *  2. después de responder, los lee y consolida los hallazgos del activo por su huella:
 *     nuevo (no se había visto), repetido (ya estaba) o cerrado (estaba abierto y este escaneo,
 *     con el mismo motor, ya no lo encontró). Si un hallazgo cerrado o marcado como corregido vuelve
 *     a aparecer, se reabre (S5). Falso positivo y riesgo aceptado se respetan;
 *  3. avisa al momento a los líderes si apareció un hallazgo crítico nuevo.
 */
class ScanIngest
{
    public const MAX_FILES = 10;

    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @var list<Finding> hallazgos críticos nuevos del escaneo que se está procesando */
    private array $newCritical = [];

    /**
     * Guarda los archivos del trabajo y deja el proceso para después de responder.
     *
     * @param  list<UploadedFile|array{name: string, content: string}>  $files
     */
    public function store(ScanJob $job, array $files): void
    {
        foreach ($files as $n => $file) {
            [$name, $content] = $file instanceof UploadedFile ? [$file->getClientOriginalName(), (string) file_get_contents($file->getRealPath())] : [$file['name'], $file['content']];
            // Los secretos que trae el archivo (Gitleaks, Trivy) se borran antes de guardarlo.
            $content = ResultParser::redact($content);
            $sha = hash('sha256', $content);
            $path = "sec/{$job->org_id}/trabajos/{$job->id}/{$n}-{$sha}.json";
            Storage::disk('local')->put($path, $content);
            $artifact = new ScanArtifact(['job_id' => $job->id, 'engine' => 'pendiente', 'format' => 'pendiente', 'original_name' => Str::limit(basename(str_replace('\\', '/', $name)), 150, ''), 'path' => $path, 'sha256' => $sha, 'bytes' => strlen($content)]);
            $artifact->org_id = $job->org_id;
            $artifact->save();
        }
        $job->forceFill(['status' => 'procesando'])->save();
        ProcessScan::dispatchAfterResponse($job->org_id, $job->id);
    }

    /** Lee los archivos guardados del trabajo y consolida los hallazgos. */
    public function process(ScanJob $job): void
    {
        $job->loadMissing('asset', 'project');
        $asset = $job->asset;
        $seen = [];
        $engines = [];
        $branch = $job->isBranchScan();
        $counts = $branch ? ['nuevos' => 0, 'repetidos' => 0, 'ya_no_aparecen' => 0, 'componentes' => 0] : ['nuevos' => 0, 'repetidos' => 0, 'cerrados' => 0, 'componentes' => 0];
        $branchSeen = [];
        $diff = null;
        $errors = [];
        $this->newCritical = [];

        try {
            DB::transaction(function () use ($job, $asset, $branch, &$seen, &$branchSeen, &$diff, &$engines, &$counts, &$errors): void {
                foreach (ScanArtifact::where('job_id', $job->id)->orderBy('id')->get() as $artifact) {
                    try {
                        $detected = ResultParser::detect((string) Storage::disk('local')->get($artifact->path));
                        // Revisión de seguridad: las respuestas de IA y el estado de la sesión de ZAP solo los envía el runner.
                        if (in_array($detected['format'], ['promptfoo', 'zap_session', 'ssh_prueba'], true) && ($job->runner_id === null || in_array($job->source, ['ci', 'servidor'], true))) {
                            throw new ParseException('Este formato solo lo envía el runner de GestivaPro.');
                        }
                        $parsed = ResultParser::parse($detected['format'], $detected['data']);
                    } catch (ParseException $e) {
                        $errors[] = "{$artifact->original_name}: {$e->getMessage()}";
                        $artifact->forceFill(['engine' => 'desconocido', 'format' => 'invalido'])->save();

                        continue;
                    }
                    // S34: las respuestas de las pruebas de IA se califican con las reglas guardadas en la ejecución.
                    if ($parsed['engine'] === 'llm_probe') {
                        $parsed['findings'] = app(AiAppTests::class)->grade($job, $parsed['llm'] ?? []);
                    }
                    // D-SSH-3: la prueba de conexión deja la huella por confirmar (y no crea hallazgos).
                    if (isset($parsed['ssh_test']) && $asset->kind === 'servidor' && in_array('ssh_prueba', $job->engines ?? [], true)) {
                        ServerSsh::recordTest($asset, (array) $parsed['ssh_test']);
                        $test = (array) $asset->meta['ssh_pending'];
                        $job->appendLog(($test['connected'] ? 'Conexión SSH correcta' : 'No se pudo entrar por SSH: '.($test['error'] ?? 'sin detalle'))
                            .($test['fingerprint'] ? ' · huella '.$test['fingerprint'].($test['changed'] ? ' (CAMBIÓ: la revisión por SSH queda detenida hasta confirmarla)' : ' (por confirmar en Activos)') : ''));
                        $counts['ssh'] = $test['connected'] ? 'conectado' : 'sin_conexion';
                    }
                    // S35 (SEC-21): si la sesión de ZAP se perdió, el resumen lo dice (y la matriz deja ZAP sin evaluar).
                    if (isset($parsed['session'])) {
                        $counts['sesion'] = $parsed['session']['lost'] ? 'perdida' : 'activa';
                        $job->appendLog($parsed['session']['lost'] ? 'La sesión del usuario de prueba se perdió: '.$parsed['session']['detail'] : 'La sesión del usuario de prueba se mantuvo durante el escaneo.');
                    }
                    // D-SRV-2: un mismo informe puede traer varios motores (el del servidor trae naabu y Nuclei).
                    foreach ($parsed['engines'] ?? [$parsed['engine']] as $engine) {
                        $engines[$engine] = true;
                    }
                    $counts['componentes'] += $parsed['components'];
                    // S10: el SBOM de la rama principal pasa a ser el inventario vigente del activo.
                    if (! $branch && in_array($detected['format'], ['cyclonedx', 'spdx'], true)) {
                        app(Sbom::class)->ingest($job, $asset, $detected['format'], $detected['data']);
                    }
                    $artifact->forceFill(['engine' => $parsed['engine'], 'format' => $detected['format'], 'results' => count($parsed['findings']) ?: $parsed['components']])->save();

                    foreach ($parsed['findings'] as $f) {
                        if (isset($seen[$f['fingerprint']])) {
                            continue; // El mismo hallazgo dos veces en el mismo escaneo cuenta una.
                        }
                        $seen[$f['fingerprint']] = true;
                        if ($branch) {
                            $branchSeen[$f['fingerprint']] = ['title' => $f['title'], 'severity' => $f['severity'], 'engine' => $f['engine'], 'category' => $f['category'] ?? null, 'file' => $f['file'] ?? null, 'line' => $f['line'] ?? null, 'location' => $f['location'] ?? null];
                        } else {
                            $counts[$this->upsert($job, $asset, $f) ? 'nuevos' : 'repetidos']++;
                        }
                    }
                }

                // S25 (SEC-17): la rama o el PR solo se compara con lo abierto en la rama principal.
                if ($branch) {
                    $diff = $this->compareWithMain($asset, array_keys($engines), $branchSeen);
                    $counts['nuevos'] = $diff['new_count'];
                    $counts['repetidos'] = count($branchSeen) - $diff['new_count'];
                    $counts['ya_no_aparecen'] = $diff['gone_count'];

                    return;
                }

                // Lo que estaba abierto, lo buscó el mismo motor y ya no apareció: se cierra.
                if ($engines !== []) {
                    $toClose = Finding::where('asset_id', $asset->id)->whereIn('status', Finding::OPEN)
                        ->whereIn('engine', array_keys($engines))->whereNotIn('fingerprint', array_keys($seen) ?: [''])->get();
                    foreach ($toClose as $finding) {
                        $finding->forceFill(['status' => 'cerrado', 'closed_at' => now()])->save();
                        Findings::log($finding, null, "El escaneo #{$job->id} ya no lo encontró: se cerró");
                    }
                    $counts['cerrados'] = $toClose->count();
                }
            });
        } catch (Throwable $e) {
            report($e);
            $job->appendLog('Error al procesar los resultados.');
            $job->forceFill(['status' => 'fallo', 'error' => 'No se pudieron procesar los resultados.', 'finished_at' => now()])->save();

            return;
        }

        $engineList = array_keys($engines);
        foreach ($errors as $error) {
            $job->appendLog($error);
        }
        $job->appendLog('Terminado · motores con resultados: '.($engineList ? implode(', ', $engineList) : 'ninguno'));
        $job->forceFill([
            'status' => $engineList === [] ? 'fallo' : 'terminado',
            'error' => $engineList === [] ? Str::limit(implode(' ', $errors) ?: 'No llegó ningún archivo de resultados válido.', 490) : null,
            'engines' => $job->engines ?: $engineList,
            'summary' => $counts + ['motores' => $engineList],
            'branch_diff' => $diff,
            'finished_at' => now(),
        ])->save();

        if (in_array('llm_probe', $job->engines ?? [], true)) {
            try {
                app(AiAppTests::class)->finish($job->fresh());
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($branch) {
            // S28 (ENT-01): el escaneo de un PR o de una rama abre (o actualiza) su expediente de entrega.
            try {
                app(Deliveries::class)->fromScan($job->fresh());
            } catch (Throwable $e) {
                report($e);
            }
            $where = $job->pr_number ? "pull request #{$job->pr_number}" : "rama {$job->branch}";
            Activities::log($job->project, null, 'security.scan', "Escaneo de {$asset->name} ({$where}): {$counts['nuevos']} nuevos respecto a la rama principal y {$counts['ya_no_aparecen']} que ya no aparecen");

            return;
        }

        foreach ($this->newCritical as $critical) {
            app(Automations::class)->fire($job->project, 'finding_critical', ['finding' => $critical]);
        }
        if ($this->newCritical !== []) {
            $notifier = app(Notifier::class);
            $n = count($this->newCritical);
            $first = $this->newCritical[0];
            $notifier->send($notifier->projectLeads($job->project), 'finding_critical',
                $n === 1 ? "Hallazgo crítico nuevo en {$job->project->name}: {$first->title}" : "{$n} hallazgos críticos nuevos en {$job->project->name}",
                $n === 1 ? "/proyectos/{$job->project->key}/seguridad/hallazgos/{$first->id}" : "/proyectos/{$job->project->key}/seguridad/hallazgos",
                $job->project, true, "scan:{$job->id}:critical");
        }

        Activities::log($job->project, null, 'security.scan', "Escaneo de {$asset->name}: {$counts['nuevos']} nuevos, {$counts['repetidos']} repetidos y {$counts['cerrados']} cerrados");
    }

    /**
     * Compara lo que vio un escaneo de rama con lo abierto en la rama principal del mismo activo.
     *
     * @param  list<string>  $engines
     * @param  array<string, array<string, mixed>>  $seen  huella => datos del hallazgo
     * @return array{new_count: int, gone_count: int, new: list<array<string, mixed>>, gone: list<array<string, mixed>>}
     */
    private function compareWithMain(SecAsset $asset, array $engines, array $seen): array
    {
        $open = Finding::where('asset_id', $asset->id)->whereIn('status', Finding::OPEN)->get(['id', 'fingerprint', 'title', 'priority', 'engine', 'file', 'line']);
        $openFingerprints = $open->pluck('fingerprint')->flip();
        $order = ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3, 'info' => 4];
        $new = collect($seen)->reject(fn ($f, $fp) => $openFingerprints->has($fp))->values()
            ->sortBy(fn ($f) => $order[$f['severity']] ?? 9)->values();
        $gone = $open->filter(fn (Finding $f) => in_array($f->engine, $engines, true) && ! isset($seen[$f->fingerprint]))
            ->sortBy(fn (Finding $f) => $order[$f->priority] ?? 9)->values();

        return [
            'new_count' => $new->count(),
            'gone_count' => $gone->count(),
            'new' => $new->take(200)->all(),
            'gone' => $gone->take(200)->map(fn (Finding $f) => ['id' => $f->id, 'title' => $f->title, 'priority' => $f->priority, 'engine' => $f->engine, 'file' => $f->file, 'line' => $f->line])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return bool true si el hallazgo es nuevo
     */
    private function upsert(ScanJob $job, SecAsset $asset, array $f): bool
    {
        $intel = ! empty($f['cve']) ? VulnIntel::find($f['cve']) : null;
        // S13-4: los datos personales tienen prioridad fija por tipo y lugar (no sube por la criticidad del activo).
        $priority = ($f['category'] ?? null) === 'datos'
            ? ['priority' => $f['severity'], 'reason' => 'Dato personal: tarjeta crítica; en registros alta; en datos de prueba o código media']
            : Priority::compute($f['severity'], $f['cve'] ?? null, $asset->criticality, $intel, isset($f['cvss']) ? (float) $f['cvss'] : null, DeliverySettings::forOrg($asset->org_id));
        $finding = Finding::where('asset_id', $asset->id)->where('fingerprint', $f['fingerprint'])->first();
        $isNew = $finding === null;

        $finding ??= new Finding(['project_id' => $asset->project_id, 'asset_id' => $asset->id, 'fingerprint' => $f['fingerprint'], 'status' => 'nuevo', 'first_seen_job_id' => $job->id, 'first_seen_at' => now()]);
        $finding->fill(array_intersect_key($f, array_flip(['title', 'category', 'engine', 'rule_id', 'cwe', 'cve', 'package', 'package_version', 'fixed_version', 'cvss', 'severity', 'file', 'line', 'location', 'snippet', 'description'])));
        $priorityChanged = $isNew || $finding->priority !== $priority['priority'];
        $finding->fill(['priority' => $priority['priority'], 'priority_reason' => $priority['reason'], 'last_seen_job_id' => $job->id, 'last_seen_at' => now()]);
        if (! empty($f['snippet'])) {
            $finding->snippet_purged_at = null; // volvió a verse: el fragmento nuevo reemplaza al borrado por retención
        }
        if ($priorityChanged) {
            $finding->due_on = Findings::dueOn($asset->org_id, $priority['priority'], $finding->first_seen_at);
        }
        $reopened = null;
        if (! $isNew && in_array($finding->status, ['cerrado', 'corregido'], true)) {
            $reopened = $finding->status === 'cerrado' ? "Se volvió a ver en el escaneo #{$job->id}: se reabrió" : "Estaba marcado como corregido, pero el escaneo #{$job->id} lo volvió a ver";
            $finding->reopened_count++;
            $finding->closed_at = null;
            $finding->fixed_at = null;
            $finding->status = $finding->assignee_id || $finding->issue_id ? 'en_correccion' : 'nuevo';
        }
        $finding->org_id = $asset->org_id;
        $finding->save();
        if ($isNew) {
            Findings::log($finding, null, "Primera vez visto en el escaneo #{$job->id} ({$f['engine']})");
            // S34b (LEC-03): si lo detectó una regla propia ligada a un defecto, cuenta como reincidencia.
            if (str_contains((string) $finding->rule_id, 'gp-org-')) {
                app(Defects::class)->recordFromFinding($finding);
            }
            if ($finding->priority === 'critica') {
                $this->newCritical[] = $finding;
            }
        } elseif ($reopened) {
            Findings::log($finding, null, $reopened);
        }

        $occurrence = new FindingOccurrence(['finding_id' => $finding->id, 'job_id' => $job->id, 'engine' => $f['engine']]);
        $occurrence->org_id = $asset->org_id;
        $occurrence->save();

        return $isNew;
    }
}
