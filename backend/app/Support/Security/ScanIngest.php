<?php

namespace App\Support\Security;

use App\Jobs\ProcessScan;
use App\Models\Finding;
use App\Models\FindingOccurrence;
use App\Models\ScanArtifact;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\VulnIntel;
use App\Support\Automation\Automations;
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
        $counts = ['nuevos' => 0, 'repetidos' => 0, 'cerrados' => 0, 'componentes' => 0];
        $errors = [];
        $this->newCritical = [];

        try {
            DB::transaction(function () use ($job, $asset, &$seen, &$engines, &$counts, &$errors): void {
                foreach (ScanArtifact::where('job_id', $job->id)->orderBy('id')->get() as $artifact) {
                    try {
                        $detected = ResultParser::detect((string) Storage::disk('local')->get($artifact->path));
                        $parsed = ResultParser::parse($detected['format'], $detected['data']);
                    } catch (ParseException $e) {
                        $errors[] = "{$artifact->original_name}: {$e->getMessage()}";
                        $artifact->forceFill(['engine' => 'desconocido', 'format' => 'invalido'])->save();

                        continue;
                    }
                    $engines[$parsed['engine']] = true;
                    $counts['componentes'] += $parsed['components'];
                    // S10: el SBOM de la rama principal pasa a ser el inventario vigente del activo.
                    if (in_array($detected['format'], ['cyclonedx', 'spdx'], true)) {
                        app(Sbom::class)->ingest($job, $asset, $detected['format'], $detected['data']);
                    }
                    $artifact->forceFill(['engine' => $parsed['engine'], 'format' => $detected['format'], 'results' => count($parsed['findings']) ?: $parsed['components']])->save();

                    foreach ($parsed['findings'] as $f) {
                        if (isset($seen[$f['fingerprint']])) {
                            continue; // El mismo hallazgo dos veces en el mismo escaneo cuenta una.
                        }
                        $seen[$f['fingerprint']] = true;
                        $counts[$this->upsert($job, $asset, $f) ? 'nuevos' : 'repetidos']++;
                    }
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
            'finished_at' => now(),
        ])->save();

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
