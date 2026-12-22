<?php

namespace Tests\Feature;

use App\Models\AiEvalSchedule;
use App\Models\AiVerification;
use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Repository;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Ai\ScreenFolders;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * D-CIB (21/12/2026) · Ciberseguridad con el código o las versiones de cada hallazgo, por tandas y sin pagar dos veces, y
 * Pantallas que encuentra sus carpetas. La IA y GitHub son simulados.
 */
class AiFindingsCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'AKIAIOSFODNN7EXAMPLE';

    private Organization $org;

    private User $leader;

    private int $projectId;

    private int $assetId;

    /** @var list<string> lo enviado a la IA */
    private array $sent = [];

    /** @var list<string> direcciones pedidas a GitHub */
    private array $github = [];

    /** @var array<string, string> archivos del repositorio simulado */
    private array $files = [];

    private bool $githubDown = false;

    /** Opiniones que devuelve la IA por consulta (null = todas) y si la respuesta llega cortada. */
    private ?int $answers = null;

    private bool $cut = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $admin = $this->makeMember($this->org, 'admin');
        $mfa = app(MfaService::class);
        $mfa->enable($admin, Totp::code($mfa->start($admin), intdiv(time(), 30)));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->actingInOrg($admin->fresh(), $this->org)->putJson('/api/org/ia/supervisor', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();
        [$this->projectId, $this->assetId] = app(OrgContext::class)->runForOrg($this->org->id, function (): array {
            $project = Project::where('key', 'PCL')->firstOrFail();
            Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'provider' => 'github', 'owner' => 'pcl', 'name' => 'portal', 'default_branch' => 'main', 'hook_token' => str_repeat('a', 40), 'token_encrypted' => 'ghp_prueba']);

            return [$project->id, SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'portal', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'alta'])->id];
        });

        Http::fake(function (HttpRequest $request) {
            $url = urldecode($request->url());
            if (str_contains($url, 'api.anthropic.com')) {
                $body = $request->data();
                $text = is_string($body['messages'][0]['content']) ? $body['messages'][0]['content'] : collect($body['messages'][0]['content'])->pluck('text')->implode("\n");
                $this->sent[] = $text;
                preg_match_all('/--- Hallazgo (\d+)/', $text, $m);
                $list = array_map(fn ($id) => ['id' => (int) $id, 'verdict' => 'real', 'certainty' => 'alta', 'evidence' => 'Se ve en lo enviado.', 'fix' => 'Corregir.'], array_slice($m[1], 0, $this->answers));
                $json = json_encode(['findings' => $list]);

                return Http::response(['content' => [['type' => 'text', 'text' => $this->cut ? substr($json, 0, -20) : $json]], 'usage' => ['input_tokens' => 800, 'output_tokens' => 120]]);
            }
            $this->github[] = $url;
            if ($this->githubDown) {
                return Http::response(['message' => 'Bad credentials'], 401);
            }
            if (str_contains($url, '/git/trees/')) {
                return Http::response(['tree' => array_map(fn ($p, $c) => ['path' => $p, 'type' => 'blob', 'size' => strlen($c), 'sha' => sha1($c)], array_keys($this->files), $this->files)]);
            }
            $path = preg_replace('#^.*/contents/([^?]+).*$#', '$1', $url);

            return isset($this->files[$path])
                ? Http::response(['type' => 'file', 'encoding' => 'base64', 'size' => strlen($this->files[$path]), 'sha' => 'x', 'content' => base64_encode($this->files[$path])])
                : Http::response([], 404);
        });
        $this->actingInOrg($this->leader, $this->org);
    }

    public function test_la_ia_recibe_el_codigo_de_alrededor_sin_claves(): void
    {
        $lines = array_map(fn ($i) => "linea numero {$i}", range(1, 100));
        $lines[44] = "\$token = '".self::SECRET."';";
        $lines[49] = '$q = "select * from pagos where id = ".$_GET["id"];';
        $this->files = ['app/Buscar.php' => implode("\n", $lines), 'docker/Dockerfile' => "FROM php:8.4\nRUN echo hola"];
        $this->finding(['file' => 'app/Buscar.php', 'line' => 50, 'snippet' => '$q = ...']);
        $this->finding(['engine' => 'trivy', 'file' => 'docker/Dockerfile', 'title' => 'Usuario root']);

        $this->review();

        $text = $this->sent[0];
        $this->assertStringContainsString('líneas 30 a 70 de 100', $text);
        $this->assertStringContainsString('50 > $q = "select * from pagos', $text);
        $this->assertStringContainsString('30 | linea numero 30', $text);
        $this->assertStringNotContainsString('linea numero 29', $text);
        $this->assertStringNotContainsString(self::SECRET, $text);
        $this->assertStringContainsString('1 | FROM php:8.4', $text);
    }

    public function test_de_una_clave_encontrada_nunca_se_lee_el_archivo(): void
    {
        $this->files = ['config/aws.php' => 'contenido-completo '.self::SECRET, 'app/Llave.php' => "<?php\n-----BEGIN PRIVATE KEY-----\nMIIsecreta\n-----END PRIVATE KEY-----\necho 1;"];
        $this->finding(['engine' => 'gitleaks', 'category' => 'secreto', 'file' => 'config/aws.php', 'line' => 1, 'snippet' => '[oculto]']);
        $this->finding(['file' => 'app/Llave.php', 'line' => 5]);
        $this->finding(['file' => '../fuera.php', 'line' => 1]);
        $this->finding(['file' => '.env', 'line' => 1]);

        $this->review();

        $this->assertStringNotContainsString('contenido-completo', $this->sent[0]);
        $this->assertStringNotContainsString('MIIsecreta', $this->sent[0]);
        $this->assertSame([], array_values(array_filter($this->github, fn ($u) => preg_match('#aws\.php|fuera|\.env#', $u))));
    }

    public function test_una_libreria_va_con_sus_versiones_y_donde_se_usa(): void
    {
        $this->files = ['apps/api/composer.json' => json_encode(['require' => ['laravel/framework' => '^13']]), 'apps/web/package.json' => json_encode(['dependencies' => ['axios' => '1.6.0'], 'devDependencies' => ['vite' => '8.0.13']])];
        $this->finding(['engine' => 'osv', 'category' => 'sca', 'title' => 'Vite expuesto', 'package' => 'vite', 'package_version' => '8.0.13', 'fixed_version' => '8.3.7', 'cve' => 'CVE-2026-1']);
        $this->finding(['engine' => 'trivy', 'category' => 'sca', 'title' => 'brace-expansion', 'package' => 'brace-expansion', 'package_version' => '1.1.11', 'file' => 'apps/web/package-lock.json']);
        app(OrgContext::class)->runForOrg($this->org->id, fn () => SbomComponent::forceCreate(['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'name' => 'brace-expansion', 'version' => '1.1.11', 'ecosystem' => 'npm', 'first_seen_at' => now()]));

        $this->review();

        $this->assertStringContainsString('Librería: vite · versión instalada: 8.0.13 · versión que lo corrige: 8.3.7 · CVE-2026-1', $this->sent[0]);
        $this->assertStringContainsString('declarada en apps/web/package.json (solo desarrollo).', $this->sent[0]);
        $this->assertStringContainsString('la trae otra librería', $this->sent[0]);
    }

    public function test_si_github_no_responde_se_revisa_con_lo_que_hay(): void
    {
        $this->githubDown = true;
        $this->finding(['file' => 'app/A.php', 'line' => 3, 'snippet' => 'eval($x);']);
        $this->finding(['file' => 'app/B.php', 'line' => 3, 'snippet' => 'exec($x);']);

        $run = $this->review();

        $this->assertSame(['terminado', 2], [$run['status'], count($run['findings'])]);
        $this->assertCount(1, $this->github, 'no se insiste con cada archivo');
        $this->assertStringContainsString('no se pudo leer el repositorio', $this->sent[0]);
    }

    public function test_no_se_lee_otro_repositorio_que_no_sea_el_del_activo(): void
    {
        app(OrgContext::class)->runForOrg($this->org->id, fn () => SecAsset::whereKey($this->assetId)->update(['ref' => 'https://github.com/otro/portal-viejo', 'name' => 'otro/portal-viejo']));
        $this->finding(['file' => 'app/A.php', 'line' => 1]);
        $this->review();
        $this->assertSame([], $this->github);
    }

    public function test_cada_corrida_sigue_con_los_que_faltan_y_no_repite_los_que_no_cambiaron(): void
    {
        for ($i = 1; $i <= 57; $i++) {
            $this->finding(['title' => "Hallazgo {$i}", 'severity' => $i <= 5 ? 'critica' : 'alta']);
        }
        $est = $this->estimate();
        $this->assertSame([40, 57, 0, 17], [$est['findings'], $est['open'], $est['reviewed'], $est['left']]);
        $first = collect($this->review()['findings'])->pluck('finding_id');

        $est = $this->estimate();
        $this->assertSame([17, 57, 40, 0], [$est['findings'], $est['open'], $est['reviewed'], $est['left']]);
        $second = collect($this->review()['findings'])->pluck('finding_id');
        $this->assertCount(57, $first->concat($second)->unique());

        // Ya no queda nada; mover el código no cuenta como cambio, pero otra versión de la librería sí.
        $this->postJson('/api/proyectos/PCL/verificacion-ia', ['kind' => 'hallazgos', 'scope' => [], 'confirm' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'ya tienen opinión'));
        $this->asSystem(fn () => Finding::whereKey($first[0])->update(['line' => 99]));
        $this->assertSame(0, $this->estimate()['findings']);
        $this->asSystem(fn () => Finding::whereKey($first[0])->update(['package_version' => '9.9']));
        $this->assertSame([1, 56], [$this->estimate()['findings'], $this->estimate()['reviewed']]);

        // «Volver a revisar»: primero el que cambió y después los de opinión más antigua.
        $est = $this->estimate(['again' => true]);
        $this->assertSame([40, 0, 17], [$est['findings'], $est['reviewed'], $est['left']]);
        $ids = collect($this->review(['again' => true])['findings'])->pluck('finding_id');
        $this->assertTrue($ids->contains($first[0]));
        $this->assertCount(0, $ids->intersect($second));
    }

    public function test_los_que_la_ia_no_contesto_entran_en_la_siguiente(): void
    {
        foreach (range(1, 4) as $i) {
            $this->finding(['title' => "H{$i}"]);
        }
        $this->cut = true; // respuesta cortada: se rescatan las opiniones completas
        $run = $this->review();
        $this->assertCount(3, $run['findings']);
        $this->assertStringContainsString('no opinó sobre 1 hallazgo', $run['summary']['part_errors'][0]);
        $this->assertSame([1, 3], [$this->estimate()['findings'], $this->estimate()['reviewed']]);
    }

    public function test_al_pausar_y_reanudar_sigue_con_los_grupos_que_faltaban(): void
    {
        config(['queue.default' => 'database']);
        for ($i = 1; $i <= 12; $i++) {
            $this->finding(['title' => "H{$i}"]);
        }
        $url = '/api/proyectos/PCL/verificacion-ia';
        $id = $this->postJson($url, ['kind' => 'hallazgos', 'scope' => [], 'confirm' => true])->assertCreated()->json('data.id');
        $this->artisan('queue:work', ['connection' => 'ia', '--queue' => 'ia', '--once' => true]);
        $this->postJson("{$url}/{$id}/pausar")->assertOk();
        $this->postJson($url, ['kind' => 'hallazgos', 'scope' => [], 'confirm' => true])->assertCreated(); // otra corrida mientras tanto
        $this->postJson("{$url}/{$id}/reanudar")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Ya hay otro'));
        $this->asSystem(fn () => AiVerification::whereKeyNot($id)->update(['status' => 'cancelado']));
        $this->postJson("{$url}/{$id}/reanudar")->assertOk();
        $this->artisan('queue:work', ['connection' => 'ia', '--queue' => 'ia', '--stop-when-empty' => true]);

        $run = $this->getJson("{$url}/{$id}")->json('data');
        $this->assertSame(['terminado', 3, 12], [$run['status'], $run['parts_done'], count($run['findings'])]);
        $this->assertCount(3, $this->sent, 'los trabajos viejos no se pagan otra vez');
    }

    public function test_una_corrida_programada_sin_nada_nuevo_no_molesta_al_lider(): void
    {
        $profile = $this->postJson('/api/ia/perfiles', ['name' => 'Seguridad', 'kind' => 'hallazgos', 'mode' => 'revision'])->assertCreated()->json('data.id');
        $this->putJson("/api/proyectos/PCL/perfiles-ia/{$profile}", ['frequency' => 'diaria'])->assertOk();
        $this->asSystem(fn () => AiEvalSchedule::where('profile_id', $profile)->update(['next_run_at' => now()->subMinute()]));

        $this->artisan('tfa:ai-schedules')->assertSuccessful();

        $this->assertSame('sin_cambios', $this->asSystem(fn () => AiEvalSchedule::where('profile_id', $profile)->firstOrFail())->last_status);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('notices')->where('kind', 'ai_schedule')->count()));
    }

    public function test_encuentra_las_carpetas_de_pantallas_en_proyectos_de_distinta_forma(): void
    {
        $make = function (array $groups): array {
            $files = [];
            foreach ($groups as [$pattern, $count, $size]) {
                for ($i = 0; $i < $count; $i++) {
                    $files[] = ['path' => sprintf($pattern, $i), 'size' => $size];
                }
            }

            return $files;
        };
        // RRHH: monorepo con Laravel y Next.
        $this->assertSame(['apps/web', 'apps/site'], ScreenFolders::detect($make([['apps/api/app/M%d.php', 200, 5000], ['apps/api/resources/views/mail%d.blade.php', 2, 500], ['apps/web/components/C%d.tsx', 60, 5000], ['apps/web/lib/l%d.ts', 20, 3000], ['apps/site/app/p%d.tsx', 5, 5000], ['kit/prototipo/x%d.html', 9, 9000]])));
        // EDN: monorepo con NestJS (el servidor también es TypeScript).
        $this->assertSame(['apps/web', 'apps/movil', 'apps/app'], ScreenFolders::detect($make([['apps/app/lib/p%d.dart', 9, 5000], ['apps/app/android/MainActivity%d.kt', 1, 300], ['apps/api/src/s%d.ts', 80, 5000], ['apps/web/app/p%d.tsx', 40, 5000], ['apps/movil/app/p%d.tsx', 10, 5000]])));
        // TECS: React en src, con archivos sueltos en public.
        $this->assertSame(['rmd-app/src'], ScreenFolders::detect($make([['rmd-app/src/pages/P%d.jsx', 50, 5000], ['rmd-app/public/lib%d.js', 40, 5000], ['rmd-api/app/A%d.php', 50, 5000]])));
        // ES, Laravel clásico y un repositorio solo de frontend.
        $this->assertSame(['frontend'], ScreenFolders::detect($make([['backend/app/A%d.php', 90, 5000], ['frontend/components/C%d.tsx', 50, 5000], ['frontend/lib/l%d.ts', 9, 3000]])));
        $this->assertSame(['resources'], ScreenFolders::detect($make([['app/A%d.php', 90, 5000], ['resources/views/v%d.blade.php', 30, 3000], ['resources/js/j%d.js', 5, 3000]])));
        $this->assertSame(['src'], ScreenFolders::detect($make([['src/c%d.vue', 30, 3000], ['src/api/a%d.ts', 5, 1000]])));
        $this->assertSame([], ScreenFolders::detect($make([['app/A%d.php', 90, 5000], ['docs/d%d.html', 9, 500]])));
    }

    public function test_pantallas_usa_las_carpetas_encontradas_y_si_no_hay_pide_elegir(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->files["apps/web/src/P{$i}.tsx"] = str_repeat('x', 1000);
            $this->files["apps/api/app/A{$i}.php"] = str_repeat('y', 1000);
        }
        $scope = ['asset_id' => $this->assetId, 'focus' => 'pantallas'];
        $est = $this->postJson('/api/proyectos/PCL/verificacion-ia/estimar', ['kind' => 'completa', 'scope' => $scope])->assertOk()->json('data');
        $this->assertSame([['apps/web/src'], 5, false], [$est['detected'], $est['files'], $est['needs_folders']]);
        // La revisión del código no cambia: sin carpetas es todo.
        $code = $this->postJson('/api/proyectos/PCL/verificacion-ia/estimar', ['kind' => 'completa', 'scope' => ['focus' => 'codigo'] + $scope])->assertOk()->json('data');
        $this->assertSame([[], 10], [$code['detected'], $code['files']]);
        // Al correr sin carpetas (como los perfiles programados), quedan guardadas las encontradas.
        $id = $this->postJson('/api/proyectos/PCL/verificacion-ia', ['kind' => 'completa', 'scope' => $scope, 'confirm' => true])->assertCreated()->json('data.id');
        $this->assertSame(['apps/web/src'], $this->asSystem(fn () => AiVerification::findOrFail($id))->scope['folders']);

        $this->asSystem(fn () => AiVerification::query()->update(['status' => 'terminado']));
        $this->files = ['app/A.php' => 'x', 'app/B.php' => 'y'];
        $this->assertTrue($this->postJson('/api/proyectos/PCL/verificacion-ia/estimar', ['kind' => 'completa', 'scope' => $scope])->assertOk()->json('data.needs_folders'));
        $this->postJson('/api/proyectos/PCL/verificacion-ia', ['kind' => 'completa', 'scope' => $scope, 'confirm' => true])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'No encontramos las carpetas'));
    }

    /** @param  array<string, mixed>  $extra */
    private function finding(array $extra): int
    {
        return app(OrgContext::class)->runForOrg($this->org->id, fn () => Finding::forceCreate($extra + ['org_id' => $this->org->id, 'project_id' => $this->projectId, 'asset_id' => $this->assetId, 'fingerprint' => hash('sha256', uniqid('', true)),
            'title' => 'Hallazgo', 'category' => 'sast', 'engine' => 'opengrep', 'severity' => 'alta', 'priority' => 'alta', 'status' => 'nuevo', 'first_seen_at' => now(), 'last_seen_at' => now()])->id);
    }

    /** @return array<string, mixed> */
    private function estimate(array $scope = []): array
    {
        return $this->postJson('/api/proyectos/PCL/verificacion-ia/estimar', ['kind' => 'hallazgos', 'scope' => $scope])->assertOk()->json('data');
    }

    /** @return array<string, mixed> */
    private function review(array $scope = []): array
    {
        $id = $this->postJson('/api/proyectos/PCL/verificacion-ia', ['kind' => 'hallazgos', 'scope' => $scope, 'confirm' => true])->assertCreated()->json('data.id');

        return $this->getJson("/api/proyectos/PCL/verificacion-ia/{$id}")->assertOk()->json('data');
    }
}
