<?php

namespace App\Console\Commands;

use App\Models\Audit;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\AuditStandardScope;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\SecAsset;
use App\Models\User;
use App\Models\UserMfa;
use App\Support\Audits\Audits;
use App\Support\Audits\ReportBuilder;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Projects\ProjectFactory;
use App\Support\Tenancy\OrgContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Cuentas de prueba sin segundo factor, para entrar rápido al probar: un administrador y un cliente
 * (cliente/observador en un proyecto y cliente auditado en otro, con una auditoría publicada).
 * Viven en su propia organización «Pruebas QA», con el segundo factor y el código por correo apagados,
 * para no bajar la seguridad de ninguna otra organización. Las contraseñas son FIJAS: salen del .env de la instalación
 * (TFA_TEST_PASSWORD_ADMIN y TFA_TEST_PASSWORD_CLIENTE); si faltan, se generan una sola vez y se guardan en ese .env, así
 * no cambian cada vez que se corre el comando o se publica. También quedan en un archivo (permisos 600); nunca salen por
 * pantalla ni van al repositorio.
 */
class TestAccounts extends Command
{
    protected $signature = 'tfa:usuarios-prueba
        {--produccion : Permite correrlo fuera del entorno local}
        {--archivo= : Dónde guardar las contraseñas (por defecto docs/accesos-pruebas.txt en local y storage/app/private/accesos-pruebas.txt en producción)}
        {--env= : .env donde se guardan las contraseñas que falten (por defecto el del backend)}';

    protected $description = 'Crea la organización «Pruebas QA» con un administrador y un cliente que entran sin segundo factor';

    public const ORG_SLUG = 'pruebas-qa';

    /** correo => [nombre, rol de organización, ¿se puede ingresar?] */
    /** Variable del .env con la contraseña fija de cada cuenta que entra. */
    public const ENV_KEYS = ['admin@pruebas-qa.test' => 'TFA_TEST_PASSWORD_ADMIN', 'cliente@pruebas-qa.test' => 'TFA_TEST_PASSWORD_CLIENTE'];

    public const PEOPLE = [
        'admin@pruebas-qa.test' => ['Administrador de pruebas', 'admin', true],
        'cliente@pruebas-qa.test' => ['Cliente de pruebas', 'usuario', true],
        // Revisor de la auditoría de ejemplo (debe ser otra persona que el auditor). Queda suspendido: no ingresa.
        'revisor@pruebas-qa.test' => ['Revisor de pruebas', 'usuario', false],
    ];

