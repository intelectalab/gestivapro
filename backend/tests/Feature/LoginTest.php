<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\OrgSetting;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Ingreso, bloqueo, segundo factor, código por correo y recuperación de contraseña. */
class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const PASS = UserFactory::PASSWORD;

    public function test_a_member_of_one_organization_logs_in_and_enters_it(): void
    {
        $org = $this->makeOrg('andina');
        $this->asSystem(fn () => $this->setAccess($org->id, ['email_code' => 'off']));
        $user = $this->makeMember($org, 'usuario');

        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => self::PASS])
            ->assertOk()->assertJsonPath('data.step', 'done');

        $this->getJson('/api/auth/yo')->assertOk()
            ->assertJsonPath('data.organization.id', $org->id)
            ->assertJsonPath('data.role.key', 'usuario');
    }

    public function test_wrong_password_and_unknown_email_get_the_same_message(): void
    {
        $user = User::factory()->create();

        $wrong = $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => 'otra-clave-cualquiera'])->assertStatus(422)->json('errors.email.0');
        $unknown = $this->postJson('/api/auth/ingresar', ['email' => 'nadie@ejemplo.test', 'password' => 'otra-clave-cualquiera'])->assertStatus(422)->json('errors.email.0');

        $this->assertSame($wrong, $unknown);
    }

    public function test_after_five_failures_even_the_right_password_is_rejected(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => 'mala-'.$i]);
        }

        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => self::PASS])->assertStatus(423);
        $this->assertTrue($user->fresh()->isLocked());
    }

    public function test_an_unknown_email_also_gets_locked_so_accounts_cannot_be_discovered(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/ingresar', ['email' => 'fantasma@ejemplo.test', 'password' => 'mala-'.$i]);
        }

        $this->postJson('/api/auth/ingresar', ['email' => 'fantasma@ejemplo.test', 'password' => 'mala'])->assertStatus(423);
    }

    public function test_with_mfa_the_password_alone_is_not_enough(): void
    {
        $user = User::factory()->create();
        $mfa = app(MfaService::class);
        $secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($secret, intdiv(time(), 30)));

        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => self::PASS])->assertOk()->assertJsonPath('data.step', 'mfa');
        $this->getJson('/api/auth/yo')->assertUnauthorized();

        $this->postJson('/api/auth/segundo-factor', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/api/auth/segundo-factor', ['code' => Totp::code($secret, intdiv(time(), 30) + 1)])->assertOk();
        $this->getJson('/api/auth/yo')->assertOk();
    }

    public function test_a_recovery_code_works_only_once(): void
    {
        $user = User::factory()->create();
        $mfa = app(MfaService::class);
        $secret = $mfa->start($user);
        $codes = $mfa->enable($user, Totp::code($secret, intdiv(time(), 30)));

        $this->assertTrue($mfa->verifyLogin($user->fresh(), $codes[0]));
        $this->assertFalse($mfa->verifyLogin($user->fresh(), $codes[0]));
        $this->assertSame(7, $mfa->remainingRecoveryCodes($user->fresh()));
    }

    public function test_after_a_failure_the_login_asks_for_a_code_sent_by_email(): void
    {
        Mail::fake();
        $org = $this->makeOrg('andina');
        $user = $this->makeMember($org, 'usuario');

        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => 'equivocada-123']);
        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => self::PASS])->assertJsonPath('data.step', 'email_code');

        $code = null;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use (&$code, $user) {
            $code = $mail->code;

            return $mail->hasTo($user->email) && $code !== null;
        });

        $this->postJson('/api/auth/codigo-correo', ['code' => $code === '999999' ? '000000' : '999999'])->assertStatus(422);
        $this->postJson('/api/auth/codigo-correo', ['code' => $code])->assertOk();
        $this->getJson('/api/auth/yo')->assertOk();
    }

    public function test_password_recovery_answers_the_same_whether_the_email_exists_or_not(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $a = $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk()->json('message');
        $b = $this->postJson('/api/auth/recuperar', ['email' => 'nadie@ejemplo.test'])->assertOk()->json('message');

        $this->assertSame($a, $b);
        Mail::assertSentCount(1);
    }

    public function test_reset_rejects_common_passwords_and_accepts_strong_ones(): void
    {
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $user->email, 'password' => 'contraseña123', 'password_confirmation' => 'contraseña123'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $user->email, 'password' => 'Cielo-azul-de-Paracas-77', 'password_confirmation' => 'Cielo-azul-de-Paracas-77'])->assertOk();
        $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => $user->email, 'password' => 'Otra-clave-larga-segura-1', 'password_confirmation' => 'Otra-clave-larga-segura-1'])->assertStatus(422);
    }

    public function test_an_admin_must_enable_mfa_before_using_the_system(): void
    {
        $org = $this->makeOrg('andina');
        $admin = $this->makeMember($org, 'admin');

        $this->actingInOrg($admin, $org)->getJson('/api/org/usuarios')->assertStatus(403)->assertJsonPath('code', 'mfa_setup_required');
        $this->getJson('/api/auth/yo')->assertOk()->assertJsonPath('data.requires.mfa_setup', true);
    }

    public function test_a_forced_password_change_blocks_everything_else(): void
    {
        $org = $this->makeOrg('andina');
        $user = $this->makeMember($org, 'usuario', ['must_change_password' => true]);

        $this->actingInOrg($user, $org)->putJson('/api/cuenta/perfil', ['name' => 'X Y', 'theme' => 'claro'])->assertStatus(403)->assertJsonPath('code', 'password_change_required');

        $this->putJson('/api/cuenta/contrasena', ['current_password' => self::PASS, 'password' => 'Nueva-clave-del-Misti-9', 'password_confirmation' => 'Nueva-clave-del-Misti-9'])->assertOk();
        $this->putJson('/api/cuenta/perfil', ['name' => 'Luis Pérez', 'theme' => 'oscuro'])->assertOk();
    }

    private function setAccess(string $orgId, array $values): void
    {
        app(OrgContext::class)->runForOrg($orgId, fn () => OrgSetting::forceCreate(['org_id' => $orgId, 'key' => 'access', 'value' => array_merge(OrgSettings::DEFAULTS['access'], $values)]));
    }
}
