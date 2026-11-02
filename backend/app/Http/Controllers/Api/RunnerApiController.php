<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ScanJob;
use App\Models\ScanRunner;
use App\Models\SecAsset;
use App\Support\Security\IntelSync;
use App\Support\Security\ScanIngest;
use App\Support\Security\Scanning;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de los runners (paso 2 de S4). El runner no toca la base de datos: pide trabajos, descarga lo que
 * necesita, envía su bitácora y los resultados. Se autentica con su token («Bearer tfr_…»); un runner
 * solo puede tocar los trabajos que tomó él.
 */
class RunnerApiController extends Controller
{
    public function __construct(private readonly OrgContext $context) {}

    public function config(Request $request): JsonResponse
    {
        $this->runner($request);
        $state = IntelSync::state();

        return response()->json(['data' => ['offline' => $state['offline'], 'trivy_db' => $state['enabled']['trivy'] && ! $state['offline'], 'osv' => $state['enabled']['osv'] && ! $state['offline']]]);
    }

    /** Reglas propias de Opengrep (se descargan en cada trabajo: se actualizan sin reconstruir el runner). */
    public function rules(Request $request): Response
    {
        $this->runner($request);

        // ?conjunto=datos: reglas de datos personales (S13-4), que se corren aparte.
        $file = $request->query('conjunto') === 'datos' ? 'taskflow-datos.yml' : 'taskflow-owasp.yml';

        return response(file_get_contents(resource_path('security/'.$file)), 200, ['Content-Type' => 'text/yaml; charset=UTF-8']);
    }

    /** Toma el siguiente trabajo (204 si no hay). */
    public function claim(Request $request, Scanning $scanning): JsonResponse|Response
    {
        $runner = $this->runner($request);
        $job = $scanning->claim($runner);

        return $job ? response()->json(['data' => $job]) : response()->noContent();
    }

    /** Archivo ZIP del activo (solo para el trabajo que el runner tiene tomado). */
    public function download(Request $request, int $job): Response
    {
        $model = $this->ownJob($request, $job);
        $asset = $this->context->runForOrg($model->org_id, fn () => $model->asset()->first());
        if (! $asset || ! in_array($asset->kind, SecAsset::WITH_FILE, true) || ! $asset->file_path) {
            return response()->json(['message' => 'Este trabajo no tiene archivo.'], 404);
        }
        $ext = pathinfo((string) $asset->file_path, PATHINFO_EXTENSION) ?: 'bin';

        return Storage::disk('local')->download($asset->file_path, "activo-{$asset->id}.{$ext}", ['Content-Type' => 'application/octet-stream']);
    }

    public function log(Request $request, int $job): JsonResponse
    {
        $model = $this->ownJob($request, $job);
        $data = $request->validate(['lines' => ['required', 'array', 'max:50'], 'lines.*' => ['string', 'max:500']]);
        $this->context->runForOrg($model->org_id, function () use ($model, $data): void {
            foreach ($data['lines'] as $line) {
                $model->appendLog(Str::limit(preg_replace('/[\x00-\x1F]/', ' ', $line) ?? '', 480));
            }
            $model->save();
        });

        return response()->json(['message' => 'Anotado.']);
    }

    /** Fin del trabajo: los archivos de resultados (si hay) y el estado. */
    public function finish(Request $request, int $job, ScanIngest $ingest): JsonResponse
    {
        $model = $this->ownJob($request, $job);
        $v = Validator::make($request->all(), [
            'status' => ['required', 'in:ok,fallo'],
            'error' => ['nullable', 'string', 'max:400'],
            'commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/'],
            'files' => ['nullable', 'array', 'max:'.ScanIngest::MAX_FILES],
            'files.*' => ['file', 'max:'.(ScanIngest::MAX_BYTES / 1024)],
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }

        return $this->context->runForOrg($model->org_id, function () use ($request, $model, $ingest): JsonResponse {
            if ($request->input('commit')) {
                $model->commit_sha = strtolower($request->input('commit'));
            }
            $files = $request->file('files') ?? [];
            if ($request->input('status') === 'fallo' && $files === []) {
                $model->appendLog('Falló: '.($request->input('error') ?: 'sin detalle'));
                $model->forceFill(['status' => 'fallo', 'error' => Str::limit((string) ($request->input('error') ?: 'El runner no pudo terminar.'), 490), 'finished_at' => now()])->save();

                return response()->json(['message' => 'Registrado como fallido.']);
            }
            if ($request->input('error')) {
                $model->appendLog('Aviso del runner: '.$request->input('error'));
            }
            $model->save();
            $ingest->store($model, $files);

            return response()->json(['message' => 'Resultados recibidos.'], 202);
        });
    }

    /** Valida el token del runner y anota su último contacto. */
    private function runner(Request $request): ScanRunner
    {
        $plain = (string) $request->bearerToken();
        $runner = str_starts_with($plain, 'tfr_') ? $this->context->runAsSystem(fn () => ScanRunner::where('token_hash', hash('sha256', $plain))->first()) : null;
        if (! $runner || ! $runner->isActive()) {
            abort(response()->json(['message' => 'Token de runner no válido o revocado.'], 401));
        }
        $this->context->runAsSystem(fn () => $runner->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip(), 'version' => Str::limit((string) $request->header('X-Runner-Version', ''), 20, '') ?: $runner->version])->save());

        return $runner;
    }

    private function ownJob(Request $request, int $job): ScanJob
    {
        $runner = $this->runner($request);
        $model = $this->context->runAsSystem(fn () => ScanJob::find($job));
        if (! $model || $model->runner_id !== $runner->id || $model->status !== 'corriendo') {
            abort(response()->json(['message' => 'Ese trabajo no es de este runner o ya terminó.'], 404));
        }

        return $model;
    }
}
