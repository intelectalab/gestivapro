<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\Repository;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S49 (CAR-02, RN-237) · Avisos de la cartera, una vez por hecho, al Administrador y al líder del proyecto, y el resumen
 * semanal por correo de los lunes.
 */
class PortfolioAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private User $leader;

    private int $repo;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo(Carbon::parse('2026-12-17 10:00:00'));
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'BoticaPro', 'key' => 'BOT', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos', ['name' => 'Agenda Dent', 'key' => 'AGD', 'template' => 'kanban', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->repo = $this->asSystem(function (): int {
            $bot = Project::where('key', 'BOT')->firstOrFail();
            $agd = Project::where('key', 'AGD')->firstOrFail();
            $agd->forceFill(['status' => 'pausado'])->save();
            $repo = Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'provider' => 'github', 'owner' => 'gsc', 'name' => 'botica', 'default_branch' => 'main', 'hook_token' => str_repeat('b', 40)]);
            $paused = Repository::forceCreate(['org_id' => $this->org->id, 'project_id' => $agd->id, 'provider' => 'github', 'owner' => 'gsc', 'name' => 'agenda', 'default_branch' => 'main', 'hook_token' => str_repeat('c', 40)]);
            $this->commit($repo->id, 'a', now()->subDays(10));
            $this->commit($paused->id, 'p', now()->subDays(20));

            return $repo->id;
        });
    }

    public function test_a_stopped_project_is_announced_once_and_again_only_after_it_comes_back(): void
    {
        // De fábrica, 7 días. Lo cambia solo el Administrador.
        $this->getJson('/api/cartera')->assertOk()->assertJsonPath('data.alerts.inactive_days', 7)->assertJsonPath('data.alerts.can_edit', false);
        $this->putJson('/api/cartera/avisos', ['inactive_days' => 30])->assertForbidden();
        $this->actingInOrg($this->admin, $this->org)->putJson('/api/cartera/avisos', ['inactive_days' => 0])->assertStatus(422);

        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertSame([$this->admin->id, $this->leader->id], $this->alerted('días sin commits'), 'al Administrador y al líder; Agenda Dent está en pausa');
        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertCount(2, $this->alerted('días sin commits'), 'una sola vez por hecho');

        // Vuelve a tener commits y se detiene otra vez: se avisa de nuevo.
        $this->asSystem(fn () => $this->commit($this->repo, 'b', now()));
        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertCount(2, $this->alerted('días sin commits'));
        $this->travel(8)->days();
        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertCount(4, $this->alerted('días sin commits'));

        // Con 30 días de margen, no se avisa.
        $this->asSystem(fn () => DB::table('notices')->delete());
        $this->putJson('/api/cartera/avisos', ['inactive_days' => 30])->assertOk();
        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertSame([], $this->alerted('días sin commits'));
    }

    public function test_kit_drop_new_critical_and_merge_without_approval_are_announced(): void
    {
        $type = $this->asSystem(fn () => IssueType::where('org_id', $this->org->id)->where('key', 'tarea')->value('id'));
        foreach ([1, 2] as $n) {
            $this->postJson('/api/proyectos/BOT/incidencias', ['type_id' => $type, 'title' => "Historia {$n}"])->assertCreated();
        }
        $this->asSystem(function (): void {
            $bot = Project::where('key', 'BOT')->firstOrFail();
            $issues = Issue::where('project_id', $bot->id)->orderBy('number')->get();
            foreach ([['cumple', 'cumple'], ['cumple', 'parcial']] as $k => $verdicts) {
                $run = AiVerification::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'kind' => 'kit', 'status' => 'terminado', 'scope' => [], 'finished_at' => now()->subDays(2 - $k)]);
                foreach ($issues as $i => $issue) {
                    AiVerificationItem::forceCreate(['org_id' => $this->org->id, 'verification_id' => $run->id, 'issue_id' => $issue->id, 'verdict' => $verdicts[$i]]);
                }
            }
            $asset = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'kind' => 'repo', 'name' => 'botica', 'ref' => 'https://github.com/gsc/botica', 'branch' => 'main', 'criticality' => 'alta']);
            Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('f', 64), 'title' => 'Clave de AWS en el código', 'category' => 'secreto', 'engine' => 'gitleaks',
                'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'first_seen_at' => now()->subHour(), 'last_seen_at' => now()]);
            Finding::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'asset_id' => $asset->id, 'fingerprint' => str_repeat('e', 64), 'title' => 'Crítico viejo', 'category' => 'secreto', 'engine' => 'gitleaks',
                'severity' => 'critica', 'priority' => 'critica', 'status' => 'nuevo', 'first_seen_at' => now()->subMonth(), 'last_seen_at' => now()]);
            Delivery::forceCreate(['org_id' => $this->org->id, 'project_id' => $bot->id, 'asset_id' => $asset->id, 'delivery_key' => 'BOT-PR-7', 'pr_number' => 7, 'title' => 'Cambia los precios', 'source_branch' => 'precios', 'target_branch' => 'main',
                'head_sha' => str_repeat('d', 40), 'state' => 'fusionada', 'merged_without_approval' => true, 'merged_at' => now()->subHours(3)]);
        });

        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertSame([$this->admin->id, $this->leader->id], $this->alerted('bajó de 100 % a 50 %'));
        $this->assertSame([$this->admin->id], $this->alerted('Hallazgo crítico en BoticaPro: Clave de AWS'), 'al líder ya le llega «Hallazgo crítico nuevo»');
        $this->assertSame([], $this->alerted('Crítico viejo'), 'lo viejo no se avisa');
        $this->assertSame([$this->admin->id, $this->leader->id], $this->alerted('sin aprobación'));
        $this->artisan('tfa:cartera-avisos')->assertSuccessful();
        $this->assertSame(1, count($this->alerted('Hallazgo crítico')) + count($this->alerted('Crítico viejo')));

        // Otra organización no recibe nada de esta.
        $other = $this->makeOrg('andina');
        $outsider = $this->withMfa($this->makeMember($other, 'admin'));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('notices')->where('user_id', $outsider->id)->count()));
    }

    public function test_the_weekly_summary_goes_to_admins_who_did_not_turn_it_off(): void
    {
        $this->artisan('tfa:cartera-semanal')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo($this->admin->email) && collect($m->lines)->contains(fn ($l) => str_contains($l, 'BoticaPro') && str_contains($l, 'días sin commits')));
        Mail::assertNotSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo($this->leader->email));

        $this->actingInOrg($this->admin, $this->org)->putJson('/api/avisos/preferencias', ['email_off' => ['portfolio_weekly']])->assertOk();
        Mail::fake();
        $this->artisan('tfa:cartera-semanal')->assertSuccessful();
        Mail::assertNothingSent();
    }

    /** @return list<int> a quién llegó un aviso de la cartera con ese texto */
    private function alerted(string $text): array
    {
        return $this->asSystem(fn () => DB::table('notices')->where('kind', 'portfolio_alert')->where('title', 'like', "%{$text}%")->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    private function commit(int $repo, string $sha, Carbon $at): void
    {
        RepoCommit::forceCreate(['org_id' => $this->org->id, 'repository_id' => $repo, 'sha' => str_repeat($sha, 40), 'message' => 'cambio', 'author_name' => 'Ana', 'committed_at' => $at]);
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
