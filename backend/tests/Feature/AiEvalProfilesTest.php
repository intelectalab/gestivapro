<?php

namespace Tests\Feature;

use App\Models\AiVerification;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoPullRequest;
use App\Models\Repository;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Kits\KitImporter;
use App\Support\Ops\Operation;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S49 (IAJ-02) · Perfiles de evaluación con varias IA y su programación por proyecto: perfiles de fábrica (DT-21), exclusión
 * de la IA del programador (IAJ-01), corridas programadas en hora de Lima, «No iniciada por tope» (IAJ-03) y proyectos en
 * pausa. La IA y GitHub siempre son simulados.
 */
class AiEvalProfilesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    /** @var array<string, int> */
    private array $reviewers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00', 'UTC')); // jueves
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'GestivaPro', 'key' => 'GPR', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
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
        foreach ([['GPT', 'openai', 'gpt-6-luna'], ['Mistral', 'mistral', 'mistral-small-latest'], ['Gemini', 'google', 'gemini-4-neon']] as [$name, $provider, $model]) {
            $this->postJson('/api/org/ia/revisores', ['name' => $name, 'provider' => $provider, 'model' => $model, 'api_key' => 'sk-prueba-1234567890', 'enabled' => true, 'accept_policy' => true])->assertCreated();
        }
        $this->reviewers = collect($this->getJson('/api/org/ia/revisores')->json('data.reviewers'))->pluck('id', 'name')->all();

        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), 'github.com')) {
                return Http::response([['filename' => 'database/migrations/kits.php', 'status' => 'added', 'patch' => '+// kit']]);
            }
            $text = json_encode(['criteria' => [], 'verdict' => 'parcial', 'missing' => 'Falta probarlo.', 'note' => 'Revisado.']);

            return Http::response(['content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 300, 'output_tokens' => 60, 'prompt_tokens' => 300, 'completion_tokens' => 60],
                'choices' => [['message' => ['content' => $text]]], 'candidates' => [['content' => ['parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 60]]);
        });
        // El equipo de GestivaPro programa con OpenAI: GPT no puede revisar su código.
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/proyectos/GPR/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['openai']])->assertOk();
    }

    public function test_factory_profiles_skip_the_programmer_ai_in_each_project_and_run_with_their_ai(): void
    {
        // Perfiles de fábrica: «Rápida» con la IA del modelo económico más barato y «Auditoría» con 3 IA en paralelo.
        $profiles = collect($this->getJson('/api/ia/perfiles')->assertOk()->json('data.profiles'))->keyBy('name');
        $this->assertSame(['Rápida', 'Auditoría'], $profiles->keys()->all());
        $this->assertSame($this->reviewers['GPT'], $profiles['Rápida']['main_reviewer_id'], 'GPT-6 Luna es el económico más barato');
        $this->assertSame([], $profiles['Rápida']['reviewer_ids']);
        $this->assertSame(['paralelo', 3], [$profiles['Auditoría']['mode'], $profiles['Auditoría']['ai_count']]);
        $this->assertSame(array_values($this->reviewers), $profiles['Auditoría']['reviewer_ids']);
        $this->getJson('/api/ia/perfiles')->assertOk()->assertJsonCount(2, 'data.profiles');

        // En GestivaPro se salta GPT y queda anotado; Auditoría sigue con 3 IA (supervisor, Mistral y Gemini).
        $rows = collect($this->getJson('/api/proyectos/GPR/perfiles-ia')->assertOk()->json('data.rows'))->keyBy('profile.name');
        $this->assertSame(['GPT'], array_column($rows['Rápida']['skipped'], 'name'));
        $this->assertSame(['GPT'], array_column($rows['Auditoría']['skipped'], 'name'));
        $this->assertFalse($rows['Auditoría']['short']);
        $this->assertSame('manual', $rows['Rápida']['frequency']);
        $this->assertSame('02:00', $rows['Rápida']['time']);

        // «Correr ahora» Rápida: GPT no puede ser la principal, corre el supervisor.
        $id = $this->postJson("/api/proyectos/GPR/perfiles-ia/{$profiles['Rápida']['id']}/correr")->assertCreated()->json('data.id');
        $run = $this->asSystem(fn () => AiVerification::find($id));
        $this->assertSame($profiles['Rápida']['id'], $run->profile_id);
        $this->assertSame('anthropic', $run->summary['provider']);
        $this->assertSame(['GPT'], array_column($run->summary['profile']['skipped'], 'name'));
        $this->assertTrue($run->summary['independent']);
        $this->finishRuns();

        // Si el equipo también programa con Mistral, Auditoría se queda con 2 de 3 IA: «Revisión no independiente».
        $this->putJson('/api/proyectos/GPR/entregas/politica', ['gate_enabled' => false, 'risk_level' => 'medio', 'generator_providers' => ['openai', 'mistral']])->assertOk();
        $this->assertTrue(collect($this->getJson('/api/proyectos/GPR/perfiles-ia')->json('data.rows'))->firstWhere('profile.name', 'Auditoría')['short']);
        $id = $this->postJson("/api/proyectos/GPR/perfiles-ia/{$profiles['Auditoría']['id']}/correr")->assertCreated()->json('data.id');
        $run = $this->asSystem(fn () => AiVerification::find($id));
        $this->assertFalse($run->summary['independent']);
        $this->assertSame(['Gemini'], array_column($run->summary['reviewers'], 'name'));
        $this->assertSame('paralelo', $run->summary['mode']);

        // El historial del perfil muestra la corrida con su costo.
        $history = collect($this->getJson('/api/ia/perfiles')->json('data.profiles'))->firstWhere('name', 'Auditoría')['history'];
        $this->assertSame($id, $history[0]['id']);
        $this->assertFalse($history[0]['independent']);
        $this->assertSame(['GPT', 'Mistral'], $history[0]['skipped']);

        // Un perfil propio de revisión de pantallas, y los de fábrica no se borran.
        $own = $this->postJson('/api/ia/perfiles', ['name' => 'Pantallas', 'kind' => 'pantallas', 'main_reviewer_id' => $this->reviewers['Gemini'], 'reviewer_ids' => [$this->reviewers['Gemini'], $this->reviewers['Mistral']],
            'mode' => 'revision', 'note' => 'Revisa los textos de los botones.'])->assertCreated()->json('data');
        $this->assertSame([$this->reviewers['Mistral']], $own['reviewer_ids'], 'la principal no se repite entre las otras');
        $this->postJson('/api/ia/perfiles', ['name' => 'Pantallas', 'kind' => 'kit', 'mode' => 'revision'])->assertStatus(422);
        $this->deleteJson("/api/ia/perfiles/{$profiles['Rápida']['id']}")->assertStatus(422);
        $this->deleteJson("/api/ia/perfiles/{$own['id']}")->assertOk();
    }

    public function test_scheduled_runs_start_at_lima_time_and_stop_for_the_project_cap_or_a_pause(): void
    {
        $rapida = collect($this->getJson('/api/ia/perfiles')->json('data.profiles'))->firstWhere('name', 'Rápida')['id'];

        // Cada lunes a las 02:00 de Lima = 07:00 UTC.
        $this->putJson("/api/proyectos/GPR/perfiles-ia/{$rapida}", ['frequency' => 'semanal'])->assertStatus(422);
        $this->putJson("/api/proyectos/GPR/perfiles-ia/{$rapida}", ['frequency' => 'semanal', 'weekday' => 1])->assertOk()
            ->assertJsonPath('data.next_run_at', '2026-12-21T02:00:00-05:00');

        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(0, $this->runs(), 'todavía no es la hora');
        $this->travelTo(Carbon::parse('2026-12-21 07:02:00', 'UTC'));
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs());
        $row = collect($this->actingInOrg($this->leader, $this->org)->getJson('/api/proyectos/GPR/perfiles-ia')->json('data.rows'))->firstWhere('profile.id', $rapida);
        $this->assertSame('iniciada', $row['last_status']);
        $this->assertSame('2026-12-28T02:00:00-05:00', $row['next_run_at']);
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs(), 'no se repite en la misma semana');
        $this->finishRuns();

        // Con un tope del proyecto que no alcanza, no arranca y se avisa al líder.
        $this->asSystem(fn () => DB::table('projects')->where('key', 'GPR')->update(['ai_monthly_tokens' => 1000]));
        $this->travelTo(Carbon::parse('2026-12-28 07:01:00', 'UTC'));
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs());
        $row = collect($this->actingInOrg($this->leader, $this->org)->getJson('/api/proyectos/GPR/perfiles-ia')->json('data.rows'))->firstWhere('profile.id', $rapida);
        $this->assertSame('tope', $row['last_status']);
        $this->assertStringStartsWith('No iniciada por tope', $row['last_message']);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notices')->where('kind', 'ai_schedule')->where('user_id', $this->leader->id)->count()));

        // Un proyecto en pausa no corre.
        $this->asSystem(fn () => DB::table('projects')->where('key', 'GPR')->update(['ai_monthly_tokens' => null, 'status' => 'pausado']));
        $this->travelTo(Carbon::parse('2027-01-04 07:01:00', 'UTC'));
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs());
    }

    public function test_scheduled_runs_wait_their_turn_and_stop_when_the_night_window_ends(): void
    {
        // S51 (OPI-02): con 1 tarea de IA a la vez, de dos perfiles a las 02:00 corre uno y el otro espera turno.
        Operation::setWorkers(1, null);
        $ids = collect($this->getJson('/api/ia/perfiles')->json('data.profiles'))->pluck('id');
        foreach ($ids as $id) {
            $this->putJson("/api/proyectos/GPR/perfiles-ia/{$id}", ['frequency' => 'semanal', 'weekday' => 1])->assertOk();
        }
        $this->travelTo(Carbon::parse('2026-12-21 07:02:00', 'UTC'));
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs());
        $waiting = $this->asSystem(fn () => DB::table('ai_eval_schedules')->whereNotNull('pending_since')->first());
        $this->assertNotNull($waiting, 'el otro espera turno');
        $this->assertSame('2026-12-21 07:17:00', Carbon::parse($waiting->next_run_at)->utc()->format('Y-m-d H:i:s'));

        // A las 05:55 de Lima la primera sigue corriendo: la otra ya no alcanza antes de las 06:00 y se avisa al líder.
        $this->asSystem(fn () => DB::table('ai_verifications')->whereNotNull('schedule_id')->update(['status' => 'corriendo']));
        $this->travelTo(Carbon::parse('2026-12-21 10:55:00', 'UTC'));
        $this->artisan('tfa:ai-schedules')->assertSuccessful();
        $this->assertSame(1, $this->runs());
        $row = $this->asSystem(fn () => DB::table('ai_eval_schedules')->where('id', $waiting->id)->first());
        $this->assertSame('ventana', $row->last_status);
        $this->assertNull($row->pending_since);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('notices')->where('kind', 'ai_schedule')->where('title', 'like', '%ventana nocturna%')->count()));
    }

    public function test_only_who_may_sees_and_changes_profiles_and_schedules(): void
    {
        $member = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($member, $this->org)->getJson('/api/ia/perfiles')->assertForbidden();
        $this->getJson('/api/proyectos/GPR/perfiles-ia')->assertNotFound();
        $this->putJson('/api/proyectos/GPR/perfiles-ia/1', ['frequency' => 'diaria'])->assertNotFound();
        $this->putJson('/api/ia/perfiles/horario', ['time' => '03:00'])->assertForbidden();

        // La hora de fábrica la cambia el Administrador y vale para las programaciones nuevas.
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/ia/perfiles/horario', ['time' => '03:00'])->assertForbidden();
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/ia/perfiles/horario', ['time' => '03:30'])->assertOk();
        $this->assertSame('03:30', $this->getJson('/api/proyectos/GPR/perfiles-ia')->json('data.rows.0.time'));

        // Otra organización no ve los perfiles ni el proyecto.
        $other = $this->makeOrg('andina');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->assertSame(['Rápida', 'Auditoría'], array_column($this->actingInOrg($outsider, $other)->getJson('/api/ia/perfiles')->assertOk()->json('data.profiles'), 'name'));
        $this->assertSame([], collect($this->getJson('/api/ia/perfiles')->json('data.profiles'))->flatMap(fn ($p) => $p['history'])->all());
        $this->getJson('/api/proyectos/GPR/perfiles-ia')->assertNotFound();
        $this->assertSame(4, $this->asSystem(fn () => DB::table('ai_eval_profiles')->count()), 'dos de fábrica por organización');
    }

    private function runs(): int
    {
        return $this->asSystem(fn () => DB::table('ai_verifications')->whereNotNull('schedule_id')->count());
    }

    private function finishRuns(): void
    {
        $this->asSystem(fn () => DB::table('ai_verifications')->update(['status' => 'terminado']));
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
