<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Auth\MfaService;
use App\Support\Auth\PasswordPolicy;
use App\Support\Auth\Sessions;
use App\Support\Auth\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Mi cuenta: perfil, tema, contraseña y segundo factor. */
class AccountController extends Controller
{
    public function __construct(private readonly Access $access, private readonly MfaService $mfa, private readonly AuditLogger $audit) {}

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'theme' => ['required', Rule::in(['claro', 'oscuro', 'auto'])],
        ]);
        $request->user()->update($data);

        return response()->json(['message' => 'Datos guardados.']);
    }

    /** Cambio de contraseña (también el obligatorio del primer ingreso). */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed'],
        ]);

        $validator = Validator::make([], []);
        if (! Hash::check($data['current_password'], $user->password)) {
            $validator->errors()->add('current_password', 'La contraseña actual no es correcta.');
        } elseif (Hash::check($data['password'], $user->password)) {
            $validator->errors()->add('password', 'La nueva contraseña debe ser distinta de la actual.');
        } else {
            PasswordPolicy::validate($validator, 'password', $data['password'], $this->access->policyFor($user)['min_length'], $user);
        }
        if ($validator->errors()->isNotEmpty()) {
            throw new ValidationException($validator);
        }

        $user->forceFill(['password' => $data['password'], 'password_changed_at' => now(), 'must_change_password' => false])->save();
        Sessions::closeAll($user->id, $request->session()->getId());
        $this->audit->record('account.password', 'Cambió su contraseña', $user);

        return response()->json(['message' => 'Contraseña cambiada. Se cerraron tus otras sesiones.']);
    }

    public function mfaStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'enabled' => $user->hasMfaEnabled(),
            'required' => $this->access->policyFor($user)['mfa_required'],
            'recovery_codes_left' => $this->mfa->remainingRecoveryCodes($user),
        ]]);
    }

    public function mfaStart(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasMfaEnabled()) {
            return response()->json(['message' => 'El segundo factor ya está activo.'], 409);
        }

        $secret = $this->mfa->start($user);

        return response()->json(['data' => [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri' => Totp::uri($secret, $user->email, config('app.name')),
        ]]);
    }

    public function mfaEnable(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $codes = $this->mfa->enable($request->user(), trim($data['code']));

        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'El código no coincide. Revisa que la hora de tu celular esté al día y escribe el código actual.']);
        }

        $this->audit->record('account.mfa_on', 'Activó el segundo factor', $request->user());

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function mfaRecoveryCodes(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $codes = $this->mfa->regenerateRecoveryCodes($request->user());
        $this->audit->record('account.mfa_codes', 'Generó nuevos códigos de recuperación', $request->user());

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function mfaDisable(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();

        if ($this->access->policyFor($user)['mfa_required']) {
            return response()->json(['message' => 'Tu organización exige el segundo factor para tu rol: no se puede desactivar.'], 403);
        }

        $this->mfa->disable($user);
        $this->audit->record('account.mfa_off', 'Desactivó el segundo factor', $user);

        return response()->json(['message' => 'Segundo factor desactivado.']);
    }
}
