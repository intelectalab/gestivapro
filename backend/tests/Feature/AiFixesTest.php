<?php

namespace Tests\Feature;

use App\Models\AiFixRequest;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Ai\AiFixes;
use App\Support\Ai\Independence;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Delivery\DeliveryApprovals;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * S50 (COR-01, COR-02, RN-234, DN-15) · Corrección asistida con IA como pull request. GitHub y la IA siempre son simulados.
 */
class AiFixesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    private int $finding;

    private int $secret;

    private string $aiAnswer = '';

    /** @var list<array{method: string, url: string, body: array<string, mixed>}> */
    private array $github = [];

    private const ORIGINAL = "<?php\n\nfunction buscar(\$db, \$id)\n{\n    return \$db->query(\"SELECT * FROM ventas WHERE id = \$id\");\n}\n";

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'BoticaPro', 'key' => 'BOT', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        [$this->finding, $this->secret] = app(OrgContext::class)->runForOrg($this->org->id, function (): array {
            $project = Project::where('key', 'BOT')->firstOrFail();
            Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'provider' => 'github', 'owner' => 'gsc', 'name' => 'botica', 'default_branch' => 'main',
                'hook_token' => str_repeat('b', 40), 'token_encrypted' => 'ghp_prueba', 'token_can_write' => true]);
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'botica', 'ref' => 'https://github.com/gsc/botica', 'branch' => 'main', 'criticality' => 'alta']);
            $make = fn (string $fp, array $extra) => Finding::forceCreate($extra + ['org_id' => $this->org->id, 'project_id' => $project->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat($fp, 64),
                'engine' => 'opengrep', 'status' => 'nuevo', 'first_seen_at' => now(), 'last_seen_at' => now()])->id;

            return [
                $make('a', ['title' => 'Inyección SQL en buscar ventas', 'category' => 'sast', 'severity' => 'critica', 'priority' => 'critica', 'file' => 'app/Ventas.php', 'line' => 5, 'cwe' => 'CWE-89']),
                $make('b', ['title' => 'Clave de AWS en el código', 'category' => 'secreto', 'severity' => 'critica', 'priority' => 'critica', 'file' => 'config/aws.php', 'line' => 3]),
            ];
        });
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/ia/supervisor', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'api.anthropic.com')) {
                return Http::response(['content' => [['type' => 'text', 'text' => $this->aiAnswer]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 400]]);
            }
            $this->github[] = ['method' => $request->method(), 'url' => $url, 'body' => (array) $request->data()];
            if ($request->method() === 'GET' && str_contains($url, '/contents/app/Ventas.php')) {
                return Http::response(['type' => 'file', 'encoding' => 'base64', 'content' => base64_encode(self::ORIGINAL), 'sha' => 'sha-original', 'size' => strlen(self::ORIGINAL)]);
            }
            if ($request->method() === 'GET' && str_contains($url, '/contents/')) {
                return Http::response(['message' => 'Not Found'], 404);
            }
            if (str_contains($url, '/git/ref/heads/main')) {
                return Http::response(['object' => ['sha' => 'base-sha']]);
            }
            if ($request->method() === 'POST' && str_contains($url, '/git/refs')) {
                return Http::response(['ref' => 'refs/heads/x'], 201);
            }
            if ($request->method() === 'PUT' && str_contains($url, '/contents/')) {
                return Http::response(['content' => ['sha' => 'nuevo']], 201);
            }
            if ($request->method() === 'POST' && str_ends_with($url, '/pulls')) {
                return Http::response(['number' => 77, 'html_url' => 'https://github.com/gsc/botica/pull/77'], 201);
            }
            if (str_contains($url, '/labels')) {
                return Http::response([], 200);
            }
            if ($request->method() === 'DELETE') {
                return Http::response([], 204);
            }

            return Http::response([], 404);
        });
        $this->actingInOrg($this->leader, $this->org);
    }

    public function test_a_fix_is_validated_before_github_and_opens_a_pull_request_on_its_own_branch(): void
    {
        // Apagada de fábrica en el repositorio: el botón explica cómo encenderla.
        $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Permitir correcciones con IA'));
        $this->putJson('/api/proyectos/BOT/correcciones/repositorio', ['enabled' => true])->assertOk();
        $this->getJson('/api/proyectos/BOT/correcciones')->assertOk()->assertJsonPath('data.repository.enabled', true)->assertJsonPath('data.can_request', true);

        // Una clave expuesta no se corrige: se rota.
        $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->secret])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'rotarla'));

        $estimate = $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertOk()->json('data');
        $this->assertGreaterThan(0, $estimate['tokens']);
        $this->assertSame('app/Ventas.php', $estimate['file']);
        $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertStatus(422); // sin confirmar

        $fixed = str_replace('"SELECT * FROM ventas WHERE id = $id"', "'SELECT * FROM ventas WHERE id = ?', [\$id]", self::ORIGINAL);
        $this->aiAnswer = json_encode(['possible' => true, 'reason' => '', 'title' => 'Consulta con parámetros en buscar ventas', 'summary' => 'Usa un parámetro en vez de pegar el id.',
            'risks' => 'Ninguno.', 'test' => 'Buscar la venta 5.', 'files' => [['path' => 'app/Ventas.php', 'content' => $fixed]], 'note' => '']);
        $id = $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding, 'confirm' => true])->assertCreated()->json('data.id');

        $fix = $this->asSystem(fn () => AiFixRequest::find($id));
        $this->assertSame('pr_abierto', $fix->status, (string) $fix->error);
        $this->assertSame('gestiva/correccion-bot-'.$id, $fix->branch);
        $this->assertSame(77, $fix->pr_number);
        $this->assertSame(1, $fix->lines_changed);
        $this->assertSame('en_correccion', $this->asSystem(fn () => Finding::find($this->finding)->status));

        $put = collect($this->github)->firstWhere('method', 'PUT');
        $this->assertSame('gestiva/correccion-bot-'.$id, $put['body']['branch'], 'nunca escribe en la rama principal');
        $this->assertSame('sha-original', $put['body']['sha']);
        $pr = collect($this->github)->first(fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/pulls'));
        $this->assertSame('[Corrección IA] Consulta con parámetros en buscar ventas', $pr['body']['title']);
        $this->assertSame('main', $pr['body']['base']);
        $this->assertStringContainsString('persona distinta de quien la pidió', $pr['body']['body']);
        $this->assertSame(['correccion-ia'], collect($this->github)->first(fn ($r) => str_contains($r['url'], '/labels'))['body']['labels']);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('ai_evaluations')->where('usage', 'correccion')->count()));

        // Una en curso por hallazgo.
        $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'en curso'));
    }

    public function test_a_fix_that_breaks_the_limits_creates_nothing_in_github(): void
    {
        $this->putJson('/api/proyectos/BOT/correcciones/repositorio', ['enabled' => true])->assertOk();
        $bad = [
            'migración' => [['path' => 'database/migrations/2026_01_01_quitar.php', 'content' => '<?php // borra todo']],
            'dependencias' => [['path' => 'composer.json', 'content' => '{}']],
            'otro archivo' => [['path' => 'app/Pagos.php', 'content' => '<?php // otra cosa']],
            'ruta rara' => [['path' => '../../etc/passwd', 'content' => 'x']],
            'más de 200 líneas' => [['path' => 'app/Ventas.php', 'content' => self::ORIGINAL.implode("\n", array_map(fn ($i) => "// línea {$i}", range(1, 250)))]],
            'sin cambios' => [['path' => 'app/Ventas.php', 'content' => self::ORIGINAL]],
        ];
        foreach ($bad as $case => $files) {
            $this->aiAnswer = json_encode(['possible' => true, 'title' => 'x', 'summary' => 'x', 'risks' => '', 'test' => '', 'files' => $files, 'note' => '']);
            $id = $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding, 'confirm' => true])->assertCreated()->json('data.id');
            $fix = $this->asSystem(fn () => AiFixRequest::find($id));
            $this->assertSame('fallida', $fix->status, $case);
            $this->assertStringContainsString('no se creó nada', (string) $fix->error, $case);
        }
        // La IA dice que no se puede.
        $this->aiAnswer = json_encode(['possible' => false, 'reason' => 'Hay que cambiar la migración de ventas.', 'files' => []]);
        $id = $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding, 'confirm' => true])->assertCreated()->json('data.id');
        $this->assertStringContainsString('migración de ventas', (string) $this->asSystem(fn () => AiFixRequest::find($id)->error));

        $this->assertSame([], collect($this->github)->whereIn('method', ['PUT', 'DELETE'])->all(), 'no se subió nada');
        $this->assertFalse(collect($this->github)->contains(fn ($r) => $r['method'] === 'POST'), 'ni ramas ni PR');
        $this->assertTrue(AiFixes::forbidden('.env.production'));
        $this->assertTrue(AiFixes::forbidden('frontend/package-lock.json'));
        $this->assertTrue(AiFixes::forbidden('.github/workflows/ci.yml'));
        $this->assertFalse(AiFixes::forbidden('app/Http/Controllers/VentasController.php'));
    }

    public function test_the_requester_cannot_approve_and_the_fixer_ai_does_not_review_then_merge_and_close_are_followed(): void
    {
        $this->putJson('/api/proyectos/BOT/correcciones/repositorio', ['enabled' => true])->assertOk();
        $this->aiAnswer = json_encode(['possible' => true, 'title' => 'Parámetros', 'summary' => 's', 'risks' => 'r', 'test' => 't',
            'files' => [['path' => 'app/Ventas.php', 'content' => str_replace('$id")', '?", [$id])', self::ORIGINAL)]], 'note' => '']);
        $id = $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding, 'confirm' => true])->assertCreated()->json('data.id');

        [$delivery, $repoId] = app(OrgContext::class)->runForOrg($this->org->id, function () use ($id): array {
            $fix = AiFixRequest::find($id);
            $d = Delivery::forceCreate(['org_id' => $this->org->id, 'project_id' => $fix->project_id, 'asset_id' => SecAsset::value('id'), 'delivery_key' => 'BOT-PR-77', 'pr_number' => 77,
                'title' => '[Corrección IA] Parámetros', 'source_branch' => $fix->branch, 'target_branch' => 'main', 'head_sha' => str_repeat('d', 40), 'state' => 'aprobacion']);
            Membership::where('user_id', $this->leader->id)->update(['github_login' => 'carla', 'github_verified_at' => now()]);

            return [$d, $fix->repository_id];
        });

        // La IA que corrigió (Anthropic) cuenta como la del programador en ese PR.
        $this->assertContains('anthropic', $this->asSystem(fn () => Independence::forDelivery($delivery)));

        // Quien pidió la corrección no puede aprobarla.
        try {
            app(OrgContext::class)->runForOrg($this->org->id, fn () => app(DeliveryApprovals::class)->decide($delivery, $this->leader->fresh(), 'aprobado', null, '000000'));
            $this->fail('debió rechazar la aprobación');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('la aprueba otra persona', collect($e->errors())->flatten()->first());
        }

        // Al fusionarse el PR: «Fusionada» y el hallazgo «Corregido (por verificar)».
        app(OrgContext::class)->runForOrg($this->org->id, function () use ($repoId): void {
            $pr = RepoPullRequest::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repoId, 'number' => 77, 'title' => 'x', 'state' => 'fusionado', 'merged_at' => now()]);
            app(AiFixes::class)->syncPull(Repository::find($repoId), $pr);
        });
        $this->assertSame('fusionada', $this->asSystem(fn () => AiFixRequest::find($id)->status));
        $this->assertSame('corregido', $this->asSystem(fn () => Finding::find($this->finding)->status));
        $this->postJson("/api/proyectos/BOT/correcciones/{$id}/cerrar", ['reason' => 'Ya no hace falta cerrarla.'])->assertStatus(422);

        // Otra corrección que se cierra sin fusionar y se manda a aprender.
        $this->asSystem(fn () => Finding::whereKey($this->finding)->update(['status' => 'nuevo']));
        $second = $this->postJson('/api/proyectos/BOT/correcciones', ['source_kind' => 'hallazgo', 'source_id' => $this->finding, 'confirm' => true])->assertCreated()->json('data.id');
        $this->postJson("/api/proyectos/BOT/correcciones/{$second}/cerrar", ['reason' => 'corto'])->assertStatus(422);
        $closed = $this->postJson("/api/proyectos/BOT/correcciones/{$second}/cerrar", ['reason' => 'Rompía la paginación de ventas.', 'learn' => true]);
        $this->assertSame(200, $closed->status(), (string) $closed->json('message').' / '.$this->asSystem(fn () => AiFixRequest::find($second)->status.' '.AiFixRequest::find($second)->error));
        $closed->assertJsonPath('data.status', 'cerrada');
        $pattern = $this->asSystem(fn () => DB::table('defect_patterns')->where('id', AiFixRequest::find($second)->defect_pattern_id)->first());
        $this->assertSame('borrador', $pattern->status);
        $this->assertSame('critica', $pattern->impact);

        $rows = $this->getJson('/api/proyectos/BOT/correcciones')->assertOk()->json('data');
        $this->assertSame(['merged' => 1, 'proposed' => 2], ['merged' => $rows['stats']['merged'], 'proposed' => $rows['stats']['proposed']]);
    }

    public function test_only_who_may_sees_requests_and_toggles_fixes(): void
    {
        $member = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($member, $this->org)->getJson('/api/proyectos/BOT/correcciones')->assertNotFound();
        $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertNotFound();

        // Un desarrollador del proyecto ve la lista pero no pide ni enciende.
        $dev = $this->makeMember($this->org, 'usuario');
        $devRole = $this->asSystem(fn () => DB::table('roles')->where('org_id', $this->org->id)->where('scope', 'project')->where('key', 'dev')->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/BOT/equipo', ['email' => $dev->email, 'role_id' => $devRole])->assertSuccessful();
        $this->actingInOrg($dev, $this->org)->getJson('/api/proyectos/BOT/correcciones')->assertOk()->assertJsonPath('data.can_request', false);
        $this->postJson('/api/proyectos/BOT/correcciones/estimar', ['source_kind' => 'hallazgo', 'source_id' => $this->finding])->assertForbidden();
        $this->putJson('/api/proyectos/BOT/correcciones/repositorio', ['enabled' => true])->assertForbidden();

        // Otra organización no ve nada.
        $other = $this->makeOrg('andina');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson('/api/proyectos/BOT/correcciones')->assertNotFound();

        // Sin permiso de escritura en el token, no se enciende.
        $this->asSystem(fn () => DB::table('repositories')->update(['token_can_write' => false]));
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/BOT/correcciones/repositorio', ['enabled' => true])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Contents: Read and write'));
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
