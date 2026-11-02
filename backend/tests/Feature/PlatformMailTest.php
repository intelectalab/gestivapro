<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Mail\OrgMailer;
use App\Support\Mail\PlatformMail;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Plataforma › Correo (C-1 a C-6, 02/11/2026): el correo general lo configura el superadministrador con su
 * segundo factor, la clave queda cifrada y no vuelve al navegador, y las organizaciones que usan el correo
 * general envían desde la dirección de la plataforma con su propio nombre.
 */
class PlatformMailTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = ['host' => 'smtp.elasticemail.com', 'port' => 2525, 'encryption' => 'tls', 'username' => 'avisos@epsoftware.test', 'from_address' => 'no-responder@epsoftware.test', 'from_name' => 'Sello de Software'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_solo_el_superadministrador_con_segundo_factor_configura_el_correo_y_la_clave_no_vuelve(): void
    {
        $org = $this->makeOrg('andina');
        $admin = $this->makeMember($org, 'admin');
        $this->actingInOrg($admin, $org)->getJson('/api/plataforma/correo')->assertForbidden();

        $super = $this->superadmin();
        $this->actingAs($super)->getJson('/api/plataforma/correo')->assertOk()
            ->assertJsonPath('data.source', 'env')
            ->assertJsonPath('data.elastic.host', 'smtp.elasticemail.com');

        // Sin código no se guarda; sin clave tampoco.
        $this->putJson('/api/plataforma/correo', self::FORM + ['password' => 'clave-smtp-1234'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson('/api/plataforma/correo', self::FORM + ['code' => $this->totp()])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->putJson('/api/plataforma/correo', ['port' => 2526] + self::FORM + ['password' => 'x', 'code' => $this->totp()])->assertStatus(422)->assertJsonValidationErrors('port');

        // Guardar envía antes la prueba con esos mismos datos.
        $this->putJson('/api/plataforma/correo', self::FORM + ['password' => 'clave-smtp-1234', 'code' => $this->totp()])->assertOk();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo($super->email) && $m->subjectLine === 'Correo de prueba de la plataforma');

        $response = $this->getJson('/api/plataforma/correo')->assertOk()
            ->assertJsonPath('data.source', 'pantalla')
            ->assertJsonPath('data.settings.password.saved', true)
            ->assertJsonPath('data.settings.password.last4', '1234');
        $this->assertStringNotContainsString('clave-smtp-1234', $response->getContent());
        $this->assertNotNull($response->json('data.status.last_ok_at'));

        // Guardada cifrada; la bitácora no lleva la clave.
        $raw = (string) DB::table('platform_settings')->where('key', PlatformMail::KEY)->value('value');
        $this->assertStringNotContainsString('clave-smtp-1234', $raw);
        $this->assertSame('clave-smtp-1234', PlatformMail::settings()['password']);
        $this->assertStringNotContainsString('clave-smtp-1234', (string) $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.mail')->get()->toJson()));

        // Cambiar el remitente sin volver a pegar la clave la conserva.
        $this->putJson('/api/plataforma/correo', ['from_name' => 'Avisos'] + self::FORM + ['code' => $this->totp()])->assertOk();
        $this->assertSame('clave-smtp-1234', PlatformMail::settings()['password']);
        $this->assertSame('Avisos', PlatformMail::settings()['from_name']);

        // Quitarlo pide el código y vuelve el del .env.
        $this->deleteJson('/api/plataforma/correo')->assertStatus(422);
        $this->deleteJson('/api/plataforma/correo', ['code' => $this->totp()])->assertOk();
        $this->getJson('/api/plataforma/correo')->assertJsonPath('data.source', 'env');
    }

    public function test_la_prueba_no_guarda_y_un_codigo_incorrecto_queda_en_la_bitacora(): void
    {
        $super = $this->superadmin();
        $this->actingAs($super)->postJson('/api/plataforma/correo/probar', self::FORM + ['password' => 'clave-smtp-1234'])->assertOk();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo($super->email));
        $this->assertFalse(PlatformMail::configured());

        $this->putJson('/api/plataforma/correo', self::FORM + ['password' => 'clave-smtp-1234', 'code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertTrue($this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.mail_mfa_failed')->exists()));
        $this->assertFalse(PlatformMail::configured());
    }

    public function test_el_correo_de_la_pantalla_manda_sobre_el_del_env(): void
    {
        config(['mail.default' => 'array', 'mail.from.address' => 'env@ejemplo.test']);
        PlatformMail::apply();
        $this->assertSame('array', config('mail.default'), 'Sin configuración en la pantalla sigue el .env.');

        PlatformMail::save(self::FORM + ['password' => 'clave-smtp-1234'], null);
        PlatformMail::apply();
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.elasticemail.com', config('mail.mailers.smtp.host'));
        $this->assertSame(2525, config('mail.mailers.smtp.port'));
        $this->assertSame('clave-smtp-1234', config('mail.mailers.smtp.password'));
        $this->assertSame('no-responder@epsoftware.test', config('mail.from.address'));
    }

    public function test_la_organizacion_con_el_correo_general_envia_con_su_nombre_y_su_propio_smtp_no_cambia(): void
    {
        config(['mail.from.address' => 'no-responder@epsoftware.test']);
        $org = $this->makeOrg('andina', 'Constructora Andina');
        $context = app(OrgContext::class);

        $context->runForOrg($org->id, fn () => app(OrgMailer::class)->send('ana@andina.test', 'Hola', 'Hola', ['Línea']));
        $sent = Mail::sent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo('ana@andina.test'));
        $this->assertCount(1, $sent);
        $this->assertSame([['name' => 'Constructora Andina', 'address' => 'no-responder@epsoftware.test']], $sent->first()->from);

        // Con «solo registrar» no usa el correo general ni le pone remitente.
        $context->runForOrg($org->id, function (): void {
            app(OrgSettings::class)->put('mail', ['mode' => 'log'] + app(OrgSettings::class)->get('mail'), 'Prueba');
            $this->assertFalse(app(OrgMailer::class)->usesPlatform());
        });
    }

    public function test_un_envio_fallido_del_correo_general_queda_como_ultimo_error_sin_correos(): void
    {
        $org = $this->makeOrg('andina');
        Mail::shouldReceive('mailer->to->send')->andThrow(new RuntimeException('Expected response code 235 but got 535 for ana@andina.test'));

        try {
            app(OrgContext::class)->runForOrg($org->id, fn () => app(OrgMailer::class)->send('ana@andina.test', 'Hola', 'Hola', ['Línea']));
            $this->fail('Debió fallar.');
        } catch (RuntimeException) {
        }
        $status = PlatformMail::status();
        $this->assertStringContainsString('535', (string) $status['last_error']);
        $this->assertStringNotContainsString('ana@andina.test', (string) $status['last_error']);
        $this->assertNotNull($status['last_error_at']);
    }

    /** @var list<string> códigos de recuperación (cada uno sirve una vez) */
    private array $recovery = [];

    private function superadmin(): User
    {
        $user = User::factory()->create(['is_platform_admin' => true]);
        $mfa = app(MfaService::class);
        $this->recovery = $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30))) ?? [];

        return $user->fresh();
    }

    private function totp(): string
    {
        return array_shift($this->recovery);
    }
}
