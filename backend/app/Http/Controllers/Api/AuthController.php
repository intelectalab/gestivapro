<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Auth\LoginFlow;
use App\Support\Auth\PasswordPolicy;
use App\Support\Auth\Sessions;
use App\Support\Mail\AccessMail;
use App\Support\Mail\Templates;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Ingreso, salida, sesión actual, elección de organización y recuperación de contraseña. */
class AuthController extends Controller
{
    public function __construct(private readonly LoginFlow $flow, private readonly OrgContext $context, private readonly Access $access) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:255']]);

        return response()->json(['data' => $this->flow->attempt($request, $data['email'], $data['password'])]);
    }

    public function mfa(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $this->flow->verifyMfa($request, $data['code']);

        return response()->json(['data' => ['step' => 'done']]);
    }

    public function emailCode(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $this->flow->verifyEmailCode($request, $data['code']);

        return response()->json(['data' => ['step' => 'done']]);
    }

    public function resendEmailCode(Request $request): JsonResponse
    {
        $this->flow->resendEmailCode($request);

        return response()->json(['message' => 'Te enviamos un código nuevo.']);
    }

    public function pending(Request $request): JsonResponse
    {
        return response()->json(['data' => ['step' => $this->flow->pendingStep($request)]]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /** Quién soy, en qué organización estoy, mi rol, permisos y lo que debo completar. */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $policy = $this->access->policyFor($user);
        $membership = $this->access->membership($user);

        $memberships = $this->context->runAsSystem(fn () => Membership::with(['organization', 'role'])
            ->where('user_id', $user->id)->where('status', 'activa')->get()
            ->filter(fn (Membership $m) => $m->organization?->status === 'activa')
            ->map(fn (Membership $m) => ['org_id' => $m->org_id, 'name' => $m->organization->name, 'kind' => $m->organization->kind, 'role' => $m->role->name])
            ->values());

        $passwordExpired = $policy['expire_days'] > 0 && ($user->password_changed_at === null || $user->password_changed_at->lt(now()->subDays($policy['expire_days'])));

        return response()->json(['data' => [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'theme' => $user->theme, 'is_platform_admin' => $user->is_platform_admin, 'mfa_enabled' => $user->hasMfaEnabled()],
            'organization' => $membership ? ['id' => $membership->org_id, 'name' => $this->context->runAsSystem(fn () => $membership->organization->name)] : null,
            'role' => $membership ? ['key' => $membership->role->key, 'name' => $membership->role->name] : null,
            'permissions' => $membership ? $membership->role->permissions->pluck('permission')->values() : [],
            'memberships' => $memberships,
            'requires' => [
                'password_change' => $user->must_change_password || $passwordExpired,
                'mfa_setup' => $policy['mfa_required'] && ! $user->hasMfaEnabled(),
                'org_choice' => $membership === null && $memberships->isNotEmpty(),
            ],
            'password_min_length' => $policy['min_length'],
        ]]);
    }

    public function chooseOrganization(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['org_id' => ['required', 'uuid']]);
        $user = $request->user();

        $allowed = $this->context->runAsSystem(fn () => Membership::where('org_id', $data['org_id'])->where('user_id', $user->id)->where('status', 'activa')
            ->whereHas('organization', fn ($q) => $q->where('status', 'activa'))->exists());

        if (! $allowed) {
            // Igual que si no existiera: no se confirma qué organizaciones hay.
            return response()->json(['message' => 'No perteneces a esa organización.'], 403);
        }

        $request->session()->put('org_id', $data['org_id']);
        $this->context->setOrg($data['org_id']);
        $audit->record('session.org', 'Ingresó a la organización');

        return response()->json(['message' => 'Organización elegida.']);
    }

    /** Siempre responde lo mismo, exista o no el correo. */
    public function forgot(Request $request, AccessMail $mailer): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $key = 'forgot|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'Demasiadas solicitudes. Espera unos minutos.'])->status(429);
        }
        RateLimiter::hit($key, 600);

        // D-COR-2: todo ocurre después de responder, así ni el mensaje ni la demora dicen si el correo tiene cuenta.
        defer(function () use ($data, $mailer): void {
            $user = User::where('email', strtolower(trim($data['email'])))->where('status', 'activo')->first();
            if (! $user) {
                return;
            }
            $until = now()->addMinutes((int) config('auth.passwords.users.expire'));
            $url = rtrim(config('app.frontend_url'), '/').'/restablecer?token='.Password::broker()->createToken($user).'&email='.urlencode($user->email);
            $t = Templates::render('recuperar', ['nombre' => $user->name, 'enlace' => $url], Templates::orgOf($user->id));
            // El enlace siempre va en el botón.
            $mailer->now('recuperar', ['to' => $user->email, 'subject' => $t['subject'], 'title' => 'Crea una nueva contraseña', 'lines' => $t['lines'], 'action' => 'Crear nueva contraseña', 'url' => $url], $until);
        });

        return response()->json(['message' => 'Si el correo tiene una cuenta, te enviaremos un enlace para crear una nueva contraseña. Suele llegar enseguida, pero puede tardar unos minutos.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'confirmed'],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        $validator = Validator::make([], []);
        PasswordPolicy::validate($validator, 'password', $data['password'], $user ? $this->access->policyFor($user)['min_length'] : 12, $user);
        if ($validator->errors()->isNotEmpty()) {
            throw new ValidationException($validator);
        }

        // Un superadministrador que todavía no ha entrado usa su invitación, que dura 24 horas (el resto, 60 minutos).
        $broker = $user?->is_platform_admin && $user->last_login_at === null ? 'invitaciones' : null;
        $status = Password::broker($broker)->reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'password_changed_at' => now(), 'must_change_password' => false, 'failed_logins' => 0, 'locked_until' => null])->save();
            RateLimiter::clear('login-lock|'.sha1($user->email));
            Sessions::closeAll($user->id);
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'El enlace no es válido o ya venció. Pide uno nuevo.']);
        }

        return response()->json(['message' => 'Contraseña actualizada. Ya puedes ingresar.']);
    }
}
