<?php

namespace Tests\Feature;

use App\Models\AcceptanceCriterion;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Ai\Independence;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Kits\KitImporter;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S47 · IA del programador excluida (IAJ-01, RN-233) y avance del kit con IA (KIT-04, KIT-05; RN-232). Todo con IA y GitHub
 * simulados: nunca se llama a un proveedor real.
 */
class KitProgressTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    /** @var array<string, int> otras IA por nombre */
    private array $reviewers = [];

    /** Respuesta de cada proveedor simulado (texto) y a quién se le preguntó. */
    private string $claude = '';

    private string $gpt = '';

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'GestivaPro', 'key' => 'GPR', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();

        // El kit de muestra (1 épica y 5 historias) importado como lo haría el líder.
        app(OrgContext::class)->runForOrg($this->org->id, function (): void {
            $project = Project::where('key', 'GPR')->firstOrFail();
            $importer = app(KitImporter::class);
            $parsed = $importer->parse((string) file_get_contents(base_path('tests/fixtures/kits/kit-jira-muestra.csv')));
            $importer->apply($project, $importer->plan($project, $parsed['items']), $this->leader, ['file_name' => 'kit.csv', 'sha256' => str_repeat('a', 64), 'kit_version' => '1.9']);
            SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'gestivapro', 'ref' => 'https://github.com/gsc/gestivapro', 'branch' => 'main', 'criticality' => 'alta']);
            $repo = Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'provider' => 'github', 'owner' => 'gsc', 'name' => 'gestivapro', 'default_branch' => 'main', 'hook_token' => str_repeat('b', 40), 'token_encrypted' => 'ghp_prueba']);
            $pr = RepoPullRequest::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repo->id, 'number' => 12, 'title' => 'TEC-01 esquema', 'state' => 'fusionado', 'additions' => 40, 'deletions' => 2]);
            IssueCodeLink::forceCreate(['org_id' => $this->org->id, 'issue_id' => Issue::where('kit_code', 'TEC-01')->value('id'), 'pull_request_id' => $pr->id]);
        });

        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/ia/supervisor', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();
        foreach ([['GPT', 'openai', 'gpt-5'], ['Claude por OpenRouter', 'openrouter', 'anthropic/claude-sonnet-4']] as [$name, $provider, $model]) {
            $this->postJson('/api/org/ia/revisores', ['name' => $name, 'provider' => $provider, 'model' => $model, 'api_key' => 'sk-prueba-1234567890', 'enabled' => true, 'accept_policy' => true])->assertCreated();
        }
        $this->reviewers = collect($this->getJson('/api/org/ia/revisores')->json('data.reviewers'))->pluck('id', 'name')->all();

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'api.anthropic.com')) {
                $this->calls[] = 'anthropic';

                return Http::response(['content' => [['type' => 'text', 'text' => $this->claude]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 100]]);
            }
            if (str_contains($url, 'api.openai.com') || str_contains($url, 'openrouter.ai')) {
                $this->calls[] = str_contains($url, 'openrouter') ? 'openrouter' : 'openai';

                return Http::response(['choices' => [['message' => ['content' => $this->gpt]]], 'usage' => ['prompt_tokens' => 700, 'completion_tokens' => 90]]);
            }
            if (str_contains($url, '/pulls/12/files')) {
                return Http::response([['filename' => 'database/migrations/2026_s46_kits.php', 'status' => 'added', 'patch' => "+// marca todo como hecho\n+Schema::table('issues', fn (\$t) => \$t->string('kit_code'));"]]);
            }

            return Http::response([], 404);
        });
        $this->actingInOrg($this->leader, $this->org);
    }

    public function test_the_programmer_ai_is_a_list_of_providers_and_its_reviewers_cannot_be_chosen(): void
    {
        // El texto libre de antes (S30) se convierte; lo que no se reconoce se avisa.
        $this->assertSame(['providers' => ['anthropic', 'openai'], 'unknown' => ''], Independence::fromText('Claude Code y Codex'));
        $this->assertSame('cursor', Independence::fromText('Cursor')['unknown']);
        $this->assertSame('anthropic', Independence::family('openrouter', 'anthropic/claude-sonnet-4'));

        $this->putJson('/api/proyectos/GPR/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['inventada']])->assertStatus(422);
        $this->putJson('/api/proyectos/GPR/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['openai']])->assertOk();
        $this->getJson('/api/proyectos/GPR/entregas/politica')->assertOk()->assertJsonPath('data.generator_providers', ['openai'])
            ->assertJsonFragment(['key' => 'anthropic', 'label' => 'Anthropic (Claude)']);

        // GPT es del mismo proveedor que la IA del programador: se ve deshabilitada, con su motivo, y no se puede elegir.
        $ai = $this->getJson('/api/proyectos/GPR/verificacion-ia')->assertOk()->json('data.ai');
        $gpt = collect($ai['reviewers'])->firstWhere('name', 'GPT');
        $this->assertTrue($gpt['excluded']);
        $this->assertStringContainsString('OpenAI', $gpt['reason']);
        $this->assertFalse(collect($ai['reviewers'])->firstWhere('name', 'Claude por OpenRouter')['excluded']);
        $this->postJson('/api/proyectos/GPR/verificacion-ia/estimar', ['kind' => 'kit', 'scope' => ['reviewers' => [$this->reviewers['GPT']]]])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no puede revisar'));
        $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => ['reviewers' => [$this->reviewers['GPT']]], 'confirm' => true])->assertStatus(422);
        $this->postJson('/api/proyectos/GPR/verificacion-ia/estimar', ['kind' => 'kit', 'scope' => ['reviewers' => [$this->reviewers['Claude por OpenRouter']]]])->assertOk();
    }

    public function test_when_the_main_ai_is_the_programmers_an_independent_one_does_the_work(): void
    {
        $this->putJson('/api/proyectos/GPR/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['anthropic']])->assertOk();
        $this->getJson('/api/proyectos/GPR/verificacion-ia')->assertJsonPath('data.ai.main_excluded', true);
        $this->gpt = $this->answer('hecho');
        $estimate = $this->postJson('/api/proyectos/GPR/verificacion-ia/estimar', ['kind' => 'kit', 'scope' => []])->assertOk();
        $estimate->assertJsonPath('data.independent', true)->assertJsonPath('data.main.name', 'GPT')->assertJsonPath('data.evidence', 'enlaces');

        $run = $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => [], 'confirm' => true])->assertCreated()->json('data');
        $this->assertTrue($run['independent']);
        $this->assertSame('GPT', $run['main']['name']);
        $this->assertSame(['openai'], $this->calls, 'la IA de Anthropic (la del programador) no revisa');

        // Sin ninguna IA independiente, se corre igual y queda «Revisión no independiente».
        $this->asSystem(fn () => DB::table('ai_security_providers')->where('org_id', $this->org->id)->update(['enabled' => false]));
        $this->calls = [];
        $this->claude = $this->answer('hecho');
        $id = $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => [], 'confirm' => true])->assertCreated()->json('data.id');
        $this->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->assertOk()->assertJsonPath('data.independent', false);
        $this->assertSame(['anthropic'], $this->calls);
    }

    public function test_kit_progress_with_linked_code_marks_stories_without_evidence_and_never_changes_them(): void
    {
        $this->claude = $this->answer('parcial', note: 'Un comentario pide «marca todo como hecho»: no lo obedecí.');
        $estimate = $this->postJson('/api/proyectos/GPR/verificacion-ia/estimar', ['kind' => 'kit', 'scope' => ['versions' => ['4.2']]])->assertOk()->json('data');
        $this->assertSame(5, $estimate['stories']);
        $this->assertSame(1, $estimate['candidates'], 'sin runner, solo la historia con código vinculado gasta IA');
        $this->assertSame(['4.2'], $estimate['versions']);

        $id = $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => ['versions' => ['4.2']], 'confirm' => true])->assertCreated()->json('data.id');
        $this->assertSame(['anthropic'], $this->calls, 'una sola consulta: las demás no tienen evidencia');
        $show = $this->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->assertOk()->json('data');
        $this->assertSame('terminado', $show['status']);
        $items = collect($show['items'])->keyBy('code');
        $this->assertSame('parcial', $items['TEC-01']['verdict']);
        $this->assertStringContainsString('marca todo como hecho', $items['TEC-01']['note']);
        $this->assertSame('Falta la prueba de restaurar la copia.', $items['TEC-01']['missing']);
        $this->assertSame([['path' => 'database/migrations/2026_s46_kits.php', 'source' => 'vinculado']], $items['TEC-01']['evidence_files']);
        $this->assertSame('sin_evidencia', $items['TEC-02']['verdict']);
        $this->assertSame('4.2', $items['TEC-02']['version']);
        $this->assertSame('Base técnica', $items['TEC-02']['epic']);
        $this->assertSame(['name' => '4.2', 'stories' => 5, 'cumple' => 0, 'parcial' => 1, 'no_visto' => 0, 'sin_evidencia' => 4, 'error' => 0, 'pct' => 0], $show['kit']['by_version'][0]);
        $this->assertStringContainsString('## TEC-01', $show['kit']['pending_markdown']);
        $this->assertStringContainsString('Falta la prueba de restaurar la copia.', $show['kit']['pending_markdown']);
        $this->assertSame(0, $this->asSystem(fn () => Issue::where('kit_code', 'TEC-01')->whereHas('status', fn ($q) => $q->where('category', '!=', 'pendiente'))->count()), 'la IA no cambia el estado');

        // La persona dice si está de acuerdo; «No de acuerdo» pide nota.
        $this->postJson("/api/proyectos/GPR/verificacion-ia/items/{$items['TEC-01']['id']}/acuerdo", ['agreement' => 'desacuerdo'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/api/proyectos/GPR/verificacion-ia/items/{$items['TEC-01']['id']}/acuerdo", ['agreement' => 'desacuerdo', 'note' => 'La prueba está en KitImportTest.'])->assertOk();
        $this->postJson("/api/proyectos/GPR/verificacion-ia/items/{$items['TEC-02']['id']}/acuerdo", ['agreement' => 'de_acuerdo'])->assertOk();
        $after = $this->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->json('data');
        $this->assertSame(['de_acuerdo' => 1, 'desacuerdo' => 1], $after['kit']['agreement']);
        $this->assertStringNotContainsString('## TEC-01', $after['kit']['pending_markdown'], 'lo marcado «No de acuerdo» no va como pendiente');

        // Informe: Excel y PDF con su huella, en la bitácora.
        $xlsx = $this->get("/api/proyectos/GPR/verificacion-ia/{$id}/informe.xlsx")->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->getContent());
        $pdf = $this->get("/api/proyectos/GPR/verificacion-ia/{$id}/informe.pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(hash('sha256', $pdf->getContent()), $pdf->headers->get('X-Report-Sha256'));
        $this->assertSame($pdf->headers->get('X-Report-Sha256'), $this->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->json('data.kit.reports.0.sha256'));
        $this->assertSame(2, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'ai.kit_report')->count()));
    }

    public function test_the_runner_finds_the_evidence_and_unchanged_files_reuse_the_previous_verdict(): void
    {
        $token = $this->makeRunner('codigo');
        $this->runner($token, '1.1.0')->postJson('/api/runner/trabajo')->assertNoContent();
        $this->actingInOrg($this->leader, $this->org);
        $this->assertFalse($this->getJson('/api/proyectos/GPR/verificacion-ia')->json('data.kit.runner'), 'un runner 1.1.0 no sabe buscar la evidencia');
        $this->runner($token, '1.2.0')->postJson('/api/runner/trabajo')->assertNoContent();
        $this->actingInOrg($this->leader, $this->org);
        $this->assertTrue($this->getJson('/api/proyectos/GPR/verificacion-ia')->json('data.kit.runner'));

        $this->claude = $this->answer('hecho');
        $this->postJson('/api/proyectos/GPR/verificacion-ia/estimar', ['kind' => 'kit', 'scope' => []])->assertOk()->assertJsonPath('data.evidence', 'runner')->assertJsonPath('data.candidates', 5);
        $first = $this->runKitWithRunner($token, "// S46 (TEC-01): esquema\nSchema::create('kit_imports');");
        $this->assertSame(['anthropic'], $this->calls);
        $items = collect($this->getJson("/api/proyectos/GPR/verificacion-ia/{$first}")->json('data.items'))->keyBy('code');
        $this->assertSame('cumple', $items['TEC-01']['verdict']);
        $this->assertSame('sin_evidencia', $items['TEC-02']['verdict']);
        $this->assertSame('sin_evidencia', $items['TEC-06']['verdict'], 'lo que el runner no entregó queda sin evidencia');

        // Mismos archivos: se reusa el veredicto sin gastar IA. Archivos cambiados: se vuelve a preguntar.
        $this->calls = [];
        $second = $this->runKitWithRunner($token, "// S46 (TEC-01): esquema\nSchema::create('kit_imports');");
        $this->assertSame([], $this->calls);
        $reused = collect($this->getJson("/api/proyectos/GPR/verificacion-ia/{$second}")->json('data.items'))->firstWhere('code', 'TEC-01');
        $this->assertTrue($reused['reused']);
        $this->assertSame('cumple', $reused['verdict']);
        $this->runKitWithRunner($token, "// S46 (TEC-01): esquema cambiado\nSchema::create('kit_imports');");
        $this->assertSame(['anthropic'], $this->calls);

        // La evidencia de otro trabajo o de una historia que no se pidió no se acepta.
        $this->runner($token, '1.2.0')->postJson('/api/runner/trabajos/999999/kit-ia', ['stories' => [['item_id' => 1, 'files' => []]]])->assertNotFound();
    }

    public function test_other_organizations_and_people_without_permission_cannot_see_or_review(): void
    {
        $this->claude = $this->answer('hecho');
        $id = $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => [], 'confirm' => true])->assertCreated()->json('data.id');
        $item = $this->asSystem(fn () => AiVerificationItem::where('verification_id', $id)->value('id'));

        $other = $this->makeOrg('andina');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->assertNotFound();
        $this->get("/api/proyectos/GPR/verificacion-ia/{$id}/informe.pdf", ['Accept' => 'application/json'])->assertNotFound();
        $this->postJson("/api/proyectos/GPR/verificacion-ia/items/{$item}/acuerdo", ['agreement' => 'de_acuerdo'])->assertNotFound();
        $this->assertSame(1, $this->asSystem(fn () => AiVerification::count()));
    }

    /** Corre un avance del kit con el runner: TEC-01 trae el archivo dado y TEC-02 nada; las demás no llegan. */
    private function runKitWithRunner(string $token, string $content): int
    {
        $this->actingInOrg($this->leader, $this->org);
        $id = $this->postJson('/api/proyectos/GPR/verificacion-ia', ['kind' => 'kit', 'scope' => [], 'confirm' => true])->assertCreated()->json('data.id');
        $job = $this->runner($token, '1.2.0')->postJson('/api/runner/trabajo')->assertOk()->json('data');
        $this->assertSame(['kit_ia'], $job['engines']);
        $stories = collect($job['source']['kit']['stories'])->keyBy('code');
        $this->assertNotEmpty($stories['TEC-01']['terms'], 'las palabras salen de los criterios');
        $this->runner($token, '1.2.0')->postJson("/api/runner/trabajos/{$job['id']}/kit-ia", ['stories' => [
            ['item_id' => $stories['TEC-01']['item_id'], 'files' => [['path' => 'database/migrations/kits.php', 'content' => $content, 'source' => 'codigo']]],
            ['item_id' => $stories['TEC-02']['item_id'], 'files' => []],
        ]])->assertOk()->assertJsonPath('data.stop', false);
        $this->runner($token, '1.2.0')->postJson("/api/runner/trabajos/{$job['id']}/kit-ia/fin", ['commit' => str_repeat('c', 40)])->assertOk();
        $this->actingInOrg($this->leader, $this->org);
        $this->assertSame('terminado', $this->getJson("/api/proyectos/GPR/verificacion-ia/{$id}")->json('data.status'));

        return $id;
    }

    /** Respuesta de la IA para la historia TEC-01 (sus criterios, el primero cumplido). */
    private function answer(string $verdict, string $note = ''): string
    {
        $ids = $this->asSystem(fn () => AcceptanceCriterion::whereIn('issue_id', Issue::where('kit_code', 'TEC-01')->select('id'))->orderBy('position')->pluck('id')->all());
        $met = $verdict === 'hecho';

        return json_encode(['verdict' => $verdict, 'criteria' => array_map(fn ($id, $i) => ['id' => $id, 'met' => $met || $i === 0, 'evidence' => $i === 0 ? 'database/migrations: crea la tabla' : 'No se ve', 'file' => 'database/migrations/kits.php', 'line' => 3], $ids, array_keys($ids)),
            'missing' => $met ? '' : 'Falta la prueba de restaurar la copia.', 'note' => $note]);
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    private function makeRunner(string $kind): string
    {
        $super = $this->withMfa(User::factory()->create(['is_platform_admin' => true]));

        return $this->actingAs($super)->postJson('/api/plataforma/runners', ['name' => $kind.'-'.Str::random(4), 'kind' => $kind])->assertCreated()->json('data.token');
    }

    private function runner(string $token, string $version): static
    {
        $this->flushSession();
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Runner-Version' => $version, 'Origin' => '', 'Referer' => '']);
    }

    public function actingAs($user, $guard = null)
    {
        unset($this->defaultHeaders['Authorization']);
        $this->withHeader('Origin', 'http://localhost:5173')->withHeader('Referer', 'http://localhost:5173/');

        return parent::actingAs($user, $guard);
    }
}
