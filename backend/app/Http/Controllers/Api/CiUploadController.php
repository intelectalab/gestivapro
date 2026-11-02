<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CiToken;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Support\Security\ScanIngest;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * El CI envía aquí los resultados de sus escáneres (paso 1 de S4). Se autentica con el token de CI del
 * proyecto («Authorization: Bearer tfc_…»), que solo sirve para esto. El código nunca sale del CI:
 * solo llegan los archivos de resultados. Se responde enseguida y los archivos se procesan después.
 */
class CiUploadController extends Controller
{
    /** Reglas propias de Opengrep para que el CI escanee con las mismas reglas que el runner. */
    public function rules(Request $request, OrgContext $context): Response
    {
        if (! $this->token($request, $context)) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return response(file_get_contents(resource_path('security/taskflow-owasp.yml')), 200, ['Content-Type' => 'text/yaml; charset=UTF-8']);
    }

    public function __invoke(Request $request, OrgContext $context, ScanIngest $ingest): JsonResponse
    {
        $token = $this->token($request, $context);
        if (! $token) {
            return response()->json(['message' => 'Token de CI no válido, vencido o revocado.'], 401);
        }

        return $context->runForOrg($token->org_id, function () use ($request, $token, $ingest, $context): JsonResponse {
            $project = Project::find($token->project_id);
            if (! $project || $project->isArchived()) {
                return response()->json(['message' => 'El proyecto no recibe resultados (archivado o en la papelera).'], 403);
            }
            // S14: una cuenta en solo lectura no recibe resultados nuevos.
            if ($context->runAsSystem(fn () => Organization::find($token->org_id))?->isReadOnly()) {
                return response()->json(['message' => 'La cuenta de la organización está en solo lectura: no recibe resultados hasta regularizar el pago.'], 423);
            }
            // Si el CI dice a qué proyecto envía, debe coincidir con el del token.
            if ($request->filled('project') && strtoupper((string) $request->input('project')) !== $project->key) {
                return response()->json(['message' => 'Este token es de otro proyecto.'], 403);
            }

            $v = Validator::make($request->all(), [
                'asset' => ['nullable', 'string', 'max:500'],
                'commit' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{7,40}$/'],
                'branch' => ['nullable', 'string', 'max:120'],
                'files' => ['required', 'array', 'min:1', 'max:'.ScanIngest::MAX_FILES],
                'files.*' => ['file', 'max:'.(ScanIngest::MAX_BYTES / 1024)],
            ], ['files.required' => 'Envía al menos un archivo en «files[]».', 'files.max' => 'Hasta '.ScanIngest::MAX_FILES.' archivos por envío.', 'files.*.max' => 'Cada archivo puede pesar hasta 20 MB.']);
            if ($v->fails()) {
                return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
            }

            // El activo: el indicado (por su dirección o número) o el primer repositorio del proyecto.
            $ref = trim((string) $request->input('asset', ''));
            $asset = SecAsset::where('project_id', $project->id)->where('active', true)
                ->when($ref !== '', fn ($q) => ctype_digit($ref) ? $q->whereKey((int) $ref) : $q->where('ref', rtrim(preg_replace('/\.git$/', '', $ref) ?? $ref, '/')))
                ->when($ref === '', fn ($q) => $q->where('kind', 'repo'))
                ->orderBy('id')->first();
            if (! $asset) {
                return response()->json(['message' => $ref === '' ? 'El proyecto no tiene un activo de tipo repositorio: regístralo en Seguridad › Activos.' : 'No encontramos ese activo en el proyecto.'], 422);
            }

            $job = ScanJob::create(['project_id' => $project->id, 'asset_id' => $asset->id, 'source' => 'ci', 'status' => 'procesando', 'ci_token_id' => $token->id, 'commit_sha' => $request->input('commit') ? strtolower($request->input('commit')) : null, 'branch' => $request->input('branch'), 'queued_at' => now(), 'started_at' => now()]);
            $job->appendLog("Recibido del CI con el token {$token->prefix}… · ".count($request->file('files')).' archivo(s)');
            $job->save();
            $token->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->save();
            $ingest->store($job, $request->file('files'));

            return response()->json(['data' => ['scan' => $job->id], 'message' => 'Resultados recibidos.'], 202);
        });
    }

    private function token(Request $request, OrgContext $context): ?CiToken
    {
        $plain = (string) $request->bearerToken();
        $token = str_starts_with($plain, 'tfc_') ? $context->runAsSystem(fn () => CiToken::where('token_hash', hash('sha256', $plain))->first()) : null;

        return $token && $token->isUsable() ? $token : null;
    }
}
