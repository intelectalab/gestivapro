<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Support\Mail\OrgMailer;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Crea (o promueve) al superadministrador sin escribir ninguna contraseña: le llega un correo
 * con un enlace para crearla. Al ingresar, el sistema le exige activar el segundo factor.
 */
class CreateSuperadmin extends Command
{
    protected $signature = 'tfa:superadmin {email : Correo del superadministrador} {--name= : Nombre visible} {--org=gsc : Organización donde también será Administrador (vacío = ninguna)}';

    protected $description = 'Crea el superadministrador y le envía el enlace para crear su contraseña';

    public function handle(OrgContext $context, OrgMailer $mailer): int
    {
        $email = Str::lower(trim($this->argument('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('El correo no es válido.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first() ?? new User(['email' => $email, 'name' => $this->option('name') ?: Str::before($email, '@')]);
        if (! $user->exists) {
            // Contraseña al azar que nadie conoce: la persona crea la suya con el enlace.
            $user->password = Str::password(40);
        }
        $user->forceFill(['is_platform_admin' => true, 'mfa_required' => true, 'status' => 'activo'])->save();

        if ($slug = $this->option('org')) {
            $context->runAsSystem(function () use ($slug, $user): void {
                $org = Organization::where('slug', $slug)->first();
                $role = $org ? Role::where('org_id', $org->id)->where('key', 'admin')->first() : null;
                if ($org && $role && ! Membership::where('org_id', $org->id)->where('user_id', $user->id)->exists()) {
                    Membership::forceCreate(['org_id' => $org->id, 'user_id' => $user->id, 'role_id' => $role->id, 'status' => 'activa']);
                }
            });
        }

        $token = Password::broker('invitaciones')->createToken($user);
        $url = rtrim(config('app.frontend_url'), '/').'/restablecer?token='.$token.'&email='.urlencode($user->email);
        $mailer->send($user->email, 'Crea tu contraseña de superadministrador', 'Bienvenido a Sello de Software', [
            'Te dieron acceso como superadministrador de la instalación.',
            'Crea tu contraseña con el botón. El enlace vence en 24 horas. Al ingresar, tendrás que activar el segundo factor.',
        ], 'Crear mi contraseña', $url);

        $this->info("Listo. Enviamos a {$email} el enlace para crear la contraseña.");

        return self::SUCCESS;
    }
}
