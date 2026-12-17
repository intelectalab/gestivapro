<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Ops\PlatformMode;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * S46 (OPI-01) · Plataforma › General: modo de la instalación (uso interno o SaaS). Solo el superadministrador,
 * con el código del segundo factor, y queda en la bitácora. Cambiar el modo no borra ni cambia datos comerciales.
 */
class PlatformModeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => ['mode' => PlatformMode::mode(), 'modes' => PlatformMode::MODES]]);
    }

    public function update(Request $request, MfaService $mfa, OrgContext $context, OrgSettings $settings): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(array_keys(PlatformMode::MODES))]], ['mode.in' => 'Elige uso interno o SaaS.']);
        $code = (string) $request->input('code', '');
        if ($code === '') {
            return response()->json(['message' => 'Escribe el código de tu app autenticadora.', 'errors' => ['code' => ['Escribe el código de tu app autenticadora.']]], 422);
        }
        if (! $mfa->verifyLogin($request->user(), $code)) {
            $this->audit->record('platform.mode_mfa_failed', 'Código de segundo factor incorrecto al cambiar el modo de la instalación');

            return response()->json(['message' => 'El código del segundo factor no es correcto.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }

        $before = PlatformMode::mode();
        if ($before === $data['mode']) {
            return response()->json(['message' => 'La instalación ya estaba en '.mb_strtolower(PlatformMode::MODES[$before]).'.', 'data' => ['mode' => $before, 'modes' => PlatformMode::MODES]]);
        }

        PlatformMode::set($data['mode'], $request->user()->id);
        $this->audit->record('platform.mode', 'Cambió el modo de la instalación a '.mb_strtolower(PlatformMode::MODES[$data['mode']]), null, ['mode' => $before], ['mode' => $data['mode']]);

        // Las organizaciones internas dejan el módulo «Plan y pagos» apagado (no pagan nunca).
        if ($data['mode'] === PlatformMode::INTERNAL) {
            $ids = $context->runAsSystem(fn () => Organization::where('kind', 'interna')->pluck('id'));
            foreach ($ids as $orgId) {
                $context->runForOrg($orgId, fn () => $settings->put('modules', ['billing' => false], 'Apagó «Plan y pagos» por el modo de uso interno'));
            }
        }

        $message = $data['mode'] === PlatformMode::INTERNAL
            ? 'Listo: la instalación quedó en uso interno. El registro, los planes y los cobros se ocultaron; sus datos se conservan.'
            : 'Listo: la instalación quedó en modo SaaS. El registro, los planes y los cobros vuelven a verse como estaban.';

        return response()->json(['message' => $message, 'data' => ['mode' => $data['mode'], 'modes' => PlatformMode::MODES]]);
    }
}
