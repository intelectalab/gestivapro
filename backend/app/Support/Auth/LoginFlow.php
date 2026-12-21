<?php

namespace App\Support\Auth;

use App\Models\EmailLoginCode;
use App\Models\LoginAttempt;
use App\Models\User;
use App\Support\Mail\AccessMail;
use App\Support\Mail\Templates;
use App\Support\Notify\Notifier;
use App\Support\Ops\Incidents;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ingreso en pasos: contraseña → (código de la app | código por correo) → sesión.
 * El paso pendiente vive en la sesión, nunca en el navegador. Los mensajes no revelan si
 * un correo tiene cuenta, y el bloqueo por intentos aplica también a correos inexistentes.
 */
class LoginFlow
{
    private const PENDING = 'auth.pending';

    private const STEP_TRIES = 5;

    private const PENDING_MINUTES = 10;

    public function __construct(
        private readonly Access $access,
        private readonly MfaService $mfa,
        private readonly AccessMail $mailer,
        private readonly OrgContext $context,
    ) {}

    /**
     * @return array{step: string}
     */
    public function attempt(Request $request, string $email, string $password): array
    {
        $email = Str::lower(trim($email));
        $ipKey = 'login-ip|'.$request->ip();
        $lockKey = 'login-lock|'.sha1($email);

        if (RateLimiter::tooManyAttempts($ipKey, 30)) {
            Incidents::record('ip_bloqueada', 'alerta', 'Más de 30 intentos de ingreso en un minuto desde esta IP', $request->ip());
            $this->fail('Demasiados intentos desde este equipo. Espera '.$this->minutes(RateLimiter::availableIn($ipKey)).' y vuelve a intentar.', 429);
        }
        RateLimiter::hit($ipKey, 60);

        /** @var User|null $user */
        $user = User::where('email', $email)->first();
        $policy = $user ? $this->access->policyFor($user) : ['max_attempts' => 5, 'lock_minutes' => 15, 'email_code' => 'off'];

        if (RateLimiter::tooManyAttempts($lockKey, $policy['max_attempts'])) {
            $this->log($email, $user, $request, false, 'bloqueada');
            $this->fail('Por seguridad, el ingreso con este correo quedó bloqueado. Intenta de nuevo en '.$this->minutes(RateLimiter::availableIn($lockKey)).' o recupera tu contraseña.', 423);
        }

        // Con un correo inexistente también se compara un hash, para no delatarlo por el tiempo de respuesta.
        $valid = Hash::check($password, $user?->password ?? self::dummyHash());

        if (! $user || ! $valid || ! $user->isActive()) {
            RateLimiter::hit($lockKey, $policy['lock_minutes'] * 60);
            $this->registerFailure($user, $policy);
            $this->log($email, $user, $request, false, ! $user ? 'sin_cuenta' : (! $valid ? 'clave' : 'inactiva'));
            $this->fail('El correo o la contraseña no son correctos.');
        }

        $hadFailures = $user->failed_logins > 0;
        RateLimiter::clear($lockKey);

        $step = match (true) {
            $user->hasMfaEnabled() => 'mfa',
            $policy['email_code'] === 'always', $policy['email_code'] === 'on_failure' && $hadFailures => 'email_code',
            default => null,
        };

        if ($step === null) {
            $this->complete($request, $user);

            return ['step' => 'done'];
        }

        $request->session()->put(self::PENDING, ['user_id' => $user->id, 'step' => $step, 'tries' => 0, 'expires' => now()->addMinutes(self::PENDING_MINUTES)->timestamp]);

        if ($step === 'email_code') {
            $this->sendEmailCode($user);
        }

        return ['step' => $step];
    }

    /** Completa el paso del código de la app (o un código de recuperación). */
    public function verifyMfa(Request $request, string $code): void
    {
        $user = $this->pendingUser($request, 'mfa');

        if (! $this->mfa->verifyLogin($user, $code)) {
            $this->countStepFailure($request, 'El código no es correcto o ya venció. Revisa la hora de tu celular.');
        }

        $this->complete($request, $user);
    }

    public function verifyEmailCode(Request $request, string $code): void
    {
        $user = $this->pendingUser($request, 'email_code');
        $row = EmailLoginCode::where('user_id', $user->id)->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first();

        if (! $row || ! hash_equals($row->code_hash, $this->hashCode($code))) {
            $row?->increment('attempts');
            $this->countStepFailure($request, 'El código no es correcto o ya venció.');
        }

        $row->update(['used_at' => now()]);
        $this->complete($request, $user);
    }

