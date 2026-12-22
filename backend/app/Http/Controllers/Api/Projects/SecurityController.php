<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\AiVerification;
use App\Models\CiToken;
use App\Models\Finding;
use App\Models\Project;
use App\Models\Repository;
use App\Models\ScanJob;
use App\Models\ScanProfile;
use App\Models\ScanRunner;
use App\Models\SecAsset;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Billing\PlanLimits;
use App\Support\Delivery\DeliverySettings;
use App\Support\Network\PublicAddress;
use App\Support\Projects\Activities;
use App\Support\Reports\RunReport;
use App\Support\Security\Coverage;
use App\Support\Security\DomainVerifier;
use App\Support\Security\ScanIngest;
use App\Support\Security\Scanning;
use App\Support\Security\ServerScript;
use App\Support\Security\ServerSsh;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proyecto · Seguridad (S4): resumen, activos (con carta de autorización para DAST y archivo ZIP),
 * perfiles, escaneos (escanear ahora, subir resultados, cancelar, reintentar) y tokens del CI.
 * Ver: «Ver seguridad». Escanear o subir: «Lanzar escaneos». Activos, cartas, perfiles y tokens: «Administrar seguridad».
 */
class SecurityController extends ProjectBaseController
{
    public function summary(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $open = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN);
        $byPriority = (clone $open)->selectRaw('priority, count(*) as n')->groupBy('priority')->pluck('n', 'priority');
        $kev = (clone $open)->whereNotNull('cve')->whereIn('cve', fn ($q) => $q->select('cve')->from('vuln_intel')->where('kev', true))->count();
        $assets = SecAsset::where('project_id', $project->id)->where('active', true)->orderBy('id')->get();
        $last = ScanJob::whereIn('asset_id', $assets->pluck('id'))->where('status', 'terminado')->where('scope', '!=', 'revision')->orderByDesc('finished_at')->get()->unique('asset_id')->keyBy('asset_id');
        $openByAsset = (clone $open)->selectRaw('asset_id, count(*) as n')->groupBy('asset_id')->pluck('n', 'asset_id');

