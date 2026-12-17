<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\User;
use App\Support\Ai\AiClient;
use App\Support\Ai\AiRateLimited;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Ops\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S51 (OPI-02) · Plataforma › Operación (colas y tareas de IA a la vez), aviso de trabajos atrasados y reintento cuando el
 * proveedor de IA responde 429. El tope de corridas programadas se prueba en AiEvalProfilesTest.
 */
class OperationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_the_superadmin_sees_the_queues_and_sets_the_ai_workers(): void
    {
        $org = $this->makeOrg('gsc', 'GSC', 'interna');
        $super = $this->withMfa($this->makeMember($org, 'admin', ['is_platform_admin' => true]));
        $admin = $this->withMfa($this->makeMember($org, 'admin'));

        $this->actingInOrg($admin, $org)->getJson('/api/plataforma/operacion')->assertForbidden();
        $this->putJson('/api/plataforma/operacion', ['workers' => 3])->assertForbidden();

        $this->actingInOrg($super, $org)->getJson('/api/plataforma/operacion')->assertOk()->assertJsonPath('data.workers', 2)
            ->assertJsonPath('data.queues.0.key', 'ia')->assertJsonPath('data.queues.2.key', 'escaneos');
        $this->putJson('/api/plataforma/operacion', ['workers' => 5])->assertStatus(422);
        $this->putJson('/api/plataforma/operacion', ['workers' => 3])->assertOk();
        $this->assertSame(3, Operation::workers());
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'platform.operation')->count()));

        // Un trabajo de IA esperando más de 1 hora: atrasado, y el superadministrador recibe un aviso por día.
        DB::table('jobs')->insert(['queue' => 'ia', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subHours(2)->getTimestamp(), 'created_at' => now()->subHours(2)->getTimestamp()]);
        DB::table('jobs')->insert(['queue' => 'ia', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        $ia = $this->getJson('/api/plataforma/operacion')->json('data.queues.0');
        $this->assertSame([2, 0, 1], [$ia['waiting'], $ia['running'], $ia['late']]);
        $this->artisan('tfa:operacion-revisar')->assertSuccessful();
        $this->artisan('tfa:operacion-revisar')->assertSuccessful();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notices')->where('kind', 'platform_ops')->where('user_id', $super->id)->count()));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('notices')->where('kind', 'platform_ops')->where('user_id', $admin->id)->count()));
    }

    public function test_a_429_from_the_ai_is_retried_in_the_queue_without_losing_the_work(): void
    {
        $provider = new AiProvider;
        $provider->forceFill(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key_encrypted' => Crypt::encryptString('sk-ant-prueba'), 'enabled' => true]);
        $calls = 0;
        $busy = 1;
        Http::fake(function () use (&$calls, &$busy) {
            $calls++;

            return $calls <= $busy ? Http::response(['error' => 'rate'], 429) : Http::response(['content' => [['type' => 'text', 'text' => 'listo']], 'usage' => ['input_tokens' => 5, 'output_tokens' => 2]]);
        });
        $this->assertSame('listo', app(AiClient::class)->complete($provider, 'sistema', 'hola')['text']);
        $this->assertSame(2, $calls);

        // Si sigue saturado después de las esperas (1 y 2 minutos en producción), el error llega a quien la pidió.
        [$calls, $busy] = [0, 99];
        $this->expectException(AiRateLimited::class);
        app(AiClient::class)->complete($provider, 'sistema', 'hola');
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
