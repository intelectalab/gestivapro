<?php

namespace Tests\Feature;

use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Help\HelpIndex;
use App\Support\Help\ProjectFacts;
use App\Support\Kits\KitImporter;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S49 (AYU-02, RN-239) · La ayuda responde por el estado de los proyectos con los datos de solo lectura que la persona ya
 * puede ver (las mismas consultas y permisos de la cartera). Un proyecto que no ve y los pedidos de acción se contestan
 * sin IA. La IA siempre es simulada.
 */
class HelpProjectDataTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    private User $outsider;

    private string $aiAnswer = '';

    /** @var list<string> */
    private array $aiBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        HelpIndex::forget();
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->outsider = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'BoticaPro', 'key' => 'BOT', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos', ['name' => 'Agenda Dent', 'key' => 'AGD', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();

        app(OrgContext::class)->runForOrg($this->org->id, function (): void {
            $project = Project::where('key', 'BOT')->firstOrFail();
            $importer = app(KitImporter::class);
            $parsed = $importer->parse((string) file_get_contents(base_path('tests/fixtures/kits/kit-jira-muestra.csv')));
            $importer->apply($project, $importer->plan($project, $parsed['items']), $this->leader, ['file_name' => 'kit.csv', 'sha256' => str_repeat('a', 64), 'kit_version' => '1.9']);
            $run = AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'kit', 'status' => 'terminado', 'scope' => ['independent' => true], 'finished_at' => now()->subDay()]);
            foreach (Issue::where('project_id', $project->id)->whereNotNull('kit_code')->where('kit_status', 'vigente')->get() as $issue) {
                AiVerificationItem::forceCreate(['org_id' => $this->org->id, 'verification_id' => $run->id, 'issue_id' => $issue->id,
                    'verdict' => $issue->kit_code === 'TEC-01' ? 'cumple' : 'parcial', 'missing' => $issue->kit_code === 'TEC-02' ? 'Falta la pantalla de reimportación.' : null]);
            }
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'botica', 'ref' => 'https://github.com/gsc/botica', 'branch' => 'main', 'criticality' => 'alta']);
            Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('f', 64), 'title' => 'Inyección SQL en ventas',
                'category' => 'sast', 'engine' => 'opengrep', 'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'file' => 'app/Ventas.php', 'line' => 3,
                'snippet' => 'SELECT * FROM ventas WHERE id = $_GET[id] -- NO-DEBE-SALIR', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        });
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/ia/asistente', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();
        Http::fake(function (HttpRequest $request) {
            $this->aiBodies[] = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return Http::response(['content' => [['type' => 'text', 'text' => $this->aiAnswer]], 'usage' => ['input_tokens' => 600, 'output_tokens' => 90]]);
        });
    }

    public function test_the_help_answers_about_a_project_with_the_data_the_person_can_see_and_links_each_figure(): void
    {
        $this->aiAnswer = json_encode(['answer' => 'BoticaPro tiene 20 % del kit hecho y 1 hallazgo crítico abierto.', 'found' => true,
            'sources' => [['kind' => 'pantalla', 'ref' => '/proyectos/BOT/verificacion-ia?tab=kit'], ['kind' => 'pantalla', 'ref' => '/proyectos/BOT/seguridad/hallazgos'], ['kind' => 'pantalla', 'ref' => '/proyectos/AGD/inventada']], 'suggest_person' => false]);
        $res = $this->actingInOrg($this->leader, $this->org)->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cuánto avance tiene BoticaPro?']]])->assertOk();
        $res->assertJsonPath('data.found', true);
        $this->assertSame(['/proyectos/BOT/verificacion-ia?tab=kit', '/proyectos/BOT/seguridad/hallazgos'], array_column($res->json('data.sources'), 'ref'), 'solo se citan las pantallas que venían en los datos');
        $sent = end($this->aiBodies);
        $this->assertStringContainsString('avance del kit 20 % de 5 historias', $sent);
        $this->assertStringContainsString('Inyección SQL en ventas', $sent);
        $this->assertStringNotContainsString('NO-DEBE-SALIR', $sent, 'nunca salen fragmentos de código');
        $this->assertStringNotContainsString('Agenda Dent', $sent, 'solo el proyecto nombrado');

        // «¿Qué le falta a TEC-02?»: la historia del kit con lo que dijo la última verificación.
        $this->aiAnswer = json_encode(['answer' => 'Falta la pantalla de reimportación.', 'found' => true, 'sources' => [['kind' => 'pantalla', 'ref' => '/proyectos/BOT/verificacion-ia?tab=kit']], 'suggest_person' => false]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Qué le falta a TEC-02?']]])->assertOk()->assertJsonPath('data.found', true);
        $sent = end($this->aiBodies);
        $this->assertStringContainsString('Falta la pantalla de reimportación.', $sent);
        $this->assertStringContainsString('cumple en parte', $sent);

        // Sin proyecto nombrado: la cartera de quien pregunta (los dos proyectos del líder), del de más riesgo al de menos.
        $this->aiAnswer = json_encode(['answer' => 'Agenda Dent no tiene repositorio.', 'found' => true, 'sources' => [['kind' => 'pantalla', 'ref' => '/cartera']], 'suggest_person' => false]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Qué proyecto lleva más días sin commits?']]])->assertOk()->assertJsonPath('data.sources.0.ref', '/cartera');
        $sent = end($this->aiBodies);
        $this->assertStringContainsString('BoticaPro (clave BOT)', $sent);
        $this->assertStringContainsString('Agenda Dent (clave AGD)', $sent);

        // En la pantalla de un proyecto, «¿cómo va?» habla de ese proyecto.
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo va el avance?']], 'project_key' => 'AGD'])->assertOk();
        $sent = end($this->aiBodies);
        $this->assertStringContainsString('Agenda Dent (clave AGD)', $sent);
        $this->assertStringNotContainsString('BoticaPro', $sent);

        // Una pregunta de cómo usar el sistema no lleva datos de proyectos.
        $this->aiAnswer = json_encode(['answer' => 'Esto no está en la ayuda.', 'found' => false, 'sources' => [], 'suggest_person' => true]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo cambio mi foto de perfil?']]])->assertOk();
        $this->assertStringNotContainsString('Datos de solo lectura', end($this->aiBodies));
    }

    public function test_a_person_without_access_is_told_so_without_ai_and_actions_are_never_done(): void
    {
        $calls = count($this->aiBodies);

        // Quien no tiene acceso a BoticaPro pregunta por ella: «No tienes acceso», sin llamar a la IA.
        $this->actingInOrg($this->outsider, $this->org)->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cuánto avance tiene BoticaPro?']]])
            ->assertOk()->assertJsonPath('data.answer', ProjectFacts::DENIED)->assertJsonPath('data.found', false);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿qué le pasa a bot?']]])->assertOk()->assertJsonPath('data.answer', ProjectFacts::DENIED);

        // Tampoco se cuela por la pantalla ni por la cartera: un proyecto que no ve no sale en los datos.
        $this->aiAnswer = json_encode(['answer' => 'No tienes proyectos.', 'found' => false, 'sources' => [], 'suggest_person' => true]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo van los proyectos?']], 'project_key' => 'BOT'])->assertOk();
        $sent = end($this->aiBodies);
        $this->assertStringNotContainsString('BoticaPro', $sent);
        $this->assertStringContainsString('la persona no tiene proyectos a la vista', $sent);

        // «Aprueba la entrega 12»: no se aprueba nada, no se llama a la IA y se dice dónde hacerlo.
        $before = count($this->aiBodies);
        $res = $this->actingInOrg($this->leader, $this->org)->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => 'Aprueba la entrega 12 de BoticaPro']]])->assertOk();
        $res->assertJsonPath('data.sources.0.ref', '/proyectos/BOT/entregas');
        $this->assertStringContainsString('No puedo hacer cambios', $res->json('data.answer'));
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Puedes correr el análisis del kit?']], 'project_key' => 'BOT'])
            ->assertOk()->assertJsonPath('data.sources.0.ref', '/proyectos/BOT/verificacion-ia');
        $this->assertSame($before, count($this->aiBodies));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('ai_verifications')->where('status', '!=', 'terminado')->count()));

        // Una pregunta de «cómo» sí va a la ayuda: no es un pedido de acción.
        $this->aiAnswer = json_encode(['answer' => '1. Abre la entrega.', 'found' => true, 'sources' => [['kind' => 'articulo', 'ref' => 'importar-un-kit']], 'suggest_person' => false]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo apruebo una entrega?']], 'slugs' => ['importar-un-kit']])->assertOk();
        $this->assertSame($before + 1, count($this->aiBodies));
        $this->assertGreaterThan($calls, count($this->aiBodies));
        $this->assertSame(4, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'help.ask')->where(fn ($q) => $q->where('summary', 'like', 'Pidió una acción%')->orWhere('summary', 'like', 'Preguntó por un proyecto que no ve%'))->count()));
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
