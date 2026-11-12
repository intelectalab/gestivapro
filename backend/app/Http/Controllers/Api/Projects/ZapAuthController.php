<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Project;
use App\Models\SecAsset;
use App\Models\ZapAuthProfile;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * S35 · ZAP con sesión iniciada (kit 1.8, SEC-21; RN-029). Perfil de acceso de un sitio con hasta 3 usuarios de prueba.
 * Ver: «Ver seguridad». Guardar y probar: «Administrar seguridad». Autorizar el escaneo activo en producción: «Administrar»
 * (el líder), con motivo, por 24 horas. Las credenciales nunca vuelven a la pantalla ni a la bitácora.
 * «Probar inicio de sesión» lo hace el runner DAST (aislado, que rechaza direcciones internas), nunca el servidor web.
 */
class ZapAuthController extends ProjectBaseController
{
    public function show(Request $request, Project $project, int $asset): JsonResponse
    {
        $this->authorizeProject($project, 'sec_view');
        $model = $this->findSite($project, $asset);
        $p = ZapAuthProfile::where('asset_id', $model->id)->first();

        return response()->json(['data' => [
            'profile' => $p ? $this->row($p) : null,
            'methods' => ZapAuthProfile::METHODS,
            'can' => ['manage' => ! $project->isArchived() && $this->projects->can($request->user(), $project, 'sec_manage'), 'authorize' => ! $project->isArchived() && $this->projects->can($request->user(), $project, 'manage')],
        ]]);
    }