        return response()->json(['data' => [
            'open' => ['critica' => (int) ($byPriority['critica'] ?? 0), 'alta' => (int) ($byPriority['alta'] ?? 0), 'media' => (int) ($byPriority['media'] ?? 0), 'baja' => (int) ($byPriority['baja'] ?? 0)],
            'kev' => $kev,
            'last_scan_at' => $last->max('finished_at')?->toIso8601String(),
            'verified_month' => Finding::where('project_id', $project->id)->where('status', 'cerrado')->where('closed_at', '>=', now()->startOfMonth())->count(),
            'reopened' => Finding::where('project_id', $project->id)->where('reopened_count', '>', 0)->whereIn('status', Finding::OPEN)->count(),
            'overdue' => (clone $open)->whereDate('due_on', '<', today())->count(),
            'due_soon' => (clone $open)->whereBetween('due_on', [today()->toDateString(), today()->addDays(7)->toDateString()])->count(),
            'assets' => $assets->map(fn (SecAsset $a) => $this->assetRow($a) + [
                'open' => (int) ($openByAsset[$a->id] ?? 0),
                'last' => isset($last[$a->id]) ? $this->jobSummary($last[$a->id]) : null,
            ])->values(),
            'can' => $this->can($request, $project),
        ]]);
    }

    public function assets(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $assets = SecAsset::with('profile')->where('project_id', $project->id)->orderByDesc('active')->orderBy('id')->get();
        $openByAsset = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->selectRaw('asset_id, count(*) as n')->groupBy('asset_id')->pluck('n', 'asset_id');
        $last = ScanJob::whereIn('asset_id', $assets->pluck('id'))->whereIn('status', ['terminado', 'fallo'])->where('scope', '!=', 'revision')->orderByDesc('finished_at')->get()->unique('asset_id')->keyBy('asset_id');
        $repo = Repository::where('project_id', $project->id)->first();

        return response()->json(['data' => [
            'assets' => $assets->map(fn (SecAsset $a) => $this->assetRow($a) + [
                'open' => (int) ($openByAsset[$a->id] ?? 0),
                'last_scan_at' => isset($last[$a->id]) ? $last[$a->id]->finished_at?->toIso8601String() : null,
                'profile' => $a->profile ? $a->profile->only(['engines', 'schedule', 'run_hour', 'run_weekday', 'timeout_min', 'zap_mode']) : null,
            ])->values(),
            'repository' => $repo ? ['full_name' => $repo->fullName(), 'has_token' => $repo->hasToken()] : null,
            'can' => $this->can($request, $project),
        ]]);
    }

    public function storeAsset(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $data = $request->validate($this->assetRules(true));
        // S14-3: API y app móvil son de la cobertura ampliada (Empresa); nube, del escaneo de nube.
        $limits = app(PlanLimits::class);
        match ($data['kind']) {
            'api', 'movil' => $limits->assertAllows('coverage'),
            'nube' => $limits->assertAllows('cloud'),
            default => null,
        };
        $limits->assertCanAdd('assets');
        $data['ref'] = $this->checkRef($data['kind'], trim($data['ref']));
        if (SecAsset::where('project_id', $project->id)->where('kind', $data['kind'])->where('ref', $data['ref'])->where('active', true)->exists()) {
            return $this->fieldError('ref', 'Ese activo ya está registrado en el proyecto.');
        }

        $data['name'] = trim((string) ($data['name'] ?? '')) ?: Str::limit($data['ref'], 150, ''); // vacío = la referencia
        if ($data['kind'] === 'nube') {
            $data['meta'] = ['provider' => strtok($data['ref'], ':')];
        }
        $asset = SecAsset::create($data + ['project_id' => $project->id, 'created_by' => $request->user()->id]);
        if (in_array($asset->kind, SecAsset::NEEDS_LETTER, true)) {
            $asset->forceFill(['domain_token' => DomainVerifier::newToken()])->save(); // S26: código para verificar el dominio
        }
        // D-SRV-7: un servidor se revisa cada semana de fábrica (lunes 02:00); sin carta o sin verificar, el programador lo salta.
        $server = $asset->kind === 'servidor';
        ScanProfile::create(['asset_id' => $asset->id, 'engines' => Scanning::defaultEngines($asset->kind), 'schedule' => $server ? 'semanal' : 'manual', 'run_hour' => 2, 'run_weekday' => 1,
            'timeout_min' => $server ? 60 : (int) DeliverySettings::forOrg($project->org_id)['scan_timeout'], 'zap_mode' => 'pasivo']);
        $audit->record('security.asset', "Registró el activo {$asset->name} en {$project->key}", $asset);
        Activities::log($project, null, 'security.asset', "Registró el activo {$asset->name}");

        return response()->json(['data' => ['id' => $asset->id], 'message' => match (true) {
            $asset->kind === 'servidor' => 'Servidor registrado. Para revisarlo desde fuera '.($asset->letterRequired() ? 'sube la carta de autorización y ' : '').'verifica que es tuyo; desde dentro, usa «Acceso SSH» o «Script del servidor».',
            in_array($asset->kind, SecAsset::NEEDS_LETTER, true) => 'Activo registrado. Para usar ZAP sube la carta de autorización y verifica el dominio.',
            default => 'Activo registrado.',
        }], 201);
    }

    /** S26 (SEC-16): «Comprobar dominio» busca el código en el DNS TXT o en /.well-known/ del sitio. */
    public function verifyDomain(Project $project, int $asset, DomainVerifier $verifier, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if (! in_array($model->kind, SecAsset::NEEDS_LETTER, true)) {
            return response()->json(['message' => 'Solo los sitios web, las API y los servidores verifican su dominio.'], 422);
        }
        $result = $verifier->check($model);
        $audit->record('security.domain', ($result['ok'] ? 'Verificó el dominio de ' : 'Falló la verificación del dominio de ').$model->name, $model, null, $result);

        return response()->json([
            'data' => $result + ['domain' => $this->domainRow($model->fresh())],
            'message' => $result['ok'] ? 'Dominio verificado ('.($result['method'] === 'dns' ? 'registro DNS TXT' : 'archivo en /.well-known/').'). Se vuelve a revisar cada 30 días.' : 'No se pudo verificar: '.$result['error'].'.',
        ], $result['ok'] ? 200 : 422);
    }

    /** @return array<string, mixed>|null */
    private function domainRow(SecAsset $a): ?array
    {
        if (! in_array($a->kind, SecAsset::NEEDS_LETTER, true)) {
            return null;
        }

        return [
            'host' => DomainVerifier::host($a),
            'token' => $a->domain_token,
            'file' => ($a->kind === 'servidor' ? 'http(s)://' : 'https://').DomainVerifier::host($a).DomainVerifier::WELL_KNOWN,
            'verified' => $a->domain_verified_at !== null,
            'method' => $a->domain_method,
            'verified_at' => $a->domain_verified_at?->toIso8601String(),
            'checked_at' => $a->domain_checked_at?->toIso8601String(),
            'error' => $a->domain_error,
            'grace_until' => $a->domain_grace_until?->toDateString(),
            'allows_scan' => DomainVerifier::allowsScan($a),
        ];
    }

    public function updateAsset(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        $data = $request->validate($this->assetRules(false));
        $before = $model->only(array_keys($data));
        $model->update($data);
        $audit->record('security.asset', ($model->active ? 'Cambió' : 'Retiró').' el activo '.$model->name." en {$project->key}", $model, $before, $model->only(array_keys($data)));

        return response()->json(['message' => $model->active ? 'Activo guardado.' : 'Activo retirado: ya no se escanea y sus hallazgos se conservan.']);
    }

    /** Carta de autorización (PDF) para el escaneo dinámico de una dirección web. */
    public function uploadAuthorization(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if (! in_array($model->kind, SecAsset::NEEDS_LETTER, true)) {
            return response()->json(['message' => 'La carta de autorización solo se pide para direcciones web y API.'], 422);
        }
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after:today', 'before:'.now()->addYears(3)->toDateString()],
        ], ['file.max' => 'La carta no puede pasar de 10 MB.', 'expires_on.after' => 'La vigencia debe ser una fecha futura.', 'expires_on.before' => 'La vigencia no puede pasar de 3 años.']);

        $content = (string) file_get_contents($data['file']->getRealPath());
        // Se revisa el contenido, no la extensión: un PDF empieza con «%PDF-».
        if (! str_starts_with($content, '%PDF-')) {
            return $this->fieldError('file', 'El archivo no es un PDF.');
        }
        $sha = hash('sha256', $content);
        $path = "sec/{$model->org_id}/cartas/{$model->id}-{$sha}.pdf";
        Storage::disk('local')->put($path, $content);
        $model->forceFill(['auth_path' => $path, 'auth_sha256' => $sha, 'auth_expires_on' => $data['expires_on'], 'auth_uploaded_by' => $request->user()->id, 'auth_uploaded_at' => now()])->save();
        $audit->record('security.authorization', "Subió la carta de autorización de {$model->name} (vigente hasta {$model->auth_expires_on->format('d/m/Y')})", $model, null, ['sha256' => $sha, 'vigente_hasta' => $data['expires_on']]);

        return response()->json(['message' => 'Carta guardada. ZAP queda habilitado para este activo hasta el '.$model->auth_expires_on->format('d/m/Y').'.']);
    }

    public function downloadAuthorization(Project $project, int $asset): StreamedResponse|JsonResponse
    {
        $this->authorizeProject($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if (! $model->auth_path) {
            return response()->json(['message' => 'Este activo no tiene carta.'], 404);
        }

        return Storage::disk('local')->download($model->auth_path, "carta-{$model->id}.pdf", ['Content-Type' => 'application/pdf']);
    }

    /**
     * Archivo del activo: ZIP del código (50 MB), definición OpenAPI de una API (JSON o YAML, 5 MB) o
     * app móvil APK/IPA (150 MB, S13-2). Se revisa el contenido, no la extensión.
     */
    public function uploadZip(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if (! in_array($model->kind, SecAsset::WITH_FILE, true)) {
            return response()->json(['message' => 'Este tipo de activo no lleva archivo.'], 422);
        }
        [$maxKb, $label] = ['zip' => [51200, 'El ZIP no puede pasar de 50 MB.'], 'api' => [5120, 'La definición no puede pasar de 5 MB.'], 'movil' => [153600, 'La app no puede pasar de 150 MB.']][$model->kind];
        $request->validate(['file' => ['required', 'file', 'max:'.$maxKb]], ['file.max' => $label]);
        $upload = $request->file('file');
        $content = (string) file_get_contents($upload->getRealPath());
        $name = preg_replace('/[^\w .()-]/u', '_', mb_substr($upload->getClientOriginalName(), 0, 150)) ?: 'archivo';
        [$ext, $problem] = match ($model->kind) {
            'zip' => ['zip', str_starts_with($content, "PK\x03\x04") ? null : 'El archivo no es un ZIP.'],
            'api' => [str_starts_with(ltrim($content), '{') ? 'json' : 'yaml', preg_match('/^\s*["\']?(openapi|swagger)["\']?\s*:/m', $content) === 1 ? null : 'El archivo no es una definición OpenAPI (falta «openapi:» o «swagger:»).'],
            default => [str_ends_with(strtolower($name), '.ipa') ? 'ipa' : 'apk', str_starts_with($content, "PK\x03\x04") && (str_contains($content, 'AndroidManifest.xml') || str_contains($content, 'Payload/')) ? null : 'El archivo no es una app APK o IPA.'],
        };
        if ($problem) {
            return $this->fieldError('file', $problem);
        }
        $sha = hash('sha256', $content);
        $path = "sec/{$model->org_id}/{$model->kind}/{$model->id}-{$sha}.{$ext}";
        Storage::disk('local')->put($path, $content);
        if ($model->file_path && $model->file_path !== $path) {
            Storage::disk('local')->delete($model->file_path);
        }
        $model->forceFill(['file_path' => $path, 'file_sha256' => $sha, 'file_bytes' => strlen($content), 'meta' => array_merge($model->meta ?? [], ['file_name' => $name])])->save();
        $audit->record('security.file', "Subió el archivo {$name} de {$model->name}", $model, null, ['sha256' => $sha]);

        return response()->json(['message' => ['zip' => 'ZIP guardado.', 'api' => 'Definición OpenAPI guardada.', 'movil' => 'App guardada. Se analiza con MobSF y el archivo se borra al terminar el escaneo.'][$model->kind]]);
    }

    /**
     * S13 · Credenciales que el runner usa solo durante el escaneo: de solo lectura para la nube, o la
     * cabecera de sesión de un usuario de prueba para la API. Se guardan cifradas y no se vuelven a mostrar.
     */
    public function credentials(Request $request, Project $project, int $asset, AuditLogger $audit, MfaService $mfa): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if ($model->kind === 'servidor') {
            return $this->sshCredentials($request, $model, $audit, $mfa);
        }
        if (! in_array($model->kind, ['nube', 'api'], true)) {
            return response()->json(['message' => 'Solo los activos de nube, de API y los servidores guardan credenciales.'], 422);
        }
        if ($request->boolean('remove')) {
            $model->forceFill(['secret_encrypted' => null])->save();
            $audit->record('security.credentials', "Quitó las credenciales de {$model->name}", $model);

            return response()->json(['message' => 'Credenciales quitadas.']);
        }
        if ($model->kind === 'api') {
            $data = $request->validate(['auth_header' => ['required', 'string', 'max:2000', 'regex:/^[A-Za-z][A-Za-z0-9 ._~+\/=:-]*$/']], ['auth_header.regex' => 'Pega solo el valor de la cabecera, por ejemplo «Bearer eyJ…».']);
            $secret = $data['auth_header'];
        } else {
            $provider = $model->meta['provider'] ?? 'aws';
            $rules = match ($provider) {
                'azure' => ['tenant_id' => ['required', 'string', 'max:100'], 'client_id' => ['required', 'string', 'max:100'], 'client_secret' => ['required', 'string', 'max:500'], 'subscription_id' => ['nullable', 'string', 'max:100']],
                'gcp' => ['service_account_json' => ['required', 'string', 'max:20000', 'json']],
                default => ['access_key_id' => ['required', 'string', 'regex:/^A[A-Z0-9]{15,31}$/'], 'secret_access_key' => ['required', 'string', 'min:20', 'max:200']],
            };
            $secret = (string) json_encode($request->validate($rules, ['access_key_id.regex' => 'El identificador de acceso de AWS empieza con A y tiene letras mayúsculas y números.']));
        }
        $model->forceFill(['secret_encrypted' => Crypt::encryptString($secret)])->save();
        $audit->record('security.credentials', "Guardó las credenciales de {$model->name} (cifradas)", $model);

        return response()->json(['message' => $model->kind === 'nube' ? 'Credenciales guardadas y cifradas. En el primer escaneo se comprueba que sean de solo lectura.' : 'Usuario de prueba guardado (cifrado). ZAP lo usa en las rutas con sesión.']);
    }

    /** S13 · Resumen de cobertura ampliada del proyecto. */
    public function coverage(Project $project, Coverage $coverage): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');

        return response()->json(['data' => $coverage->summary($project)]);
    }

    public function updateProfile(Request $request, Project $project, int $asset): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        $data = $request->validate([
            'engines' => ['required', 'array', 'min:1'],
            'engines.*' => [Rule::in(Scanning::enginesFor($model->kind))],
            'schedule' => ['required', Rule::in(['manual', 'diario', 'semanal'])],
            'run_hour' => ['required', 'integer', 'between:0,23'],
            'run_weekday' => ['nullable', 'integer', 'between:1,7'],
            'timeout_min' => ['required', Rule::in([15, 30, 60])],
            'zap_mode' => ['nullable', Rule::in(['pasivo', 'activo'])],
        ], ['engines.*.in' => 'Ese motor no aplica a este tipo de activo.']);

        ScanProfile::updateOrCreate(['asset_id' => $model->id], ['engines' => array_values(array_unique($data['engines'])), 'run_weekday' => $data['run_weekday'] ?? 1, 'zap_mode' => $data['zap_mode'] ?? 'pasivo'] + $data);
        Activities::log($project, null, 'security.profile', "Cambió el perfil de escaneo de {$model->name}");

        return response()->json(['message' => 'Perfil guardado.']);
    }

    public function jobs(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $jobs = ScanJob::with(['asset:id,name,kind', 'runner:id,name', 'requester:id,name'])->where('project_id', $project->id)->orderByDesc('queued_at')->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => [
            'jobs' => $jobs->map(fn (ScanJob $j) => $this->jobSummary($j) + [
                'asset' => $j->asset?->only(['id', 'name', 'kind']),
                'runner' => $j->runner?->name,
                'requested_by' => $j->requester?->name,
                'log' => $j->log,
            ])->values(),
            'can' => $this->can($request, $project),
        ]]);
    }

    /** S25 (SEC-17): comparación de un escaneo de rama o de pull request con la rama principal. */
    public function job(Project $project, int $job): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $model = ScanJob::with(['asset:id,name,kind,branch', 'runner:id,name'])->where('project_id', $project->id)->findOrFail($job);

        return response()->json(['data' => $this->jobSummary($model) + [
            'asset' => $model->asset?->only(['id', 'name', 'kind', 'branch']),
            'diff' => $model->branch_diff,
            // D-SSH-5: la consola en vivo lee la bitácora (comandos y respuestas, sin claves) mientras corre.
            'log' => $model->log,
            'runner' => $model->runner?->name,
        ]]);
    }

    /** PDF del resultado de un escaneo terminado, para mandarlo al encargado (queda en la bitácora con su huella). */
    public function report(Request $request, Project $project, int $job, RunReport $report, AuditLogger $audit): Response
    {
        $this->authorizeProject($project, 'sec_view');
        $model = ScanJob::where('project_id', $project->id)->findOrFail($job);
        if (! in_array($model->status, RunReport::SCAN_READY, true)) {
            return response()->json(['message' => 'El PDF sale cuando el escaneo termina bien.'], 422);
        }
        $files = RunReport::scanFiles($model);
        $part = (int) ($request->validate(['parte' => ['nullable', 'integer', 'min:1', "max:{$files}"]])['parte'] ?? 1);
        [$pdf, $sha] = $report->scan($model, $request->user(), $part);
        $audit->record('security.scan_report', "Descargó el PDF del escaneo #{$model->id} de {$project->key}".($files > 1 ? ", parte {$part} de {$files}" : '')." (SHA-256 {$sha})", $model, null, ['sha256' => $sha]);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.RunReport::fileName("escaneo-{$project->key}-{$model->id}", $part, $files).'"', 'X-Report-Sha256' => $sha]);
    }

    /**
     * D-SSH-1, D-SSH-2 y D-SSH-7 · Acceso SSH a un servidor: usuario propio (nunca root), llave o contraseña, cifrado.
     * Guardarlo o quitarlo pide el código del segundo factor (o, si la persona no lo tiene, la contraseña de su cuenta) y
     * queda en la bitácora.
     */
    private function sshCredentials(Request $request, SecAsset $model, AuditLogger $audit, MfaService $mfa): JsonResponse
    {
        $remove = $request->boolean('remove');
        $data = $remove ? $request->validate(ServerSsh::confirmRules())
            : $request->validate(ServerSsh::rules(), [
                'user.regex' => 'El usuario lleva letras minúsculas, números, guion o guion bajo (por ejemplo gestivapro).',
                'private_key.required_if' => 'Pega la llave privada.', 'password.required_if' => 'Escribe la contraseña.', 'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            ]);
        // Lo que está mal escrito se dice antes de pedir el código (así no se gasta).
        if (! $remove && in_array($data['user'], ServerSsh::FORBIDDEN_USERS, true)) {
            return $this->fieldError('user', 'No uses root ni un administrador: crea el usuario gestivapro (la revisión no necesita privilegios).');
        }
        if (! $remove && $data['method'] === 'llave' && ($problem = ServerSsh::keyProblem((string) $data['private_key']))) {
            return $this->fieldError('private_key', $problem);
        }
        $user = $request->user();
        if (! $user->hasMfaEnabled()) {
            if (blank($data['account_password'] ?? null)) {
                return $this->fieldError('account_password', 'Escribe la contraseña con la que entras a GestivaPro.');
            }
            if (! Hash::check($data['account_password'], $user->password)) {
                $audit->record('security.ssh_password_failed', "Contraseña de la cuenta incorrecta al cambiar el acceso SSH de {$model->name}", $model);

                return $this->fieldError('account_password', 'La contraseña de tu cuenta no es correcta.');
            }
        } elseif (blank($data['code'] ?? null)) {
            return $this->fieldError('code', 'Escribe el código de tu app autenticadora.');
        } elseif (! $mfa->verifyLogin($user, $data['code'])) {
            $audit->record('security.ssh_mfa_failed', "Código de segundo factor incorrecto al cambiar el acceso SSH de {$model->name}", $model);

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }
        if ($remove) {
            ServerSsh::remove($model);
            $audit->record('security.ssh', "Quitó el acceso SSH de {$model->name}", $model);

            return response()->json(['message' => 'Acceso SSH quitado.']);
        }
        ServerSsh::save($model, $data);
        $audit->record('security.ssh', "Guardó el acceso SSH de {$model->name} (usuario {$data['user']}, ".($data['method'] === 'llave' ? 'llave' : 'contraseña').', cifrado)', $model);

        return response()->json(['message' => 'Acceso guardado y cifrado. Ahora pulsa «Probar conexión» y confirma la huella del servidor.']);
    }

    /** D-SSH-3 · «Probar conexión»: el runner de servidores entra, anota la huella y quién es, sin correr nada más. */
    public function sshTest(Request $request, Project $project, int $asset, Scanning $scanning): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if ($model->kind !== 'servidor' || ! ServerSsh::hasAccess($model)) {
            return response()->json(['message' => 'Primero guarda el acceso SSH del servidor.'], 422);
        }
        $job = $scanning->queue($model, 'manual', $request->user(), ['ssh_prueba']);

        return response()->json(['data' => ['id' => $job->id], 'message' => 'Prueba de conexión en cola: mírala en la consola.'], 201);
    }

    /** D-SSH-3 · Confirmar la huella que vio la última prueba. */
    public function sshConfirm(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        $data = $request->validate(['fingerprint' => ['required', 'string', 'max:100']]);
        if ($model->kind !== 'servidor') {
            return response()->json(['message' => 'Solo los servidores tienen huella SSH.'], 422);
        }
        if ($problem = ServerSsh::confirm($model, $data['fingerprint'], $request->user()->name)) {
            return response()->json(['message' => $problem], 422);
        }
        $audit->record('security.ssh_host', "Confirmó la huella SSH de {$model->name} ({$data['fingerprint']})", $model);

        return response()->json(['message' => 'Huella confirmada. Si cambia, la revisión por SSH se detiene hasta que la vuelvas a confirmar.']);
    }

    /** D-SRV-2 · Script para revisar el servidor desde dentro. Lo baja quien administra la seguridad del proyecto. */
    public function serverScript(Project $project, int $asset): Response
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findAsset($project, $asset);
        if ($model->kind !== 'servidor') {
            return response()->json(['message' => 'El script es para activos de tipo servidor.'], 422);
        }

        return response(ServerScript::render($project, $model), 200, ['Content-Type' => 'text/x-shellscript; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"gestivapro-servidor-{$model->id}.sh\""]);
    }

    /** «Escanear ahora»: deja el trabajo en cola para un runner. */
    public function scanNow(Request $request, Project $project, Scanning $scanning): JsonResponse
    {
        $this->authorizeChange($project, 'sec_scan');
        $data = $request->validate(['asset_id' => ['required', 'integer']]);
        $asset = $this->findAsset($project, (int) $data['asset_id']);
        $job = $scanning->queue($asset, 'manual', $request->user());

        $waiting = ScanRunner::where('status', 'activo')->where(fn ($q) => $q->whereNull('org_id')->orWhere('org_id', $project->org_id))->exists();

        return response()->json(['data' => ['id' => $job->id], 'message' => $waiting ? 'Escaneo en cola: lo toma el próximo runner libre.' : 'Escaneo en cola, pero no hay runners registrados: corre cuando se instale uno (Plataforma › Runners).'], 201);
    }

    /** D-TAR: elimina un escaneo cancelado o fallido, con sus archivos. Los hallazgos del proyecto no cambian. */
    public function destroyJob(Project $project, int $job, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = ScanJob::where('project_id', $project->id)->findOrFail($job);
        if (! in_array($model->status, ['cancelado', 'fallo'], true)) {
            return response()->json(['message' => 'Solo se elimina un escaneo cancelado o que falló.'], 422);
        }
        if (AiVerification::where('scan_job_id', $model->id)->exists()) {
            return response()->json(['message' => 'Es parte de un análisis con IA: elimínalo desde Análisis con IA.'], 422);
        }
        $files = $model->artifacts()->pluck('path')->filter()->all();
        $audit->record('security.scan_delete', "Eliminó el escaneo #{$model->id} de {$project->key}", $model, ['status' => $model->status, 'engines' => $model->engines]);
        $model->delete();
        Storage::disk('local')->delete($files);

        return response()->json(['message' => 'Escaneo eliminado.']);
    }

    public function cancel(Project $project, int $job): JsonResponse
    {
        $this->authorizeChange($project, 'sec_scan');
        $model = ScanJob::where('project_id', $project->id)->findOrFail($job);
        if ($model->status !== 'en_cola') {
            return response()->json(['message' => 'Solo se cancela un escaneo que todavía está en cola.'], 422);
        }
        $model->appendLog('Cancelado por '.request()->user()->name);
        $model->forceFill(['status' => 'cancelado', 'finished_at' => now()])->save();

        return response()->json(['message' => 'Escaneo cancelado.']);
    }

    public function retry(Request $request, Project $project, int $job, Scanning $scanning): JsonResponse
    {
        $this->authorizeChange($project, 'sec_scan');
        $model = ScanJob::with('asset')->where('project_id', $project->id)->findOrFail($job);
        if (! in_array($model->status, ['fallo', 'cancelado'], true) || in_array($model->source, ['ci', 'subido'], true)) {
            return response()->json(['message' => 'Solo se reintenta un escaneo del runner que falló o se canceló.'], 422);
        }
        $scanning->queue($model->asset, 'manual', $request->user());

        return response()->json(['message' => 'Escaneo en cola otra vez.'], 201);
    }

    /** Subir archivos de resultados a mano (por ejemplo, de un escaneo hecho en otra máquina). */
    public function upload(Request $request, Project $project, ScanIngest $ingest): JsonResponse
    {
        $this->authorizeChange($project, 'sec_scan');
        $request->validate([
            'asset_id' => ['required', 'integer'],
            'files' => ['required', 'array', 'min:1', 'max:'.ScanIngest::MAX_FILES],
            'files.*' => ['file', 'max:'.(ScanIngest::MAX_BYTES / 1024)],
        ], ['files.max' => 'Se pueden subir hasta '.ScanIngest::MAX_FILES.' archivos a la vez.', 'files.*.max' => 'Cada archivo puede pesar hasta 20 MB.']);
        $asset = $this->findAsset($project, (int) $request->input('asset_id'));
        if (! $asset->active) {
            return response()->json(['message' => 'Ese activo está retirado.'], 422);
        }

        $job = ScanJob::create(['project_id' => $project->id, 'asset_id' => $asset->id, 'source' => 'subido', 'status' => 'procesando', 'requested_by' => $request->user()->id, 'queued_at' => now(), 'started_at' => now()]);
        $job->appendLog('Subido por '.$request->user()->name.' · '.count($request->file('files')).' archivo(s)');
        $job->save();
        $ingest->store($job, $request->file('files'));

        return response()->json(['data' => ['id' => $job->id], 'message' => 'Archivos recibidos. Se procesan en unos segundos.'], 202);
    }

    // ---------- Conectar CI ----------

    public function ci(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $manage = $this->projects->can($request->user(), $project, 'sec_manage');
        $lastCi = ScanJob::where('project_id', $project->id)->where('source', 'ci')->orderByDesc('queued_at')->first();

        return response()->json(['data' => [
            'url' => rtrim((string) config('app.url'), '/'),
            'project' => $project->key,
            'tokens' => $manage ? CiToken::with('creator:id,name')->where('project_id', $project->id)->orderByDesc('id')->get()->map(fn (CiToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'prefix' => $t->prefix,
                'expires_at' => $t->expires_at->toIso8601String(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'revoked' => $t->revoked_at !== null,
                'usable' => $t->isUsable(),
                'created_by' => $t->creator?->name,
            ])->values() : [],
            'last' => $lastCi ? $this->jobSummary($lastCi) + ['files' => $lastCi->artifacts()->count()] : null,
            'can' => $this->can($request, $project),
        ]]);
    }

    public function createToken(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']]);
        if (CiToken::where('project_id', $project->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count() >= 5) {
            return response()->json(['message' => 'Un proyecto puede tener hasta 5 tokens vigentes. Revoca alguno.'], 422);
        }
        $plain = 'tfc_'.Str::random(40);
        $token = CiToken::create(['project_id' => $project->id, 'name' => $data['name'], 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear(), 'created_by' => $request->user()->id]);
        $audit->record('security.ci_token', "Creó el token de CI «{$token->name}» ({$token->prefix}…) en {$project->key}", $token);

        return response()->json(['data' => ['token' => $plain], 'message' => 'Token creado. Cópialo ahora: no se vuelve a mostrar.'], 201);
    }

    public function revokeToken(Project $project, int $token, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = CiToken::where('project_id', $project->id)->findOrFail($token);
        $model->forceFill(['revoked_at' => now()])->save();
        $audit->record('security.ci_token_revoke', "Revocó el token de CI «{$model->name}» ({$model->prefix}…) en {$project->key}", $model);

        return response()->json(['message' => 'Token revocado: el CI ya no puede enviar resultados con él.']);
    }

    // ---------- Ayudantes ----------

    private function findAsset(Project $project, int $id): SecAsset
    {
        $asset = SecAsset::where('project_id', $project->id)->find($id);
        if (! $asset) {
            abort(response()->json(['message' => 'No encontramos ese activo.'], 404));
        }

        return $asset;
    }

    /** @return array<string, mixed> */
    private function assetRow(SecAsset $a): array
    {
        return [
            'id' => $a->id,
            'kind' => $a->kind,
            'name' => $a->name,
            'ref' => $a->ref,
            'branch' => $a->branch,
            'criticality' => $a->criticality,
            'environment' => $a->environment,
            'active' => $a->active,
            'internal' => in_array($a->kind, SecAsset::NEEDS_LETTER, true) && PublicAddress::scanTargetProblem($a->targetUrl(), false, false) !== null,
            'domain' => $this->domainRow($a),
            // D-CARTA: «required» = la organización pide la carta; «valid» = se puede revisar en cuanto a la carta.
            'authorization' => in_array($a->kind, SecAsset::NEEDS_LETTER, true) ? ['has' => $a->auth_path !== null, 'expires_on' => $a->auth_expires_on?->toDateString(), 'valid' => $a->letterOk(), 'required' => $a->letterRequired(), 'current' => $a->authorizationValid()] : null,
            'file' => in_array($a->kind, SecAsset::WITH_FILE, true) ? ['has' => $a->file_path !== null, 'bytes' => $a->file_bytes, 'sha256' => $a->file_sha256, 'name' => $a->meta['file_name'] ?? null] : null,
            'credentials' => in_array($a->kind, ['nube', 'api'], true) ? ['has' => $a->secret_encrypted !== null, 'provider' => $a->meta['provider'] ?? null] : null,
            // D-SSH: acceso al servidor (sin secretos) y su huella.
            'ssh' => ServerSsh::row($a),
        ];
    }

    /** @return array<string, mixed> */
    private function jobSummary(ScanJob $j): array
    {
        return [
            'id' => $j->id,
            'source' => $j->source,
            'status' => $j->status,
            // En cuántos PDF sale (hasta 1000 filas en cada uno); solo se cuenta de verdad si el resumen pasa de eso.
            'pdf_files' => ($j->summary['nuevos'] ?? 0) + ($j->summary['repetidos'] ?? 0) > RunReport::MAX_ROWS ? RunReport::scanFiles($j) : 1,
            'engines' => $j->engines ?? [],
            'zap_mode' => $j->zap_mode,
            'summary' => $j->summary,
            'error' => $j->error,
            'commit' => $j->commit_sha ? substr($j->commit_sha, 0, 7) : null,
            'branch' => $j->branch,
            'scope' => $j->scope,
            'pr' => $j->pr_number,
            'source_branch' => $j->source_branch,
            'queued_at' => $j->queued_at?->toIso8601String(),
            'started_at' => $j->started_at?->toIso8601String(),
            'finished_at' => $j->finished_at?->toIso8601String(),
            'duration_seconds' => $j->started_at && $j->finished_at ? (int) $j->started_at->diffInSeconds($j->finished_at) : null,
        ];
    }

    /** @return array<string, bool> */
    private function can(Request $request, Project $project): array
    {
        $open = ! $project->isArchived();

        return [
            'scan' => $open && $this->projects->can($request->user(), $project, 'sec_scan'),
            'manage' => $open && $this->projects->can($request->user(), $project, 'sec_manage'),
        ];
    }

    /** @return array<string, mixed> */
    private function assetRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'kind' => [$creating ? 'required' : 'prohibited', Rule::in(SecAsset::KINDS)],
            'name' => ['nullable', 'string', 'min:2', 'max:150'],
            'ref' => [$creating ? 'required' : 'prohibited', 'string', 'max:500'],
            'branch' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._\/-]+$/'],
            'criticality' => [$req, Rule::in(SecAsset::CRITICALITIES)],
            'environment' => ['nullable', Rule::in(SecAsset::ENVIRONMENTS)],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** Revisa la referencia según el tipo de activo y la deja en forma normal. */
    private function checkRef(string $kind, string $ref): string
    {
        $ok = match ($kind) {
            'repo' => preg_match('#^https://(github\.com|gitlab\.com|bitbucket\.org)/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+?(\.git)?/?$#', $ref) === 1,
            'url' => filter_var($ref, FILTER_VALIDATE_URL) !== false && in_array(parse_url($ref, PHP_URL_SCHEME), ['http', 'https'], true) && ! parse_url($ref, PHP_URL_USER),
            'image' => preg_match('#^[a-z0-9][a-z0-9._/-]*(:[A-Za-z0-9._-]{1,128})?(@sha256:[a-f0-9]{64})?$#', $ref) === 1,
            'zip' => preg_match('/^[\w .()-]{1,150}\.zip$/i', $ref) === 1,
            'api' => filter_var($ref, FILTER_VALIDATE_URL) !== false && parse_url($ref, PHP_URL_SCHEME) === 'https' && ! parse_url($ref, PHP_URL_USER),
            'movil' => preg_match('/^[\w .()-]{1,150}\.(apk|ipa)$/i', $ref) === 1,
            'nube' => preg_match('/^(aws|azure|gcp):[\w .:@-]{1,120}$/', $ref) === 1,
            // D-SRV-1: nombre del servidor o su IP, sin esquema, ruta ni puerto.
            'servidor' => filter_var(trim($ref, '[]'), FILTER_VALIDATE_IP) !== false || preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $ref) === 1,
        };
        // S25 (SEC-16): los sitios y API a escanear deben ser públicos (nada de redes internas ni la metadata de la nube).
        if ($ok && in_array($kind, SecAsset::NEEDS_LETTER, true) && ($problem = PublicAddress::scanTargetProblem((new SecAsset(['kind' => $kind, 'ref' => strtolower(trim($ref, '[]'))]))->targetUrl()))) {
            $this->fieldError('ref', $problem, true);
        }
        if (! $ok) {
            $this->fieldError('ref', match ($kind) {
                'repo' => 'Escribe la dirección del repositorio, por ejemplo https://github.com/pcl/portal-pagos',
                'url' => 'Escribe una dirección web completa, por ejemplo https://qa.pagos-pcl.pe',
                'image' => 'Escribe la imagen y su etiqueta, por ejemplo pcl/api-pagos:2.4.0',
                'api' => 'Escribe la dirección base de la API con https, por ejemplo https://qa.pagos-pcl.pe/api',
                'movil' => 'Escribe el nombre del archivo, por ejemplo reservas-1.0.apk',
                'nube' => 'Escribe el proveedor y la cuenta, por ejemplo aws:123456789012',
                'servidor' => 'Escribe el nombre del servidor o su IP pública, sin https:// ni puerto, por ejemplo api.pagos-pcl.pe o 203.0.113.10',
                default => 'Escribe el nombre del archivo, por ejemplo entrega-v2.4.zip',
            }, true);
        }

        return match ($kind) {
            'repo' => preg_replace('#(\.git)?/?$#', '', $ref),
            'servidor' => strtolower(trim($ref, '[]')),
            default => rtrim($ref, '/'),
        };
    }

    private function fieldError(string $field, string $message, bool $abort = false): JsonResponse
    {
        $response = response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
        if ($abort) {
            abort($response);
        }

        return $response;
    }
}
