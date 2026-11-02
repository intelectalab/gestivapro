<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\UserMfa;
use App\Support\Auth\Totp;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;

/**
 * Datos de demostración para probar en el navegador y tomar las capturas del manual.
 * Solo en local: la contraseña y la clave del segundo factor se leen de .env (DEMO_PASSWORD,
 * DEMO_TOTP_SECRET), así no quedan escritas en el código ni en los documentos.
 */
class DemoData extends Command
{
    protected $signature = 'tfa:demo {--produccion : En producción (S15-6): exige clave de 20+ caracteres y nadie de la demo es superadministrador}';

    protected $description = 'Crea organizaciones y personas de demostración (solo en local)';

    /** correo => [nombre, organización, rol, superadministrador] */
    public const PEOPLE = [
        'maximo@gsc.test' => ['Maximo Quispe', 'gsc', 'admin', true],
        'carla@gsc.test' => ['Carla Mendoza', 'gsc', 'lider_proyectos', false],
        'luis@gsc.test' => ['Luis Paredes', 'gsc', 'usuario', false],
        'rocio@gsc.test' => ['Rocío Quispe', 'gsc', 'usuario', false],
        'ricardo@gsc.test' => ['Ricardo Torres', 'gsc', 'revision', false],
        // S11: auditora, revisor de auditoría y cliente auditado (sus roles se dan en cada proyecto).
        'rosa@gsc.test' => ['Rosa Villanueva', 'gsc', 'usuario', false],
        'pedro@gsc.test' => ['Pedro Quiroz', 'gsc', 'usuario', false],
        'elena@gsc.test' => ['Elena Cárdenas', 'gsc', 'usuario', false],
        'admin@andina.test' => ['Lucía Ramos', 'comercial-andina', 'admin', false],
    ];

    public function handle(ProvisionOrganization $provision, OrgContext $context): int
    {
        // S15-6: en producción solo con --produccion; la clave y el secreto llegan por el entorno del comando (no van en .env).
        $production = (bool) $this->option('produccion');
        if (! $production && ! app()->environment('local', 'testing')) {
            $this->error('Solo se puede usar en el entorno local (en producción: --produccion, con clave y secreto propios).');

            return self::FAILURE;
        }

        $password = (string) env('DEMO_PASSWORD');
        $secret = strtoupper((string) env('DEMO_TOTP_SECRET'));
        if (strlen($password) < ($production ? 20 : 12) || preg_match('/^[A-Z2-7]{32}$/', $secret) !== 1) {
            $this->error('Falta DEMO_PASSWORD ('.($production ? 20 : 12).'+ caracteres) o DEMO_TOTP_SECRET (32 caracteres base32).');

            return self::FAILURE;
        }

        $context->runAsSystem(function () use ($provision, $password, $secret, $production): void {
            foreach (['gsc' => ['GRUPO DE SOLUCIONES CREATIVAS', 'interna'], 'comercial-andina' => ['Comercial Andina SAC', 'saas']] as $slug => [$name, $kind]) {
                if (! Organization::where('slug', $slug)->exists()) {
                    $provision->handle(['slug' => $slug, 'name' => $name, 'kind' => $kind]);
                }
            }
            $andina = Organization::where('slug', 'comercial-andina')->first();
            (OrgSetting::where('org_id', $andina->id)->where('key', 'appearance')->first() ?? new OrgSetting)
                ->forceFill(['org_id' => $andina->id, 'key' => 'appearance', 'value' => ['display_name' => 'Andina Proyectos', 'primary' => '#1D6B3A', 'accent' => '#F2994A']])->save();

            foreach (self::PEOPLE as $email => [$name, $slug, $roleKey, $root]) {
                $user = User::firstOrNew(['email' => $email]);
                // En producción nadie de la demo es superadministrador: el real se crea con tfa:superadmin.
                $root = $root && ! $production;
                $user->forceFill(['name' => $name, 'password' => $password, 'password_changed_at' => now(), 'is_platform_admin' => $root, 'mfa_required' => $root, 'status' => 'activo', 'failed_logins' => 0, 'locked_until' => null])->save();
                UserMfa::updateOrCreate(['user_id' => $user->id], ['secret_encrypted' => $secret, 'enabled_at' => now(), 'recovery_codes' => [], 'last_used_step' => null]);

                $org = Organization::where('slug', $slug)->first();
                $role = Role::where('org_id', $org->id)->where('key', $roleKey)->first();
                (Membership::where('org_id', $org->id)->where('user_id', $user->id)->first() ?? new Membership)
                    ->forceFill(['org_id' => $org->id, 'user_id' => $user->id, 'role_id' => $role->id, 'status' => 'activa'])->save();
            }
        });

        $gsc = Organization::where('slug', 'gsc')->first();
        $created = app(DemoProjects::class)->create($gsc);
        $context->runForOrg($gsc->id, fn () => app(DemoAudits::class)->create(User::where('email', 'carla@gsc.test')->firstOrFail()));
        $context->runForOrg($gsc->id, fn () => app(DemoAi::class)->create());
        $context->runForOrg($gsc->id, fn () => app(DemoCoverage::class)->create(User::where('email', 'carla@gsc.test')->firstOrFail()));
        app(DemoBilling::class)->create(); // S14: planes, pagos y comprobantes de prueba
        if ($created > 0) {
            // S5: avisos de plazos y entregas como los daría la revisión diaria.
            $this->callSilently('tfa:delivery-daily');
        }

        $this->info('Listo: '.count(self::PEOPLE)." personas de demostración en 2 organizaciones y {$created} proyectos nuevos. Todas usan la contraseña y la clave 2FA de .env.");
        $this->line('Código 2FA actual (vale 30 s): '.Totp::code($secret, intdiv(time(), 30)));

        return self::SUCCESS;
    }
}