    public function handle(ProvisionOrganization $provision, OrgContext $context, ProjectFactory $factory, Audits $audits, ReportBuilder $builder): int
    {
        $production = (bool) $this->option('produccion');
        if (! $production && ! app()->environment('local', 'testing')) {
            $this->error('Solo se puede usar en el entorno local (fuera de él: --produccion).');

            return self::FAILURE;
        }

        $passwords = [];
        $created = [];
        $fixed = [];
        foreach (self::ENV_KEYS as $email => $envKey) {
            $value = (string) (config('auth.test_accounts.'.Str::before($email, '@')) ?? '');
            if ($value === '') {
                $value = Str::password(24, symbols: false);
                $created[$envKey] = $value;
            }
            $fixed[$email] = $value;
        }
        if ($created !== []) {
            self::saveToEnv((string) ($this->option('env') ?: base_path('.env')), $created);
        }
        $org = $context->runAsSystem(function () use ($provision, &$passwords, $fixed): Organization {
            $org = Organization::where('slug', self::ORG_SLUG)->first()
                ?? $provision->handle(['slug' => self::ORG_SLUG, 'name' => 'Pruebas QA', 'kind' => 'interna']);

            // Segundo factor opcional y sin código por correo: así estas cuentas entran solo con la contraseña.
            $access = OrgSetting::where('org_id', $org->id)->where('key', 'access')->first() ?? new OrgSetting;
            $access->forceFill(['org_id' => $org->id, 'key' => 'access', 'value' => array_merge($access->value ?? [], ['mfa' => 'optional', 'email_code' => 'off'])])->save();
            $look = OrgSetting::where('org_id', $org->id)->where('key', 'appearance')->first() ?? new OrgSetting;
            $look->forceFill(['org_id' => $org->id, 'key' => 'appearance', 'value' => array_merge($look->value ?? [], ['display_name' => 'Pruebas QA'])])->save();

            foreach (self::PEOPLE as $email => [$name, $roleKey, $canLogIn]) {
                // Las que entran usan su contraseña fija; el revisor (suspendido) una al azar que nadie conoce.
                $password = $fixed[$email] ?? Str::password(24, symbols: false);
                if ($canLogIn) {
                    $passwords[$email] = $password;
                }
                $user = User::firstOrNew(['email' => $email]);
                $user->forceFill([
                    'name' => $name, 'password' => $password, 'password_changed_at' => now(),
                    'is_platform_admin' => false, 'mfa_required' => false,
                    'status' => $canLogIn ? 'activo' : 'suspendido', 'failed_logins' => 0, 'locked_until' => null,
                ])->save();
                UserMfa::where('user_id', $user->id)->delete();

                $role = Role::where('org_id', $org->id)->where('scope', 'org')->where('key', $roleKey)->firstOrFail();
                (Membership::where('org_id', $org->id)->where('user_id', $user->id)->first() ?? new Membership)
                    ->forceFill(['org_id' => $org->id, 'user_id' => $user->id, 'role_id' => $role->id, 'status' => 'activa'])->save();
            }

            return $org;
        });

        $context->runForOrg($org->id, fn () => $this->sampleData($factory, $audits, $builder));

        $file = $this->option('archivo') ?: ($production ? storage_path('app/private/accesos-pruebas.txt') : dirname(base_path()).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'accesos-pruebas.txt');
        File::ensureDirectoryExists(dirname($file));
        $lines = ['Cuentas de prueba de GestivaPro (organización «Pruebas QA», sin segundo factor)', 'Generado: '.now()->format('d/m/Y H:i'), 'Dirección: '.config('app.url'), ''];
        foreach ($passwords as $email => $password) {
            $lines[] = self::PEOPLE[$email][0].': '.$email.' / '.$password;
        }
        $lines[] = '';
        $lines[] = 'Las contraseñas son fijas: están en el .env (TFA_TEST_PASSWORD_ADMIN y TFA_TEST_PASSWORD_CLIENTE) y no cambian al volver a correr el comando.';
        File::put($file, implode(PHP_EOL, $lines).PHP_EOL);
        @chmod($file, 0600);

        $this->info('Listo: organización «Pruebas QA» con '.implode(' y ', array_keys($passwords)).', sin segundo factor.');
        $this->line(($created === [] ? 'Contraseñas fijas del .env, sin cambios.' : 'Se crearon y guardaron en el .env: '.implode(', ', array_keys($created)).'.').' También están en: '.$file);

        return self::SUCCESS;
    }

    /**
     * Agrega o reemplaza variables en un .env sin tocar las demás líneas.
     *
     * @param  array<string, string>  $values
     */
    public static function saveToEnv(string $path, array $values): void
    {
        $text = File::exists($path) ? File::get($path) : '';
        foreach ($values as $key => $value) {
            $line = $key.'='.$value;
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            $text = preg_match($pattern, $text) ? (string) preg_replace($pattern, $line, $text) : rtrim($text, "\r\n").($text === '' ? '' : PHP_EOL).$line.PHP_EOL;
        }
        File::put($path, $text);
    }

