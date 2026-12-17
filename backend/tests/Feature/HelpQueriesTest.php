<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Help\HelpIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S48 · Consultas: ayuda con los artículos del sistema (AYU-01, RN-239) y preguntar a una persona (AYU-03, DT-23). La IA
 * siempre es simulada.
 */
class HelpQueriesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    private User $client;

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
        $this->client = $this->makeMember($this->org, 'usuario');
        Http::fake(function (HttpRequest $request) {
            $this->aiBodies[] = json_encode($request->data());

            return Http::response(['content' => [['type' => 'text', 'text' => $this->aiAnswer]], 'usage' => ['input_tokens' => 400, 'output_tokens' => 80]]);
        });
    }

    public function test_the_help_answers_only_with_server_articles_and_says_when_it_is_not_there(): void
    {
        // El índice del servidor está al día con los artículos de la pantalla (lo genera npm run help:index).
        $this->assertSame('importar-un-kit', HelpIndex::search('¿Cómo importo un kit de Jira?')[0]['slug']);

        // Sin IA: se avisa y quedan los artículos (los busca la pantalla) y preguntar a una persona.
        $this->actingInOrg($this->client, $this->org)->getJson('/api/ayuda/estado')->assertOk()->assertJsonPath('data.ai', false);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo importo un kit?']]])->assertStatus(422)->assertJsonPath('code', 'ai_off');

        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/ia/asistente', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();

        // Una persona que no trabaja en proyectos (un cliente) también usa la ayuda.
        $this->aiAnswer = json_encode(['answer' => "1. Abre el proyecto.\n2. Entra a «Importar kit».", 'found' => true, 'sources' => [['kind' => 'articulo', 'ref' => 'importar-un-kit']], 'suggest_person' => false]);
        $ok = $this->actingInOrg($this->client, $this->org)->postJson('/api/ayuda/consulta', [
            'messages' => [['role' => 'user', 'content' => '¿Cómo importo un kit? Mi clave es ghp_abcdefghijklmnopqrstuvwxyz0123456789']],
            'slugs' => ['importar-un-kit'], 'screen' => ['path' => '/proyectos/GPR/importar-kit', 'title' => 'Importar kit'],
        ])->assertOk();
        $ok->assertJsonPath('data.found', true)->assertJsonPath('data.sources.0.ref', 'importar-un-kit')->assertJsonPath('data.sources.0.title', 'Importar el backlog de un kit');
        $sent = end($this->aiBodies);
        $this->assertStringContainsString('CSV de Jira', $sent, 'el texto del artículo sale del servidor');
        $this->assertStringNotContainsString('ghp_abcdefghijklmnopqrstuvwxyz0123456789', $sent, 'las claves no salen hacia la IA');

        // Si la IA cita algo que no se le dio, o dice que no está, la respuesta es «Esto no está en la ayuda».
        $this->aiAnswer = json_encode(['answer' => 'Haz clic en «Borrar todo».', 'found' => true, 'sources' => [['kind' => 'articulo', 'ref' => 'inventado']], 'suggest_person' => false]);
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo cambio el logo del avión?']], 'slugs' => ['no-existe']])
            ->assertOk()->assertJsonPath('data.found', false)->assertJsonPath('data.answer', 'Esto no está en la ayuda.')->assertJsonPath('data.suggest_person', true);
        $this->aiAnswer = 'no es JSON';
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => '¿Cómo se cambia el color del logo?']]])->assertOk()->assertJsonPath('data.found', false);
        // S49 (AYU-02): un pedido de acción no llega a la IA; se dice dónde hacerlo.
        $this->postJson('/api/ayuda/consulta', ['messages' => [['role' => 'user', 'content' => 'Aprueba la entrega 12']]])->assertOk()->assertJsonPath('data.sources.0.ref', '/entregas');

        $this->assertSame(3, $this->asSystem(fn () => DB::table('ai_evaluations')->where('usage', 'ayuda')->count()));
        $this->assertSame(4, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'help.ask')->count()));
    }

    public function test_a_question_to_a_person_reaches_the_responders_and_the_answer_comes_back(): void
    {
        // Pregunta un cliente: llega a los administradores (responsables de fábrica).
        $id = $this->actingInOrg($this->client, $this->org)->postJson('/api/ayuda/consultas', [
            'question' => '¿Dónde veo el informe de mi auditoría?', 'conversation' => [['role' => 'user', 'content' => '¿informe?'], ['role' => 'assistant', 'content' => 'Esto no está en la ayuda.']],
            'screen' => ['path' => '/portal', 'title' => 'Portal del cliente'],
        ])->assertCreated()->json('data.id');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notices')->where('kind', 'help_query')->where('user_id', $this->admin->id)->count()));
        $this->getJson('/api/ayuda/consultas')->assertOk()->assertJsonCount(1, 'data.rows');
        $this->getJson('/api/ayuda/consultas?bandeja=1')->assertForbidden();
        $evil = $this->postJson('/api/ayuda/consultas', ['question' => 'Otra duda cualquiera', 'screen' => ['path' => 'javascript:alert(1)', 'title' => 'x']])->assertCreated();
        $this->assertNull($evil->json('data.screen_path'), 'solo direcciones internas');
        $this->postJson('/api/ayuda/consultas', ['question' => 'Y otra más', 'screen' => ['path' => '//malo.example/x']])->assertCreated()->assertJsonPath('data.screen_path', null);

        // Otra persona de la organización no la ve.
        $this->actingInOrg($this->leader, $this->org)->getJson("/api/ayuda/consultas/{$id}")->assertNotFound();
        $this->getJson('/api/ayuda/consultas')->assertOk()->assertJsonCount(0, 'data.rows');

        // El administrador responde y marca «Falta en la ayuda»: avisa a quien preguntó y queda en «Artículos por escribir».
        $this->actingInOrg($this->admin, $this->org)->getJson('/api/ayuda/consultas?bandeja=1')->assertOk()->assertJsonPath('data.rows.0.status', 'pendiente');
        $show = $this->getJson("/api/ayuda/consultas/{$id}")->assertOk();
        $this->assertSame(['ayuda', 'pregunta'], array_column($show->json('data.messages'), 'kind'));
        $this->postJson("/api/ayuda/consultas/{$id}/mensajes", ['body' => 'En Portal del cliente › Auditorías, botón «Ver informe».', 'missing_help' => true])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notices')->where('kind', 'help_query')->where('user_id', $this->client->id)->count()));
        $missing = $this->getJson('/api/ayuda/articulos-por-escribir')->assertOk()->json('data.0');
        $this->assertSame('¿Dónde veo el informe de mi auditoría?', $missing['question']);
        $this->assertStringContainsString('Ver informe', $missing['draft']);

        // Quien preguntó repregunta en el mismo hilo (vuelve a pendiente) y la cierra.
        $this->actingInOrg($this->client, $this->org)->getJson("/api/ayuda/consultas/{$id}")->assertJsonPath('data.status', 'respondida');
        $this->postJson("/api/ayuda/consultas/{$id}/mensajes", ['body' => 'No veo el botón.'])->assertOk();
        $this->getJson("/api/ayuda/consultas/{$id}")->assertJsonPath('data.status', 'pendiente');
        $this->getJson('/api/ayuda/articulos-por-escribir')->assertForbidden();
        $this->postJson("/api/ayuda/consultas/{$id}/cerrar")->assertOk();

        // La organización elige otra responsable: el administrador deja de ver la bandeja.
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/consultas/responsables', ['responders' => [$this->leader->id]])->assertOk();
        $this->getJson('/api/ayuda/consultas?bandeja=1')->assertForbidden();
        $this->actingInOrg($this->leader, $this->org)->getJson('/api/ayuda/consultas?bandeja=1')->assertOk()->assertJsonCount(3, 'data.rows');
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/consultas/responsables', ['responders' => [999999]])->assertStatus(422);

        // Otra organización: no encontrada.
        $other = $this->makeOrg('andina');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->actingInOrg($outsider, $other)->getJson("/api/ayuda/consultas/{$id}")->assertNotFound();
        $this->postJson("/api/ayuda/consultas/{$id}/mensajes", ['body' => 'hola'])->assertNotFound();
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
