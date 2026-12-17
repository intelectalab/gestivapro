<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\Project;
use App\Models\User;
use App\Models\UserMfa;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Cuentas de prueba sin segundo factor (tfa:usuarios-prueba): entran solo con contraseña y no ven nada fuera de «Pruebas QA». */
class TestAccountsTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    private string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = storage_path('framework/testing/accesos-pruebas-'.uniqid().'.txt');
        $this->env = storage_path('framework/testing/env-'.uniqid());
        File::put($this->env, "APP_NAME=GestivaPro\n");
        config(['auth.test_accounts' => ['admin' => null, 'cliente' => null]]);
    }

    protected function tearDown(): void
    {
        File::delete([$this->file, $this->env]);
        parent::tearDown();
    }

    /** @return array<string, string> correo => contraseña, leídas del archivo que deja el comando */
    private function runCommand(): array
    {
        $this->artisan('tfa:usuarios-prueba', ['--archivo' => $this->file, '--env' => $this->env])->assertSuccessful();
        preg_match_all('/: (\S+@pruebas-qa\.test) \/ (\S+)/', File::get($this->file), $m);

        return array_combine($m[1], $m[2]);
    }

    private function logIn(string $email, string $password): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/auth/ingresar', ['email' => $email, 'password' => $password])
            ->assertOk()->assertJsonPath('data.step', 'done');
    }

    public function test_the_admin_and_the_client_log_in_with_the_password_alone(): void
    {
        $passwords = $this->runCommand();

        $this->assertSame(['admin@pruebas-qa.test', 'cliente@pruebas-qa.test'], array_keys($passwords));

        $this->logIn('admin@pruebas-qa.test', $passwords['admin@pruebas-qa.test']);
        $this->getJson('/api/auth/yo')->assertOk()->assertJsonPath('data.role.key', 'admin')->assertJsonPath('data.requires.mfa_setup', false);

        $this->logIn('cliente@pruebas-qa.test', $passwords['cliente@pruebas-qa.test']);
        $this->getJson('/api/auth/yo')->assertOk()->assertJsonPath('data.role.key', 'usuario');
    }

    public function test_the_client_sees_its_two_projects_and_the_published_audit_only(): void
    {
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'admin');
        $this->asSystem(fn () => Project::forceCreate(['org_id' => $other->id, 'key' => 'AJE', 'name' => 'Proyecto ajeno', 'methodology' => 'scrum', 'lead_id' => $outsider->id, 'created_by' => $outsider->id]));
        $passwords = $this->runCommand();

        $this->logIn('cliente@pruebas-qa.test', $passwords['cliente@pruebas-qa.test']);
        $keys = collect($this->getJson('/api/proyectos')->assertOk()->json('data'))->pluck('key')->sort()->values()->all();
        $this->assertSame(['QAA', 'QAO'], $keys);
        $this->getJson('/api/proyectos/AJE')->assertNotFound();

        $audits = $this->getJson('/api/portal')->assertOk()->json('data.audits');
        $this->assertSame(['AUD-QA-001'], collect($audits)->pluck('code')->all());
        $this->assertNotNull($audits[0]['report']);
    }

    public function test_other_organizations_keep_their_second_factor_rules(): void
    {
        $gsc = $this->makeOrg('gsc');
        $this->runCommand();

        $this->asSystem(function () use ($gsc): void {
            $this->assertNull(OrgSetting::where('org_id', $gsc->id)->where('key', 'access')->first());
            $qa = Organization::where('slug', 'pruebas-qa')->firstOrFail();
            $this->assertSame('optional', OrgSetting::where('org_id', $qa->id)->where('key', 'access')->first()->value['mfa']);
        });
        $this->assertSame(0, UserMfa::count());
        $admin = $this->makeMember($gsc, 'admin');
        $this->postJson('/api/auth/ingresar', ['email' => $admin->email, 'password' => UserFactory::PASSWORD])->assertOk();
        $this->getJson('/api/auth/yo')->assertOk()->assertJsonPath('data.requires.mfa_setup', true);
    }

    public function test_the_passwords_are_fixed_in_the_env_and_running_it_again_changes_nothing(): void
    {
        // Sin contraseñas en el .env: se generan una vez y se guardan ahí, sin tocar las demás líneas.
        $first = $this->runCommand();
        $env = File::get($this->env);
        $this->assertStringContainsString('APP_NAME=GestivaPro', $env);
        $this->assertStringContainsString('TFA_TEST_PASSWORD_ADMIN='.$first['admin@pruebas-qa.test'], $env);
        $this->assertStringContainsString('TFA_TEST_PASSWORD_CLIENTE='.$first['cliente@pruebas-qa.test'], $env);

        // Con las del .env (como al publicar o al volver a correrlo): las mismas, sin duplicar nada.
        config(['auth.test_accounts' => ['admin' => $first['admin@pruebas-qa.test'], 'cliente' => $first['cliente@pruebas-qa.test']]]);
        $second = $this->runCommand();
        $this->assertSame($first, $second);
        $this->assertSame($env, File::get($this->env), 'el .env no cambia');
        $this->asSystem(function (): void {
            $this->assertSame(1, Organization::where('slug', 'pruebas-qa')->count());
            $this->assertSame(2, Project::whereIn('key', ['QAO', 'QAA'])->count());
        });
        $this->logIn('admin@pruebas-qa.test', $first['admin@pruebas-qa.test']);
        $this->logIn('cliente@pruebas-qa.test', $first['cliente@pruebas-qa.test']);

        // Una contraseña puesta a mano en el .env manda.
        config(['auth.test_accounts.admin' => 'PruebasFija2026xyz']);
        $this->assertSame('PruebasFija2026xyz', $this->runCommand()['admin@pruebas-qa.test']);
    }

    public function test_the_reviewer_helper_account_cannot_log_in(): void
    {
        $this->runCommand();

        $this->assertSame('suspendido', $this->asSystem(fn () => User::where('email', 'revisor@pruebas-qa.test')->value('status')));
    }
}
