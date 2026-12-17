<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S51 (OPI-03) · tfa:supervision-propia deja el proyecto de GestivaPro listo para supervisarse: sin --confirmar no cambia
 * nada; con --confirmar renombra, archiva el duplicado, marca la IA del programador, importa los kits JUNTOS (ninguno
 * retira al otro) y programa «Auditoría» cada lunes.
 */
class OwnSupervisionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'TSKFLW', 'key' => 'TSKF', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos', ['name' => 'GestivaPro = TaskFlow Audit', 'key' => 'GTA', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
    }

    public function test_the_own_project_is_prepared_in_one_step_and_both_kits_stay_current(): void
    {
        $args = ['proyecto' => 'TSKF', '--nombre' => 'GestivaPro', '--archivar' => ['GTA'], '--ia-programador' => ['anthropic'],
            '--kit' => ['tests/fixtures/kits/GestivaPro_Jira_Importacion_v1.5.csv', 'tests/fixtures/kits/kit-jira-interno-muestra.csv'], '--version-kit' => '1.8 + muestra'];

        $this->artisan('tfa:supervision-propia', $args)->expectsOutputToContain('No se cambió nada')->assertSuccessful();
        $this->assertSame('TSKFLW', $this->asSystem(fn () => DB::table('projects')->where('key', 'TSKF')->value('name')));

        $this->artisan('tfa:supervision-propia', $args + ['--confirmar' => true])->expectsOutputToContain('Listo.')->assertSuccessful();
        $projects = $this->asSystem(fn () => DB::table('projects')->pluck('status', 'key')->all() + ['name' => DB::table('projects')->where('key', 'TSKF')->value('name')]);
        $this->assertEquals(['TSKF' => 'activo', 'GTA' => 'archivado', 'name' => 'GestivaPro'], $projects);
        $tskf = $this->asSystem(fn () => DB::table('projects')->where('key', 'TSKF')->value('id'));
        $this->assertSame(['anthropic'], json_decode((string) $this->asSystem(fn () => DB::table('project_delivery_settings')->where('project_id', $tskf)->value('generator_providers')), true));

        // Los dos kits quedan vigentes: ninguno retira las historias del otro.
        $stories = $this->asSystem(fn () => DB::table('issues')->where('project_id', $tskf)->whereNotNull('kit_code')->get(['kit_code', 'kit_status']));
        $this->assertGreaterThan(100, $stories->count());
        $this->assertSame(0, $stories->where('kit_status', 'retirada')->count());
        $this->assertTrue($stories->contains('kit_code', 'OPX-01'));

        // «Auditoría» queda cada lunes a las 02:00 de Lima.
        $schedule = $this->asSystem(fn () => DB::table('ai_eval_schedules')->where('project_id', $tskf)->first());
        $this->assertSame(['semanal', 1, '02:00'], [$schedule->frequency, (int) $schedule->weekday, $schedule->time]);
        $this->assertSame('Auditoría', $this->asSystem(fn () => DB::table('ai_eval_profiles')->where('id', $schedule->profile_id)->value('name')));
    }
}
