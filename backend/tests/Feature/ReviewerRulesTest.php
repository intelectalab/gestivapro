<?php

namespace Tests\Feature;

use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * D-OIA-1 a D-OIA-3 · El Administrador elige cuántas otras IA se usan: mínimo y máximo por análisis, cuáles vienen
 * marcadas de fábrica y hasta cuántas en el supervisor de pull requests (tope fijo de 6).
 */
class ReviewerRulesTest extends TestCase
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
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        app(OrgContext::class)->runForOrg($this->org->id, function (): void {
            $project = Project::where('key', 'PCL')->firstOrFail();
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'repo', 'name' => 'portal', 'ref' => 'https://github.com/pcl/portal', 'branch' => 'main', 'criticality' => 'alta']);
            Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('a', 64), 'title' => 'Inyección SQL', 'category' => 'sast', 'engine' => 'opengrep',
                'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'file' => 'app/a.php', 'line' => 3, 'first_seen_at' => now(), 'last_seen_at' => now()]);
        });
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/org/ia/supervisor', ['enabled' => true, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-prueba-1234567890', 'accept_policy' => true])->assertOk();
        foreach ([['DeepSeek', 'deepseek', 'deepseek-chat'], ['OpenAI', 'openai', 'gpt-5'], ['Gemini', 'google', 'gemini-2.5-pro'], ['Mistral', 'mistral', 'mistral-large-latest']] as [$name, $provider, $model]) {
            $this->postJson('/api/org/ia/revisores', ['name' => $name, 'provider' => $provider, 'model' => $model, 'api_key' => 'sk-prueba-1234567890', 'enabled' => true, 'accept_policy' => true])->assertCreated();
        }
        $this->reviewers = collect($this->getJson('/api/org/ia/revisores')->json('data.reviewers'))->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }

    /** @param  list<int>  $ids */
    private function estimate(array $ids): TestResponse
    {
        return $this->postJson('/api/proyectos/PCL/verificacion-ia/estimar', ['kind' => 'hallazgos', 'scope' => ['severities' => ['critica'], 'reviewers' => $ids]]);
    }

    public function test_the_admin_sets_min_max_defaults_and_the_analysis_follows_them(): void
    {
        // De fábrica: de 0 a 6, ninguna marcada y hasta 3 en el supervisor de pull requests.
        $this->assertSame(['min_per_run' => 0, 'max_per_run' => 6, 'defaults' => [], 'max_per_pr' => 3], $this->getJson('/api/org/ia/revisores')->json('data.rules'));
        $this->assertSame(6, $this->getJson('/api/org/ia/revisores')->json('data.hard_max'));

        $two = [$this->reviewers['DeepSeek'], $this->reviewers['OpenAI']];
        $this->putJson('/api/org/ia/revisores/ajustes', ['min_per_run' => 2, 'max_per_run' => 3, 'defaults' => $two, 'max_per_pr' => 4])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('action', 'settings.ai_reviewer_rules')->count()));

        // El análisis recibe las reglas y las marcadas de fábrica.
        $this->actingInOrg($this->leader, $this->org);
        $this->assertSame(['min_per_run' => 2, 'max_per_run' => 3, 'defaults' => $two], $this->getJson('/api/proyectos/PCL/verificacion-ia')->json('data.ai.rules'));

        // Menos del mínimo o más del máximo no se estima ni se corre; con 2 o 3, sí se estima.
        $this->estimate([$this->reviewers['DeepSeek']])->assertStatus(422)->assertJsonPath('message', 'Elige al menos 2 otras IA (lo pide el Administrador).');
        $this->estimate([])->assertStatus(422);
        $this->estimate(array_values($this->reviewers))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'hasta 3 otras IA'));
        $this->estimate($two)->assertOk();
        $this->estimate([...$two, $this->reviewers['Gemini']])->assertOk();
        $this->postJson('/api/proyectos/PCL/verificacion-ia', ['kind' => 'hallazgos', 'scope' => ['severities' => ['critica'], 'reviewers' => [$this->reviewers['DeepSeek']]], 'confirm' => true])->assertStatus(422);
    }

    public function test_the_minimum_explains_when_the_project_has_too_few_and_bad_rules_are_rejected(): void
    {
        // Si el mínimo pasa de las que hay, el mensaje dice qué hacer.
        $this->putJson('/api/org/ia/revisores/ajustes', ['min_per_run' => 5, 'max_per_run' => 6, 'defaults' => [], 'max_per_pr' => 3])->assertOk();
        $this->actingInOrg($this->leader, $this->org);
        $this->estimate(array_values($this->reviewers))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'este proyecto tiene 4 disponibles'));

        $this->actingInOrg($this->admin, $this->org);
        $ok = ['min_per_run' => 0, 'max_per_run' => 2, 'defaults' => [], 'max_per_pr' => 3];
        $this->putJson('/api/org/ia/revisores/ajustes', ['min_per_run' => 3] + $ok)->assertStatus(422)->assertJsonValidationErrors('max_per_run'); // máximo menor que el mínimo
        $this->putJson('/api/org/ia/revisores/ajustes', ['max_per_run' => 7] + $ok)->assertStatus(422)->assertJsonValidationErrors('max_per_run'); // tope fijo de 6
        $this->putJson('/api/org/ia/revisores/ajustes', ['max_per_pr' => 7] + $ok)->assertStatus(422)->assertJsonValidationErrors('max_per_pr');
        $this->putJson('/api/org/ia/revisores/ajustes', ['defaults' => array_values(array_slice($this->reviewers, 0, 3))] + $ok)->assertStatus(422)->assertJsonValidationErrors('defaults'); // más marcadas que el máximo
        $this->putJson('/api/org/ia/revisores/ajustes', ['defaults' => [99999]] + $ok)->assertStatus(422)->assertJsonValidationErrors('defaults');

        // Una IA borrada se cae sola de las marcadas de fábrica.
        $this->putJson('/api/org/ia/revisores/ajustes', ['defaults' => [$this->reviewers['DeepSeek'], $this->reviewers['OpenAI']]] + $ok)->assertOk();
        $this->deleteJson("/api/org/ia/revisores/{$this->reviewers['OpenAI']}")->assertOk();
        $this->assertSame([$this->reviewers['DeepSeek']], $this->getJson('/api/org/ia/revisores')->json('data.rules.defaults'));

        // Solo quien administra la organización cambia las reglas.
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/org/ia/revisores/ajustes', $ok)->assertForbidden();
    }

    public function test_the_pull_request_supervisor_uses_up_to_what_the_admin_chose(): void
    {
        $four = array_values($this->reviewers);
        // De fábrica, hasta 3.
        $this->putJson('/api/org/ia/supervisor-otras', ['reviewers' => $four, 'mode' => 'revision'])->assertStatus(422)->assertJsonValidationErrors('reviewers');
        $this->assertSame(3, $this->getJson('/api/org/ia')->json('data.max_per_pr'));

        // Con 4, entran las 4.
        $this->putJson('/api/org/ia/revisores/ajustes', ['min_per_run' => 0, 'max_per_run' => 6, 'defaults' => [], 'max_per_pr' => 4])->assertOk();
        $this->assertSame(4, $this->getJson('/api/org/ia')->json('data.max_per_pr'));
        $this->putJson('/api/org/ia/supervisor-otras', ['reviewers' => $four, 'mode' => 'paralelo'])->assertOk();

        // No se baja el máximo por debajo de las que ya usa el supervisor.
        $this->putJson('/api/org/ia/revisores/ajustes', ['min_per_run' => 0, 'max_per_run' => 6, 'defaults' => [], 'max_per_pr' => 2])->assertStatus(422)->assertJsonValidationErrors('max_per_pr');
    }
}