    /** Un proyecto donde el cliente observa y otro donde es cliente auditado, con una auditoría publicada. */
    private function sampleData(ProjectFactory $factory, Audits $audits, ReportBuilder $builder): void
    {
        $admin = User::where('email', 'admin@pruebas-qa.test')->firstOrFail();
        $client = User::where('email', 'cliente@pruebas-qa.test')->firstOrFail();
        $reviewer = User::where('email', 'revisor@pruebas-qa.test')->firstOrFail();
        $roles = Role::where('scope', 'project')->pluck('id', 'key');

        $issues = [
            ['title' => 'Pantalla de ingreso', 'type_key' => 'historia', 'priority' => 'alta', 'points' => 3, 'acceptance_criteria' => [['text' => 'Ingresa con correo y contraseña']]],
            ['title' => 'Listado de clientes', 'type_key' => 'historia', 'priority' => 'media', 'points' => 5],
            ['title' => 'Corregir el mensaje de error al guardar', 'type_key' => 'bug', 'priority' => 'baja', 'points' => 1],
        ];
        $projects = [
            'QAO' => ['Proyecto de prueba (cliente observador)', 'cliente'],
            'QAA' => ['Proyecto de prueba (cliente auditado)', 'cliente_auditado'],
        ];
        foreach ($projects as $key => [$name, $clientRole]) {
            $project = Project::where('key', $key)->first()
                ?? $factory->create(['key' => $key, 'name' => $name, 'lifecycle' => 'agil', 'visibility' => 'privado', 'category' => 'cliente', 'client_name' => 'Cliente de pruebas'], config('projects.templates.scrum'), $admin, $issues);
            ProjectMember::firstOrCreate(['project_id' => $project->id, 'user_id' => $client->id], ['role_id' => $roles[$clientRole], 'added_by' => $admin->id]);
        }

        $project = Project::where('key', 'QAA')->firstOrFail();
        if (Audit::where('code', 'AUD-QA-001')->exists()) {
            return;
        }
        ProjectMember::firstOrCreate(['project_id' => $project->id, 'user_id' => $reviewer->id], ['role_id' => $roles['revisor_auditoria'], 'added_by' => $admin->id]);
        $asset = SecAsset::firstOrCreate(
            ['project_id' => $project->id, 'kind' => 'url', 'ref' => 'https://qa.pruebas.example.pe'],
            ['name' => 'https://qa.pruebas.example.pe', 'criticality' => 'media', 'environment' => 'qa', 'created_by' => $admin->id],
        );
        $audit = Audit::create([
            'project_id' => $project->id, 'code' => 'AUD-QA-001', 'title' => 'Auditoría de prueba', 'client_name' => 'Cliente de pruebas', 'provider_name' => 'Pruebas QA',
            'auditor_id' => $admin->id, 'reviewer_id' => $reviewer->id, 'status' => 'en_ejecucion', 'asset_ids' => [$asset->id], 'visible_to_client' => true,
            'scope' => 'Aplicación web de prueba.', 'out_of_scope' => 'Infraestructura; pruebas de carga.',
            'summary' => 'Auditoría de ejemplo para probar el portal del cliente. Los resultados no son reales.',
            'created_by' => $admin->id, 'started_at' => now()->subDays(5),
        ]);
        foreach (AuditStandard::whereNull('org_id')->where('code', 'OWASP10')->get() as $standard) {
            AuditStandardScope::create(['audit_id' => $audit->id, 'standard_id' => $standard->id, 'level' => null]);
        }
        foreach ($audits->controls($audit)->values() as $i => $control) {
            $result = $i % 5 === 4 ? 'parcial' : 'cumple';
            AuditResult::create([
                'audit_id' => $audit->id, 'control_id' => $control->id, 'result' => $result,
                'evidence' => $result === 'cumple' ? 'Revisado en el entorno de prueba.' : 'Se aplica solo en algunas pantallas (dato de ejemplo).',
                'evaluated_by' => $admin->id, 'evaluated_at' => now()->subDays(3),
            ]);
        }
        $builder->issue($audit->fresh(), $reviewer);
        $audit->update(['status' => 'emitida', 'submitted_at' => now()->subDay()]);
    }
}
