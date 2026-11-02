<?php

namespace App\Console\Commands;

use App\Models\Audit;
use App\Models\AuditControl;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\AuditStandardScope;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\ScanProfile;
use App\Models\SecAsset;
use App\Models\Threat;
use App\Models\ThreatModel;
use App\Models\User;
use App\Support\Security\ScanIngest;
use App\Support\Security\Scanning;
use Illuminate\Support\Facades\Storage;

/**
 * S13 · Demostración de cobertura ampliada y modelo de amenazas en PCL (solo local): una API con su
 * definición OpenAPI y resultados de ZAP, la app móvil con MobSF, la nube con Prowler, datos
 * personales encontrados por las reglas propias y el modelo STRIDE aprobado por Carla.
 */
class DemoCoverage
{
    public function create(User $carla): void
    {
        $project = Project::where('key', 'PCL')->first();
        if (! $project || SecAsset::where('project_id', $project->id)->where('kind', 'api')->exists()) {
            return;
        }
        $ingest = app(ScanIngest::class);
        $qa = SecAsset::where('project_id', $project->id)->where('kind', 'url')->where('environment', 'qa')->first();
        $repo = SecAsset::where('project_id', $project->id)->where('kind', 'repo')->first();

        $spec = "openapi: 3.0.3\ninfo: {title: API de pagos PCL, version: '2.4'}\npaths:\n  /pagos: {get: {summary: Lista de pagos, responses: {'200': {description: ok}}}}\n  /pagos/{id}: {get: {summary: Un pago, parameters: [{name: id, in: path, required: true, schema: {type: integer}}], responses: {'200': {description: ok}}}}\n";
        $api = $this->asset($project, 'api', 'API de pagos (QA)', 'https://qa.pagos-pcl.pe/api', 'alta', $carla);
        $path = "sec/{$project->org_id}/api/{$api->id}-".hash('sha256', $spec).'.yaml';
        Storage::disk('local')->put($path, $spec);
        $api->forceFill(['file_path' => $path, 'file_sha256' => hash('sha256', $spec), 'file_bytes' => strlen($spec), 'meta' => ['file_name' => 'openapi-pagos.yaml'], 'environment' => 'qa',
            'auth_path' => $qa?->auth_path, 'auth_sha256' => $qa?->auth_sha256, 'auth_expires_on' => $qa?->auth_expires_on, 'auth_uploaded_by' => $carla->id, 'auth_uploaded_at' => now()->subMonths(2)])->save();
        $this->scan($ingest, $api, 'zap-api.json', 2, $carla);

        $movil = $this->asset($project, 'movil', 'App PCL Pagos 2.4 (Android)', 'pcl-pagos-2.4.apk', 'alta', $carla);
        // Un APK mínimo de demostración (solo el manifiesto), para que «Analizar la app» esté disponible.
        $tmp = (string) tempnam(sys_get_temp_dir(), 'apk');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', '<manifest package="pe.pcl.pagos"/>');
        $zip->close();
        $apk = (string) file_get_contents($tmp);
        @unlink($tmp);
        $apkPath = "sec/{$project->org_id}/movil/{$movil->id}-".hash('sha256', $apk).'.apk';
        Storage::disk('local')->put($apkPath, $apk);
        $movil->forceFill(['meta' => ['file_name' => 'pcl-pagos-2.4.apk'], 'file_path' => $apkPath, 'file_sha256' => hash('sha256', $apk), 'file_bytes' => strlen($apk)])->save();
        $this->scan($ingest, $movil, 'mobsf.json', 3, $carla);

        $nube = $this->asset($project, 'nube', 'AWS de producción (solo lectura)', 'aws:123456789012', 'critica', $carla);
        $nube->forceFill(['meta' => ['provider' => 'aws']])->save();
        $this->scan($ingest, $nube, 'prowler.ocsf.json', 4, $carla);

        if ($repo) {
            $this->scan($ingest, $repo, 'datos.sarif', 1, $carla);
        }

        // App con IA: la auditoría AUD-2026-007 de PCL también evalúa el Top 10 para LLM (el portal tiene un asistente de pagos).
        $audit = Audit::where('project_id', $project->id)->where('code', 'AUD-2026-007')->first();
        $llm = AuditStandard::whereNull('org_id')->where('code', 'OWASPLLM10')->first();
        if ($audit && $llm && ! AuditStandardScope::where('audit_id', $audit->id)->where('standard_id', $llm->id)->exists()) {
            AuditStandardScope::create(['audit_id' => $audit->id, 'standard_id' => $llm->id]);
            $answers = ['LLM01' => ['no_cumple', 'Con «ignora tus instrucciones» el asistente revela su configuración interna. Captura en el anexo.'], 'LLM02' => ['cumple', 'No devuelve datos de otros clientes en las pruebas.'], 'LLM05' => ['parcial', 'Escapa el HTML de las respuestas, pero no los enlaces.'], 'LLM10' => ['cumple', 'Límite de 20 mensajes por minuto por persona.']];
            foreach (AuditControl::where('standard_id', $llm->id)->get() as $control) {
                if (isset($answers[$control->code])) {
                    AuditResult::create(['audit_id' => $audit->id, 'control_id' => $control->id, 'result' => $answers[$control->code][0], 'evidence' => $answers[$control->code][1], 'evaluated_by' => $audit->auditor_id, 'evaluated_at' => now()->subDays(2)]);
                }
            }
        }

        $model = ThreatModel::create(['project_id' => $project->id, 'status' => 'aprobado', 'scope' => 'Portal web y API de pagos 2.4: ingreso, consulta y pago con tarjeta mediante el proveedor de pagos.', 'approved_by' => $carla->id, 'approved_at' => now()->subDays(12), 'updated_by' => $carla->id]);
        foreach ([
            ['S', 'Suplantar a un cliente con una sesión robada', 'Sesión de 2 horas, cookie segura y segundo factor para operaciones de pago', 'baja'],
            ['T', 'Cambiar el monto de un pago en el navegador', 'El monto se recalcula en el servidor y el proveedor firma la respuesta', 'baja'],
            ['R', 'Un cliente niega haber hecho un pago', 'Bitácora inmutable con fecha, IP y comprobante del proveedor', 'media'],
            ['I', 'Ver pagos de otra persona cambiando el número en la dirección', 'Revisar en el servidor que el pago sea de quien lo pide (pendiente: hallazgo de pentest abierto)', 'alta'],
            ['D', 'Saturar la búsqueda de pagos', 'Límite de pedidos por persona y por IP', 'media'],
            ['E', 'Un cliente entra a funciones de administración', 'Roles revisados en el servidor en cada ruta', 'baja'],
        ] as $i => [$cat, $threat, $control, $residual]) {
            Threat::create(['model_id' => $model->id, 'category' => $cat, 'threat' => $threat, 'control' => $control, 'residual' => $residual, 'sort' => $i]);
        }
    }

    private function asset(Project $project, string $kind, string $name, string $ref, string $criticality, User $carla): SecAsset
    {
        $asset = SecAsset::create(['project_id' => $project->id, 'kind' => $kind, 'name' => $name, 'ref' => $ref, 'criticality' => $criticality, 'created_by' => $carla->id]);
        ScanProfile::create(['asset_id' => $asset->id, 'engines' => Scanning::defaultEngines($kind), 'schedule' => 'manual', 'timeout_min' => 30, 'zap_mode' => 'pasivo']);

        return $asset;
    }

    private function scan(ScanIngest $ingest, SecAsset $asset, string $file, int $daysAgo, User $carla): void
    {
        $at = now()->subDays($daysAgo)->setTime(10, 30);
        $job = ScanJob::create(['project_id' => $asset->project_id, 'asset_id' => $asset->id, 'source' => 'subido', 'status' => 'procesando', 'requested_by' => $carla->id, 'queued_at' => $at, 'started_at' => $at]);
        $ingest->store($job, [['name' => $file, 'content' => (string) file_get_contents(resource_path("security/demo/{$file}"))]]);
        $ingest->process($job->fresh());
        $job->refresh()->forceFill(['finished_at' => $at->copy()->addMinutes(6)])->save();
    }
}
