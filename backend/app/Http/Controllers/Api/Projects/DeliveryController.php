<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\DeliveryCheck;
use App\Models\DeliveryOverride;
use App\Models\Project;
use App\Models\Version;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Delivery\Standard;
use App\Support\Notify\Notifier;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proyecto · Entrega · Estándar mínimo (S5-7 a S5-9): evaluación por versión, puntos manuales con
 * evidencia («Verificar entrega») y entrega forzada («Forzar entrega», motivo de 20 caracteres y 2FA).
 */
class DeliveryController extends ProjectBaseController
{
    private const MAX_FILE_KB = 10240;

    public function show(Request $request, Project $project, Standard $standard): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $versions = Version::where('project_id', $project->id)->whereIn('status', ['en_curso', 'planificada', 'liberada'])->orderByRaw("case status when 'en_curso' then 0 when 'planificada' then 1 else 2 end")->orderByDesc('release_on')->limit(20)->get();
        $versionId = $request->integer('version_id') ?: null;
        $version = $versionId ? $versions->firstWhere('id', $versionId) : null;
        if ($versionId && ! $version) {
            return response()->json(['message' => 'Esa versión no es de este proyecto.'], 404);
        }
        $user = $request->user();
        $open = ! $project->isArchived();

        return response()->json(['data' => $standard->evaluate($project, $version) + [
            'applies' => (bool) $project->apply_delivery_standard,
            'versions' => $versions->map(fn (Version $v) => ['id' => $v->id, 'name' => $v->name, 'status' => $v->status, 'release_on' => $v->release_on?->toDateString(), 'released_at' => $v->released_at?->toDateString()])->values(),
            'can' => [
                'check' => $open && $this->projects->can($user, $project, 'delivery_check'),
                'force' => $open && $this->projects->can($user, $project, 'delivery_force'),
            ],
            'mfa_enabled' => $user->mfa?->enabled_at !== null,
        ]]);
    }

    /** Marca un punto manual (o la parte manual de un mixto) con su evidencia, para una versión. */
    public function check(Request $request, Project $project, string $code, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_check');
        $item = Standard::item(strtoupper($code));
        if (! $item) {
            return response()->json(['message' => 'Ese punto no existe en el Estándar mínimo.'], 404);
        }
        if ($item['kind'] === 'auto') {
            return response()->json(['message' => 'Este punto se revisa solo con los escaneos y el CI.'], 422);
        }
        $data = $request->validate([
            'version_id' => ['required', 'integer'],
            'result' => ['required', Rule::in(['cumple', 'falla'])],
            'evidence' => ['required', 'string', 'min:10', 'max:2000'],
            'link' => ['nullable', 'url:https,http', 'max:500'],
            'file' => ['nullable', 'file', 'max:'.self::MAX_FILE_KB],
        ], [
            'evidence.required' => 'Describe la evidencia.',
            'evidence.min' => 'Describe la evidencia (al menos 10 caracteres).',
            'file.max' => 'El archivo no puede pasar de 10 MB.',
            'link.url' => 'El enlace no es una dirección válida.',
        ]);
        $version = $this->version($project, (int) $data['version_id']);
        if ($data['result'] === 'cumple' && empty($data['link']) && ! $request->hasFile('file') && ! DeliveryCheck::where('version_id', $version->id)->where('code', $item['code'])->whereNotNull('file_path')->exists()) {
            return response()->json(['message' => 'Agrega un enlace o un archivo (PDF o imagen) como evidencia.', 'errors' => ['link' => ['Agrega un enlace o un archivo como evidencia.']]], 422);
        }

        $check = DeliveryCheck::firstOrNew(['version_id' => $version->id, 'code' => $item['code']]);
        $check->fill(['project_id' => $project->id, 'result' => $data['result'], 'evidence' => trim($data['evidence']), 'link' => $data['link'] ?? null, 'checked_by' => $request->user()->id, 'checked_at' => now()]);
        if ($request->hasFile('file')) {
            $content = (string) file_get_contents($request->file('file')->getRealPath());
            $ext = $this->fileKind($content);
            if (! $ext) {
                return response()->json(['message' => 'La evidencia debe ser un PDF o una imagen (PNG o JPG).', 'errors' => ['file' => ['Debe ser PDF, PNG o JPG.']]], 422);
            }
            $sha = hash('sha256', $content);
            $path = "entrega/{$project->org_id}/{$version->id}/{$item['code']}-{$sha}.{$ext}";
            Storage::disk('local')->put($path, $content);
            $check->fill(['file_path' => $path, 'file_name' => mb_substr(basename(str_replace('\\', '/', $request->file('file')->getClientOriginalName())), 0, 150), 'file_sha256' => $sha]);
        }
        $check->save();
        $summary = "Marcó {$item['code']} como ".($data['result'] === 'cumple' ? 'cumple' : 'no cumple')." en la versión {$version->name}";
        $audit->record('delivery.check', "{$summary} ({$project->key})", $check, null, ['punto' => $item['code'], 'resultado' => $data['result'], 'sha256' => $check->file_sha256]);
        Activities::log($project, null, 'delivery.check', $summary);

        return response()->json(['message' => 'Punto guardado.']);
    }

    public function uncheck(Request $request, Project $project, string $code, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_check');
        $version = $this->version($project, $request->integer('version_id'));
        $check = DeliveryCheck::where('version_id', $version->id)->where('code', strtoupper($code))->first();
        if (! $check) {
            return response()->json(['message' => 'Ese punto no estaba marcado.'], 404);
        }
        $check->delete();
        $audit->record('delivery.check', "Quitó la evidencia de {$check->code} en la versión {$version->name} ({$project->key})", $check);

        return response()->json(['message' => 'Evidencia quitada: el punto vuelve a estar pendiente.']);
    }

    public function evidence(Request $request, Project $project, string $code): StreamedResponse|JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $version = $this->version($project, $request->integer('version_id'));
        $check = DeliveryCheck::where('version_id', $version->id)->where('code', strtoupper($code))->whereNotNull('file_path')->first();
        if (! $check) {
            return response()->json(['message' => 'Ese punto no tiene archivo.'], 404);
        }
        $ext = pathinfo($check->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($check->file_path, "evidencia-{$check->code}.{$ext}", ['Content-Type' => match ($ext) {
            'pdf' => 'application/pdf', 'png' => 'image/png', default => 'image/jpeg'
        }]);
    }

    /** Forzar la entrega con puntos pendientes: motivo, código del segundo factor y bitácora (S5-9). */
    public function force(Request $request, Project $project, Standard $standard, MfaService $mfa, AuditLogger $audit, Notifier $notifier): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_force');
        $data = $request->validate([
            'version_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:20', 'max:2000'],
            'code' => ['required', 'string', 'max:20'],
        ], ['reason.min' => 'El motivo debe tener al menos 20 caracteres.', 'reason.required' => 'Escribe el motivo.', 'code.required' => 'Escribe el código de tu app autenticadora.']);
        $version = $this->version($project, (int) $data['version_id']);
        $user = $request->user();
        if ($user->mfa?->enabled_at === null) {
            return response()->json(['message' => 'Para forzar una entrega activa el segundo factor en Mi cuenta.', 'errors' => ['code' => ['Activa el segundo factor en Mi cuenta.']]], 422);
        }
        if (! $mfa->verifyLogin($user, $data['code'])) {
            $audit->record('delivery.force_mfa_failed', "Código de segundo factor incorrecto al forzar la entrega {$version->name} ({$project->key})", $project);

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }
        $eval = $standard->evaluate($project, $version);
        if ($eval['light'] === 'verde' && $eval['blocking_count'] === 0) {
            return response()->json(['message' => 'No hace falta forzar: la versión cumple el Estándar mínimo.'], 422);
        }
        $pending = ['puntos' => $eval['blockers']->all(), 'hallazgos' => collect($eval['blocking_findings'])->pluck('id')->all()];
        $override = DeliveryOverride::create(['project_id' => $project->id, 'version_id' => $version->id, 'reason' => trim($data['reason']), 'pending' => $pending, 'user_id' => $user->id, 'user_name' => $user->publicName()]);
        $summary = "Forzó la entrega de la versión {$version->name} con ".count($pending['puntos']).' puntos pendientes y '.count($pending['hallazgos']).' hallazgos que bloquean';
        $audit->record('delivery.force', "{$summary} ({$project->key})", $override, null, ['motivo' => $override->reason] + $pending);
        Activities::log($project, null, 'lifecycle.force', "{$summary}. Motivo: {$override->reason}", $pending);
        $notifier->send(array_diff([...$notifier->projectLeads($project), ...$notifier->reviewers($project->org_id)], [$user->id]), 'delivery_forced', "{$user->name} forzó la entrega {$version->name} de {$project->name}", "/proyectos/{$project->key}/entrega", $project, false, "override:{$override->id}");

        return response()->json(['message' => "Entrega {$version->name} forzada y registrada en la bitácora."]);
    }

    private function version(Project $project, int $id): Version
    {
        $version = $id ? Version::where('project_id', $project->id)->find($id) : null;
        if (! $version) {
            abort(response()->json(['message' => 'Esa versión no es de este proyecto.'], 404));
        }

        return $version;
    }

    /** Se revisa el contenido, no la extensión. */
    private function fileKind(string $content): ?string
    {
        return match (true) {
            str_starts_with($content, '%PDF-') => 'pdf',
            str_starts_with($content, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($content, "\xFF\xD8\xFF") => 'jpg',
            default => null,
        };
    }
}
