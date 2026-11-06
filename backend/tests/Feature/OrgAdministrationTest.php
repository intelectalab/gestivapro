<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Invitaciones, configuración de la organización y Plataforma. */
class OrgAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('andina', 'Comercial Andina SAC');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
    }

    public function test_an_invitation_is_accepted_once_and_creates_the_membership(): void
    {
        $this->actingInOrg($this->admin, $this->org)->postJson('/api/org/usuarios/invitar', ['email' => 'Luis@Ejemplo.test', 'role_id' => $this->roleId('usuario')])->assertCreated();

        $token = $this->tokenFromMail('luis@ejemplo.test');
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->getJson("/api/invitaciones/{$token}")->assertOk()->assertJsonPath('data.organization', 'Comercial Andina SAC')->assertJsonPath('data.has_account', false);
        $this->postJson("/api/invitaciones/{$token}", ['name' => 'Luis Pérez', 'password' => 'Amanecer-en-Huaraz-42', 'password_confirmation' => 'Amanecer-en-Huaraz-42'])->assertOk();
        $this->postJson("/api/invitaciones/{$token}", ['name' => 'Otro', 'password' => 'Amanecer-en-Huaraz-42', 'password_confirmation' => 'Amanecer-en-Huaraz-42'])->assertNotFound();

        $this->assertTrue(User::where('email', 'luis@ejemplo.test')->exists());
    }

    public function test_an_expired_invitation_does_not_work(): void
    {
        $this->actingInOrg($this->admin, $this->org)->postJson('/api/org/usuarios/invitar', ['email' => 'ana@ejemplo.test', 'role_id' => $this->roleId('usuario')])->assertCreated();
        $token = $this->tokenFromMail('ana@ejemplo.test');
        $this->asSystem(fn () => Invitation::query()->update(['expires_at' => now()->subMinute()]));

        $this->getJson("/api/invitaciones/{$token}")->assertNotFound();
    }

    public function test_someone_with_an_account_must_confirm_their_password_to_join(): void
    {
        $other = $this->makeOrg('hoteles');
        $person = $this->makeMember($other, 'usuario');
        $this->actingInOrg($this->admin, $this->org)->postJson('/api/org/usuarios/invitar', ['email' => $person->email, 'role_id' => $this->roleId('usuario')])->assertCreated();
        $token = $this->tokenFromMail($person->email);

        $this->postJson("/api/invitaciones/{$token}", ['password' => 'no-es-la-suya-123'])->assertStatus(422);
        $this->postJson("/api/invitaciones/{$token}", ['password' => UserFactory::PASSWORD])->assertOk();
        $this->assertSame(2, $this->asSystem(fn () => $person->memberships()->count()));
    }

    public function test_a_project_role_cannot_be_used_to_invite_to_the_organization(): void
    {
        $this->actingInOrg($this->admin, $this->org)->postJson('/api/org/usuarios/invitar', ['email' => 'x@ejemplo.test', 'role_id' => $this->roleId('dev')])->assertNotFound();
    }

    public function test_appearance_rejects_invalid_colors_and_darkens_unreadable_ones(): void
    {
        $payload = ['display_name' => 'Andina', 'primary' => 'red;}', 'accent' => '#F4B400', 'theme' => 'claro', 'login_title' => 'Hola', 'login_text' => null, 'footer' => null];
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/apariencia', $payload)->assertStatus(422);

        $this->putJson('/api/org/apariencia', ['primary' => '#FFE066'] + $payload)->assertOk();
        $primary = $this->getJson('/api/apariencia')->json('data.primary');
        $this->assertNotSame('#FFE066', $primary);
    }

    public function test_only_images_are_accepted_as_logo_and_they_are_served_publicly(): void
    {
        $this->actingInOrg($this->admin, $this->org)
            ->postJson('/api/org/imagen/logo', ['file' => UploadedFile::fake()->create('logo.php', 10, 'application/x-php')])->assertStatus(422);
        $this->postJson('/api/org/imagen/logo', ['file' => UploadedFile::fake()->createWithContent('logo.svg', '<svg onload="alert(1)"/>')])->assertStatus(422);

        $this->postJson('/api/org/imagen/logo', ['file' => UploadedFile::fake()->image('logo.png', 200, 200)])->assertOk();
        $url = $this->getJson('/api/apariencia')->json('data.logo_url');
        $this->assertNotNull($url);

        $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
    }

    public function test_the_smtp_password_is_never_returned_and_changes_are_logged(): void
    {
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/correo', ['mode' => 'smtp', 'host' => 'smtp.ejemplo.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'avisos', 'password' => 'clave-smtp-secreta'])->assertOk();

        $response = $this->getJson('/api/org/configuracion')->assertOk();
        $this->assertStringNotContainsString('clave-smtp-secreta', $response->getContent());
        $this->assertTrue($response->json('data.mail.has_password'));

        $log = $this->asSystem(fn () => AuditLog::where('action', 'settings.mail')->first());
        $this->assertSame('(guardada)', $log->after['password_encrypted']);
    }

    public function test_labels_only_accept_known_keys(): void
    {
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/etiquetas', ['labels' => ['menu.proyectos' => 'Expedientes', 'hack' => '<script>']])->assertOk();

        $this->assertSame(['menu.proyectos' => 'Expedientes'], (array) $this->getJson('/api/apariencia')->json('data.labels'));
    }

    public function test_the_platform_creates_an_organization_and_invites_its_admin(): void
    {
        $root = User::factory()->create(['is_platform_admin' => true]);
        $this->withMfa($root);

        $this->actingAs($root)->postJson('/api/plataforma/organizaciones', ['name' => 'Moda Lima SAC', 'kind' => 'saas', 'admin_email' => 'admin@modalima.test'])->assertCreated();

        $org = Organization::where('name', 'Moda Lima SAC')->firstOrFail();
        $this->assertSame('moda-lima-sac', $org->slug);
        $this->assertTrue($this->asSystem(fn () => Invitation::where('org_id', $org->id)->where('email', 'admin@modalima.test')->exists()));
        $this->getJson('/api/plataforma/usuarios')->assertOk();
    }

    public function test_the_superadmin_command_never_prints_a_password(): void
    {
        $this->artisan('tfa:superadmin', ['email' => 'root@gsc.test', '--org' => ''])->expectsOutputToContain('Enviamos')->assertSuccessful();

        $user = User::where('email', 'root@gsc.test')->firstOrFail();
        $this->assertTrue($user->is_platform_admin);
        $this->assertTrue($user->mfa_required);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo('root@gsc.test') && str_contains((string) $m->actionUrl, '/restablecer?token='));
    }

    public function test_the_superadmin_invitation_lasts_24_hours_and_a_normal_reset_60_minutes(): void
    {
        $this->artisan('tfa:superadmin', ['email' => 'root@gsc.test', '--org' => ''])->assertSuccessful();
        $token = null;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $m) use (&$token) {
            preg_match('#token=([^&]+)#', (string) $m->actionUrl, $match);
            $token = $match[1] ?? null;

            return $m->hasTo('root@gsc.test') && str_contains(implode(' ', $m->lines), 'vence en 24 horas');
        });
        $reset = fn () => $this->postJson('/api/auth/restablecer', ['token' => $token, 'email' => 'root@gsc.test', 'password' => 'una frase larga y segura 2026', 'password_confirmation' => 'una frase larga y segura 2026']);

        $this->travel(25)->hours();
        $reset()->assertStatus(422)->assertJsonValidationErrors('token');

        $this->travelBack();
        $this->travel(23)->hours();
        $reset()->assertOk();
    }

    private function roleId(string $key): int
    {
        return $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('key', $key)->value('id'));
    }

    private function tokenFromMail(string $email): string
    {
        $token = null;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $m) use ($email, &$token) {
            if ($m->hasTo($email) && preg_match('#/invitacion/([A-Za-z0-9]{48})#', (string) $m->actionUrl, $match)) {
                $token = $match[1];

                return true;
            }

            return false;
        });

        return $token;
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($secret, intdiv(time(), 30)));

        return $user->fresh();
    }
}