    public function resendEmailCode(Request $request): void
    {
        $user = $this->pendingUser($request, 'email_code');
        $key = 'email-code-resend|'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $this->fail('Ya enviamos varios códigos. Espera unos minutos.', 429);
        }
        RateLimiter::hit($key, 600);
        $this->sendEmailCode($user);
    }

    public function pendingStep(Request $request): ?string
    {
        $pending = $request->session()->get(self::PENDING);

        return $pending && $pending['expires'] > now()->timestamp ? $pending['step'] : null;
    }

    private function complete(Request $request, User $user): void
    {
        $request->session()->forget(self::PENDING);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now()])->saveQuietly();
        // S5-10: aviso si entra desde una dirección que no usó en los últimos 90 días (y no es su primer ingreso).
        $successes = LoginAttempt::where('user_id', $user->id)->where('success', true)->where('created_at', '>=', now()->subDays(90));
        if ((clone $successes)->exists() && ! (clone $successes)->where('ip', $request->ip())->exists()) {
            app(Notifier::class)->accountAlert($user, 'new_device', 'Ingreso a tu cuenta desde un equipo o red nuevos', [
                'Alguien entró a tu cuenta el '.now()->format('d/m/Y H:i').' desde una dirección que no usabas.',
                'Si fuiste tú, no hagas nada. Si no, cambia tu contraseña y revisa tus sesiones en Mi cuenta.',
            ]);
        }
        $this->log($user->email, $user, $request, true, null);

        // Si pertenece a una sola organización activa, entra directo a ella.
        $orgs = $this->context->runAsSystem(fn () => $user->memberships()->where('status', 'activa')->whereHas('organization', fn ($q) => $q->where('status', 'activa'))->pluck('org_id'));
        if ($orgs->count() === 1) {
            $request->session()->put('org_id', $orgs->first());
        }
    }

    private function sendEmailCode(User $user): void
    {
        EmailLoginCode::where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $until = now()->addMinutes(10);
        EmailLoginCode::create(['user_id' => $user->id, 'code_hash' => $this->hashCode($code), 'expires_at' => $until]);

        $t = Templates::render('codigo', ['nombre' => $user->name, 'codigo' => $code], Templates::orgOf($user->id));
        // El código siempre va aparte. D-COR-3: 3 intentos seguidos, porque la persona está esperando.
        $this->mailer->later('codigo', ['to' => $user->email, 'subject' => $t['subject'], 'title' => 'Código de ingreso', 'lines' => $t['lines'], 'code' => $code], $until, 3);
    }

    private function pendingUser(Request $request, string $step): User
    {
        $pending = $request->session()->get(self::PENDING);

        if (! $pending || $pending['step'] !== $step || $pending['expires'] < now()->timestamp) {
            $request->session()->forget(self::PENDING);
            $this->fail('La verificación venció. Vuelve a ingresar tu correo y contraseña.', 409);
        }

        return User::findOrFail($pending['user_id']);
    }

    private function countStepFailure(Request $request, string $message): never
    {
        $pending = $request->session()->get(self::PENDING);
        $pending['tries']++;

        if ($pending['tries'] >= self::STEP_TRIES) {
            $request->session()->forget(self::PENDING);
            $this->fail('Demasiados códigos incorrectos. Vuelve a ingresar tu correo y contraseña.', 409);
        }

        $request->session()->put(self::PENDING, $pending);
        $this->fail($message, 422, 'code');
    }

    private function registerFailure(?User $user, array $policy): void
    {
        if (! $user) {
            return;
        }

        $failed = $user->failed_logins + 1;
        $data = ['failed_logins' => $failed];
        if ($failed >= $policy['max_attempts']) {
            $data['locked_until'] = now()->addMinutes($policy['lock_minutes']);
        }
        $user->forceFill($data)->saveQuietly();
        if ($failed === $policy['max_attempts']) {
            Incidents::record('cuenta_bloqueada', 'info', 'Cuenta '.preg_replace('/^(.).*(@.*)$/', '$1***$2', $user->email)." bloqueada tras {$failed} intentos fallidos", request()->ip(), null, 'cuenta:'.$user->id);
            app(Notifier::class)->accountAlert($user, 'account_locked', 'Tu cuenta se bloqueó por intentos fallidos', [
                "Hubo {$failed} intentos de ingreso con una contraseña incorrecta; el ingreso quedó bloqueado {$policy['lock_minutes']} minutos.",
                'Si no fuiste tú, cambia tu contraseña y activa el segundo factor en Mi cuenta.',
            ]);
        }
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', trim($code), (string) config('app.signing_key'));
    }

    private function log(string $email, ?User $user, Request $request, bool $success, ?string $reason): void
    {
        LoginAttempt::create(['email' => $email, 'user_id' => $user?->id, 'ip' => $request->ip(), 'success' => $success, 'reason' => $reason]);
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(40));
    }

    private function minutes(int $seconds): string
    {
        $m = max(1, (int) ceil($seconds / 60));

        return $m === 1 ? '1 minuto' : "{$m} minutos";
    }

    private function fail(string $message, int $status = 422, string $field = 'email'): never
    {
        throw ValidationException::withMessages([$field => $message])->status($status);
    }
}