    public function save(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findSite($project, $asset);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'method' => ['required', Rule::in(array_keys(ZapAuthProfile::METHODS))],
            'login_url' => ['nullable', 'required_if:method,form,json', 'url:https', 'max:500'],
            'login_body' => ['nullable', 'required_if:method,form,json', 'string', 'max:2000'],
            'logged_in_regex' => ['nullable', 'string', 'max:300'],
            'logged_out_regex' => ['nullable', 'string', 'max:300'],
            'check_path' => ['nullable', 'string', 'max:300', 'regex:/^\/[^\s]*$/'],
            'exclude_paths' => ['nullable', 'array', 'max:30'],
            'exclude_paths.*' => ['string', 'max:300'],
            'environment' => ['required', Rule::in(['pruebas', 'produccion'])],
            'users' => ['required', 'array', 'min:1', 'max:'.ZapAuthProfile::MAX_USERS],
            'users.*.role' => ['required', 'string', 'min:2', 'max:60', 'distinct'],
            'users.*.username' => ['nullable', 'string', 'max:200'],
            'users.*.password' => ['nullable', 'string', 'max:500'],
            'users.*.value' => ['nullable', 'string', 'max:4000'],
        ], ['users.max' => 'Hasta 3 usuarios de prueba por sitio.', 'users.*.role.distinct' => 'Cada usuario de prueba debe tener un rol distinto.', 'login_url.url' => 'La dirección de inicio de sesión debe ser https.']);
        if (in_array($data['method'], ['form', 'json'], true) && (! str_contains((string) $data['login_body'], '{%username%}') || ! str_contains((string) $data['login_body'], '{%password%}'))) {
            return response()->json(['message' => 'El cuerpo del inicio de sesión debe llevar {%username%} y {%password%}.', 'errors' => ['login_body' => ['Faltan {%username%} y {%password%}.']]], 422);
        }
        if (in_array($data['method'], ['form', 'json'], true) && empty($data['logged_in_regex']) && empty($data['logged_out_regex'])) {
            return response()->json(['message' => 'Indica el texto que aparece con la sesión iniciada (o el que aparece al cerrarla), para saber si la sesión se pierde.'], 422);
        }
        foreach (['logged_in_regex', 'logged_out_regex'] as $k) {
            if (! empty($data[$k]) && @preg_match('~'.str_replace('~', '\~', $data[$k]).'~', '') === false) {
                return response()->json(['message' => 'El texto de sesión no es una expresión válida.', 'errors' => [$k => ['Expresión no válida.']]], 422);
            }
        }
        // Revisión de seguridad: el inicio de sesión debe ser del mismo sitio (o un subdominio); si no, alguien podría
        // mandar las contraseñas guardadas a otro servidor.
        if (! empty($data['login_url']) && ! self::sameSite((string) $data['login_url'], (string) $model->ref)) {
            return response()->json(['message' => 'La dirección de inicio de sesión debe ser del mismo sitio que el activo (o un subdominio).', 'errors' => ['login_url' => ['Debe ser del mismo sitio.']]], 422);
        }
        $p = ZapAuthProfile::firstOrNew(['asset_id' => $model->id]);
        if ($p->exists && $p->environment === 'produccion' && $data['environment'] !== 'produccion' && ! $this->projects->can($request->user(), $project, 'manage')) {
            return response()->json(['message' => 'Solo el líder puede indicar que el sitio ya no es de producción.'], 403);
        }
        // Si cambia el método o la dirección del inicio de sesión, las contraseñas guardadas no se reutilizan.
        $old = $p->exists && $p->method === $data['method'] && $p->login_url === ($data['login_url'] ?? null) ? $p->users() : [];
        $users = [];
        foreach ($data['users'] as $i => $u) {
            $prev = collect($old)->firstWhere('role', $u['role']) ?? ($old[$i] ?? []);
            $row = ['role' => $u['role']];
            if (in_array($data['method'], ['form', 'json'], true)) {
                $row['username'] = (string) ($u['username'] ?? '');
                $row['password'] = ($u['password'] ?? '') !== '' ? $u['password'] : ($prev['password'] ?? '');
                if ($row['username'] === '' || $row['password'] === '') {
                    return response()->json(['message' => "Falta el usuario o la contraseña del rol «{$u['role']}»."], 422);
                }
            } else {
                $row['value'] = ($u['value'] ?? '') !== '' ? $u['value'] : ($prev['value'] ?? '');
                if ($row['value'] === '') {
                    return response()->json(['message' => "Falta el valor de la cabecera o cookie del rol «{$u['role']}»."], 422);
                }
            }
            $users[] = $row;
        }
        $p->fill(array_intersect_key($data, array_flip(['enabled', 'method', 'login_url', 'login_body', 'logged_in_regex', 'logged_out_regex', 'check_path', 'exclude_paths', 'environment'])) + ['updated_by' => $request->user()->id]);
        $p->setUsers($users);
        // «Probar inicio de sesión antes de guardar»: cada cambio vuelve a probarse en el runner antes de usarse.
        $p->forceFill(['test_status' => 'en_prueba', 'test_detail' => null, 'active_authorized_until' => null, 'active_authorized_by' => null, 'active_reason' => null])->save();
        $audit->record('security.zap_auth', "Guardó el perfil de acceso de ZAP de {$model->name} (".count($users).' usuario(s) de prueba, cifrados)', $model, null, ['metodo' => $p->method, 'roles' => array_column($users, 'role'), 'entorno' => $p->environment]);

        return response()->json(['message' => 'Perfil de acceso guardado. El runner prueba el inicio de sesión; ZAP lo usa cuando la prueba pasa.', 'data' => $this->row($p)]);
    }

    public function test(Project $project, int $asset): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $p = ZapAuthProfile::where('asset_id', $this->findSite($project, $asset)->id)->firstOrFail();
        $p->forceFill(['test_status' => 'en_prueba', 'test_detail' => null])->save();

        return response()->json(['message' => 'El runner DAST probará el inicio de sesión en unos segundos.']);
    }

    /** S35-2: en producción, el escaneo activo con sesión lo autoriza el líder con motivo, por 24 horas. */
    public function authorizeActive(Request $request, Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->findSite($project, $asset);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']]);
        $p = ZapAuthProfile::where('asset_id', $model->id)->firstOrFail();
        $p->forceFill(['active_authorized_until' => now()->addDay(), 'active_authorized_by' => $request->user()->id, 'active_reason' => $data['reason']])->save();
        $audit->record('security.zap_active_authorized', "Autorizó por 24 horas el escaneo activo con sesión en producción de {$model->name}: {$data['reason']}", $model);

        return response()->json(['message' => 'Escaneo activo con sesión autorizado por 24 horas.']);
    }

    public function destroy(Project $project, int $asset, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'sec_manage');
        $model = $this->findSite($project, $asset);
        ZapAuthProfile::where('asset_id', $model->id)->delete();
        $audit->record('security.zap_auth', "Quitó el perfil de acceso de ZAP de {$model->name}", $model);

        return response()->json(['message' => 'Perfil de acceso quitado: ZAP vuelve a escanear sin sesión.']);
    }

    /** ¿La dirección es del mismo sitio que el activo (mismo nombre o un subdominio, siempre https)? */
    public static function sameSite(string $url, string $assetRef): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $site = strtolower((string) parse_url($assetRef, PHP_URL_HOST));
        if ($host === '' || $site === '' || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }
        $base = preg_replace('/^www\./', '', $site);

        return $host === $site || $host === $base || str_ends_with($host, '.'.$base);
    }

    /** @return array<string, mixed> */
    private function row(ZapAuthProfile $p): array
    {
        return $p->only(['enabled', 'method', 'login_url', 'login_body', 'logged_in_regex', 'logged_out_regex', 'check_path', 'environment', 'test_status', 'test_detail', 'active_reason']) + [
            'exclude_paths' => $p->exclude_paths ?? [], 'users' => $p->publicUsers(), 'tested_at' => $p->tested_at?->toIso8601String(), 'active_authorized_until' => $p->active_authorized_until?->toIso8601String(),
        ];
    }

    private function findSite(Project $project, int $id): SecAsset
    {
        $asset = SecAsset::where('project_id', $project->id)->where('kind', 'url')->find($id);
        if (! $asset) {
            abort(response()->json(['message' => 'No encontramos ese sitio web.'], 404));
        }

        return $asset;
    }
}
