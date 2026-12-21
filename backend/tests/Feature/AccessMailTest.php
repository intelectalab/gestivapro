<?php

namespace Tests\Feature;

use App\Jobs\SendAccessMail;
use App\Mail\NoticeMail;
use App\Models\OrgSetting;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Mail\AccessMail;
use App\Support\Mail\OrgMailer;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

/** D-COR · Los correos para entrar se envían después de responder, con reintentos y aviso si no salen. */
class AccessMailTest extends TestCase
{
    use RefreshDatabase;

    private int $sends = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    /** Servidor de correo caído: cada envío falla como en producción el 21/12/2026. */
    private function mailDown(): void
    {
        $this->app->bind(OrgMailer::class, function () {
            $mock = \Mockery::mock(OrgMailer::class);
            $mock->shouldReceive('send')->andReturnUsing(function (): void {
                $this->sends++;
                throw new RuntimeException('Connection could not be established with smtp.gmail.com:587 ana@secreta.test');
            });

            return $mock;
        });
    }

    public function test_con_el_correo_caido_recuperar_responde_igual_exista_o_no_la_cuenta_y_se_reintenta(): void
    {
        Queue::fake();
        $this->mailDown();
        $user = User::factory()->create();

        $a = $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk()->json();
        $b = $this->postJson('/api/auth/recuperar', ['email' => 'nadie@ejemplo.test'])->assertOk()->json();

        $this->assertSame($a, $b);
        $this->assertSame(1, $this->sends);
        Queue::assertPushed(SendAccessMail::class, 1);
        Queue::assertPushed(SendAccessMail::class, fn (SendAccessMail $job) => $job->delay === 60 && $job->tries === 2 && $job->backoff() === [300] && str_contains($job->mail['url'], '/restablecer?token='));
    }

    public function test_el_enlace_no_se_puede_leer_en_la_cola(): void
    {
        config(['queue.default' => 'database']);
        $this->mailDown();
        $user = User::factory()->create();

        $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk();

        $payload = DB::table('jobs')->sole()->payload;
        $this->assertStringNotContainsString('restablecer', $payload);
        $this->assertStringNotContainsString($user->email, $payload);
    }

    public function test_el_reintento_por_la_cola_envia_un_enlace_que_funciona(): void
    {
        Queue::fake();
        $this->mailDown();
        $user = User::factory()->create();
        $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk();
        $job = Queue::pushed(SendAccessMail::class)->sole();

        $this->app->offsetUnset(OrgMailer::class); // el correo volvió
        Mail::fake();
        $job->handle(app(AccessMail::class));

        $url = null;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $m) use ($user, &$url) {
            $url = $m->actionUrl;

            return $m->hasTo($user->email);
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->postJson('/api/auth/restablecer', $query + ['password' => 'Cielo-azul-de-Paracas-77', 'password_confirmation' => 'Cielo-azul-de-Paracas-77'])->assertOk();
    }

    public function test_un_enlace_reemplazado_o_vencido_ya_no_se_envia(): void
    {
        Queue::fake();
        $this->mailDown();
        $user = User::factory()->create();
        $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk();
        $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk();
        [$old, $new] = Queue::pushed(SendAccessMail::class)->all();

        $this->app->offsetUnset(OrgMailer::class);
        Mail::fake();
        $old->handle(app(AccessMail::class));
        Mail::assertNothingSent();

        $this->travel(61)->minutes();
        $new->handle(app(AccessMail::class));
        Mail::assertNothingSent();
        $this->assertStringContainsString('venció', DB::table('platform_incidents')->where('kind', 'correo_fallido')->sole()->detail);
    }

    public function test_si_no_sale_en_todos_los_intentos_queda_un_incidente_sin_el_correo_completo(): void
    {
        config(['queue.default' => 'database']);
        $this->mailDown();
        $user = User::factory()->create(['email' => 'daniela@ejemplo.pe']);
        $this->postJson('/api/auth/recuperar', ['email' => $user->email])->assertOk();

        $this->artisan('queue:work', ['--once' => true]);
        $this->assertSame(1, $this->sends, 'Antes del minuto no se reintenta.');
        $this->travel(61)->seconds();
        $this->artisan('queue:work', ['--once' => true, '--tries' => 3]);
        $this->assertSame(0, DB::table('platform_incidents')->where('kind', 'correo_fallido')->count());
        $this->travel(301)->seconds();
        $this->artisan('queue:work', ['--once' => true, '--tries' => 3]);

        $this->assertSame(3, $this->sends);
        $detail = DB::table('platform_incidents')->where('kind', 'correo_fallido')->sole()->detail;
        $this->assertStringContainsString('Recuperar contraseña', $detail);
        $this->assertStringContainsString('dan***@ejemplo.pe', $detail);
        $this->assertStringNotContainsString('daniela', $detail);
        $this->assertStringNotContainsString('secreta', $detail);
    }

    public function test_el_codigo_de_ingreso_se_intenta_tres_veces_seguidas(): void
    {
        Queue::fake();
        $this->mailDown();
        $org = $this->makeOrg('andina');
        app(OrgContext::class)->runForOrg($org->id, fn () => OrgSetting::forceCreate(['org_id' => $org->id, 'key' => 'access', 'value' => ['email_code' => 'always'] + OrgSettings::DEFAULTS['access']]));
        $user = $this->makeMember($org, 'usuario');

        $this->postJson('/api/auth/ingresar', ['email' => $user->email, 'password' => UserFactory::PASSWORD])->assertOk()->assertJsonPath('data.step', 'email_code');

        $this->assertSame(3, $this->sends);
        Sleep::assertSleptTimes(2);
        Queue::assertPushed(SendAccessMail::class, fn (SendAccessMail $job) => $job->kind === 'codigo');
    }

    public function test_la_invitacion_se_crea_aunque_el_correo_falle_y_se_reintenta_en_su_organizacion(): void
    {
        Queue::fake();
        $this->mailDown();
        $org = $this->makeOrg('andina');
        $admin = $this->makeMember($org, 'admin');
        app(MfaService::class)->enable($admin, Totp::code(app(MfaService::class)->start($admin), intdiv(time(), 30)));
        $role = $this->asSystem(fn () => Role::where('org_id', $org->id)->where('key', 'usuario')->firstOrFail());

        $this->actingInOrg($admin->fresh(), $org)->postJson('/api/org/usuarios/invitar', ['email' => 'nuevo@ejemplo.pe', 'role_id' => $role->id])->assertSuccessful();

        Queue::assertPushed(SendAccessMail::class, fn (SendAccessMail $job) => $job->kind === 'invitacion' && $job->orgId === $org->id);
    }
}
