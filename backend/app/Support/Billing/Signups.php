<?php

namespace App\Support\Billing;

use App\Mail\NoticeMail;
use App\Models\LegalDocument;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrgConsent;
use App\Models\Role;
use App\Models\Signup;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Ops\PlatformMode;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registro público de una empresa (S14-1). Apagado de fábrica: lo enciende el superadministrador cuando
 * asesoría legal aprueba los textos. La organización recién se crea cuando la persona confirma su correo
 * (enlace de 24 horas); entonces empieza la prueba de 14 días (S14-2) y queda guardado qué versión de
 * cada texto legal aceptó.
 */
class Signups
{
    public const HOURS = 24;

    public const SETTING = 'signup';

    public function __construct(
        private readonly OrgContext $context,
        private readonly ProvisionOrganization $provision,
        private readonly AuditLogger $audit,
    ) {}

    public static function enabled(): bool
    {
        if (PlatformMode::isInternal()) {
            return false; // S46 (OPI-01)
        }
        $value = json_decode((string) DB::table('platform_settings')->where('key', self::SETTING)->value('value'), true) ?: [];

        return (bool) ($value['enabled'] ?? false);
    }

    public static function setEnabled(bool $enabled, int $userId): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => self::SETTING], ['value' => json_encode(['enabled' => $enabled]), 'updated_by' => $userId, 'updated_at' => now()]);
    }

    /** RUC peruano: 11 dígitos, prefijo de persona natural (10) o jurídica (20) y dígito verificador de SUNAT (módulo 11). */
    public static function validRuc(string $ruc): bool
    {
        if (! preg_match('/^(10|15|16|17|20)\d{9}$/', $ruc)) {
            return false;
        }
        $weights = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        foreach ($weights as $i => $w) {
            $sum += (int) $ruc[$i] * $w;
        }
        $check = 11 - ($sum % 11);
        $check = $check === 10 ? 0 : ($check === 11 ? 1 : $check);

        return $check === (int) $ruc[10];
    }

    public static function rucTaken(string $ruc): bool
    {
        return Organization::withTrashed()->where('ruc', $ruc)->exists();
    }

    /**
     * Guarda el registro y envía el enlace de confirmación. Si el correo ya tiene cuenta, se le avisa por
     * correo (la respuesta en pantalla es la misma: no se revela qué correos existen).
     *
     * @param  array{ruc: string, business_name: string, name: string, email: string, password: string}  $data
     * @param  array<string, string>  $accepted  versión aceptada de cada texto
     */
    public function register(array $data, array $accepted, ?string $ip): void
    {
        $email = Str::lower(trim($data['email']));
        if (User::where('email', $email)->exists()) {
            $this->send($email, 'Ya tienes una cuenta en GestivaPro', 'Ya tienes una cuenta', [
                'Alguien intentó registrar una empresa nueva con este correo, que ya tiene una cuenta.',
                'Si fuiste tú, ingresa con tu cuenta. Para crear otra organización escríbenos y te ayudamos.',
                'Si no fuiste tú, ignora este correo.',
            ], 'Ingresar', '/ingresar');

            return;
        }
        $token = Str::random(48);
        Signup::create([
            'token_hash' => hash('sha256', $token), 'ruc' => $data['ruc'], 'business_name' => trim($data['business_name']),
            'name' => trim($data['name']), 'email' => $email, 'password_hash' => Hash::make($data['password']),
            'accepted' => $accepted, 'ip' => $ip, 'expires_at' => now()->addHours(self::HOURS),
        ]);
        $this->send($email, 'Confirma tu cuenta de GestivaPro', 'Confirma tu correo', [
            "Hola, {$data['name']}. Para crear la cuenta de {$data['business_name']} confirma tu correo.",
            'El enlace vale '.self::HOURS.' horas y sirve una sola vez. Tu prueba gratuita de '.config('billing.trial_days').' días empieza al confirmar.',
        ], 'Confirmar mi correo', '/registro/confirmar?token='.$token);
    }

    /** Confirma el correo: crea la organización, la cuenta de administrador y empieza la prueba. */
    public function confirm(string $token): Organization
    {
        $signup = Signup::where('token_hash', hash('sha256', $token))->first();
        if (! $signup || $signup->confirmed_at || $signup->expires_at->isPast()) {
            throw ValidationException::withMessages(['token' => 'El enlace no es válido o ya venció. Regístrate otra vez.']);
        }
        if (self::rucTaken($signup->ruc)) {
            throw ValidationException::withMessages(['token' => 'Ese RUC ya tiene una cuenta. Pide a su administrador que te invite.']);
        }
        if (User::where('email', $signup->email)->exists()) {
            throw ValidationException::withMessages(['token' => 'Ese correo ya tiene una cuenta. Ingresa con ella.']);
        }

        return DB::transaction(function () use ($signup): Organization {
            $org = $this->provision->handle(['slug' => $this->slug($signup->business_name), 'name' => $signup->business_name, 'kind' => 'saas']);
            $org->forceFill(['ruc' => $signup->ruc, 'billing_name' => $signup->business_name, 'billing_email' => $signup->email])->save();

            $this->context->runForOrg($org->id, function () use ($signup, $org): void {
                $user = new User(['name' => $signup->name, 'email' => $signup->email, 'password' => $signup->password_hash]);
                $user->password_changed_at = now();
                $user->email_verified_at = now();
                $user->save();
                Membership::forceCreate(['org_id' => $org->id, 'user_id' => $user->id, 'role_id' => Role::where('key', 'admin')->firstOrFail()->id, 'status' => 'activa']);
                foreach ($signup->accepted as $kind => $version) {
                    OrgConsent::create(['user_id' => $user->id, 'kind' => $kind, 'version' => $version, 'ip' => $signup->ip, 'accepted_at' => $signup->created_at]);
                }
                $this->audit->record('billing.signup', "Registro público de {$org->name} (RUC {$org->ruc}); empieza la prueba hasta el ".$org->trial_ends_on->format('d/m/Y'), $org);
            });
            $signup->forceFill(['confirmed_at' => now(), 'password_hash' => null, 'org_id' => $org->id])->save();

            return $org;
        });
    }

    /** @return array<string, string> versión vigente de cada texto legal */
    public static function currentVersions(): array
    {
        return array_map(fn (LegalDocument $d) => $d->version, LegalDocument::current());
    }

    private function slug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 50, '') ?: 'organizacion';
        $slug = $base;
        for ($i = 2; Organization::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    private function send(string $to, string $subject, string $title, array $lines, string $action, string $path): void
    {
        Mail::to($to)->send(new NoticeMail($subject, $title, $lines, $action, rtrim((string) config('app.frontend_url'), '/').$path));
    }
}
