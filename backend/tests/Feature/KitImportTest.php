<?php

namespace Tests\Feature;

use App\Models\AcceptanceCriterion;
use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\KitImport;
use App\Models\Label;
use App\Models\Organization;
use App\Models\QaTestCase;
use App\Models\User;
use App\Models\Version;
use App\Models\WorkflowState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S46 (KIT-01, KIT-02) · Importar el backlog de un kit (CSV de Jira) con vista previa y todo o nada, y reimportar
 * una versión nueva sin perder el trabajo hecho (RN-230, RN-231). Las muestras salen del kit 1.9
 * (tests/fixtures) y del CSV real del kit 1.8 (GestivaPro_Jira_Importacion_v1.5.csv).
 */
class KitImportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'GestivaPro', 'key' => 'GPR', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
    }

    public function test_sample_kit_is_previewed_and_imported_with_codes_criteria_versions_and_dependencies(): void
    {
        $preview = $this->preview($this->fixture('kit-jira-muestra.csv'))->assertOk();
        $preview->assertJsonPath('data.epics', 1)->assertJsonPath('data.stories', 5)->assertJsonPath('data.with_code', 5)
            ->assertJsonPath('data.creates', 6)->assertJsonPath('data.errors', 0)->assertJsonPath('data.dependencies', 4);
        $this->assertNotNull($preview->json('data.token'));
        $this->assertContains('4.2', $preview->json('data.new_versions'));

        $this->postJson('/api/proyectos/GPR/kit', ['token' => $preview->json('data.token')])->assertCreated()->assertJsonPath('data.counts.creadas', 6);
        $this->postJson('/api/proyectos/GPR/kit', ['token' => $preview->json('data.token')])->assertStatus(422); // la vista previa se usa una vez

        $this->asSystem(function (): void {
            $epic = Issue::whereHas('type', fn ($q) => $q->where('key', 'epica'))->sole();
            $this->assertSame('Base técnica', $epic->title);
            $stories = Issue::whereHas('type', fn ($q) => $q->where('key', 'requisito'))->get()->keyBy('kit_code');
            $this->assertEqualsCanonicalizing(['TEC-01', 'TEC-02', 'TEC-03', 'TEC-04', 'TEC-06'], $stories->keys()->all());
            $tec01 = $stories['TEC-01'];
            $this->assertSame('Como sistema, migro el esquema a v7 sin tocar los datos existentes', $tec01->title);
            $this->assertSame($epic->id, $tec01->parent_id);
            $this->assertSame('vigente', $tec01->kit_status);
            $this->assertSame('critica', $tec01->priority);
            $this->assertSame('4.2', Version::find($tec01->version_id)->name);
            $this->assertSame('planificada', Version::find($tec01->version_id)->status);
            $this->assertSame(11, AcceptanceCriterion::where('issue_id', $tec01->id)->count());
            $this->assertStringStartsWith('Tablas, índices y columnas', AcceptanceCriterion::where('issue_id', $tec01->id)->orderBy('position')->value('text'));
            $this->assertStringNotContainsString('Criterios de aceptación', (string) $tec01->description);
            $labels = DB::table('issue_labels')->join('labels', 'labels.id', '=', 'issue_labels.label_id')->where('issue_id', $tec01->id)->pluck('labels.name')->all();
            $this->assertContains('v4.2', $labels);
            $this->assertContains('gestivapro', $labels);
            // TEC-02, TEC-03 y TEC-04 dependen de TEC-01; TEC-06 de TEC-04.
            $blockers = fn (string $code) => Issue::whereIn('id', IssueDependency::where('blocked_id', $stories[$code]->id)->select('blocker_id'))->pluck('kit_code')->all();
            foreach (['TEC-02', 'TEC-03', 'TEC-04'] as $code) {
                $this->assertSame(['TEC-01'], $blockers($code));
            }
            $this->assertSame(['TEC-04'], $blockers('TEC-06'));
            $import = KitImport::sole();
            $this->assertSame('1.9', $import->kit_version);
            $this->assertSame(64, strlen($import->sha256));
            $this->assertTrue(DB::table('audit_logs')->where('action', 'kit.import')->exists());
        });

        // Importar dos veces el mismo archivo no crea duplicados (prueba transversal 1).
        $again = $this->preview($this->fixture('kit-jira-muestra.csv'))->assertOk();
        $again->assertJsonPath('data.creates', 0)->assertJsonPath('data.unchanged', 6)->assertJsonPath('data.updates', 0);
        $this->postJson('/api/proyectos/GPR/kit', ['token' => $again->json('data.token')])->assertCreated();
        $this->assertSame(6, $this->asSystem(fn () => Issue::count()));
        $this->assertSame(4, $this->asSystem(fn () => IssueDependency::count()));
        $this->getJson('/api/proyectos/GPR/kit/importaciones')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_dependency_outside_the_file_is_a_preview_error_and_nothing_is_imported(): void
    {
        $preview = $this->preview($this->fixture('kit-jira-con-error.csv'))->assertOk();
        $this->assertNull($preview->json('data.token'));
        $sec03 = collect($preview->json('data.rows'))->firstWhere('code', 'SEC-03');
        $this->assertNotEmpty($sec03['errors']);
        $this->assertStringContainsString('Parent (2)', implode(' ', $sec03['errors']));
        $this->assertStringContainsString('26 y 28', implode(' ', $sec03['errors']));
        $this->assertSame(0, $this->asSystem(fn () => Issue::count()));

        // Lo que no es un CSV de kit se rechaza antes de la vista previa.
        $this->preview("Código;Título\n;Algo\n")->assertStatus(422)->assertJsonValidationErrors('file');
        $this->post('/api/proyectos/GPR/kit/vista-previa', ['file' => UploadedFile::fake()->createWithContent('k.csv', 'x')], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('kit_version');
    }

    public function test_the_real_kit_18_csv_imports_22_epics_and_99_stories(): void
    {
        $csv = $this->fixture('GestivaPro_Jira_Importacion_v1.5.csv');
        $preview = $this->preview($csv, '1.8')->assertOk();
        $preview->assertJsonPath('data.epics', 22)->assertJsonPath('data.stories', 99)->assertJsonPath('data.with_code', 99)->assertJsonPath('data.errors', 0);
        $this->postJson('/api/proyectos/GPR/kit', ['token' => $preview->json('data.token')])->assertCreated();

        $expected = $this->expectedFromCsv($csv);
        $this->asSystem(function () use ($expected): void {
            $this->assertSame(99, Issue::whereNotNull('kit_code')->where('kit_status', 'vigente')->count());
            $this->assertSame(22, Issue::whereHas('type', fn ($q) => $q->where('key', 'epica'))->count());
            $this->assertSame($expected['criteria'], AcceptanceCriterion::count());
            $this->assertSame($expected['dependencies'], IssueDependency::count());
            $this->assertSame(0, Issue::whereNotNull('kit_code')->whereNull('parent_id')->count(), 'cada historia queda en su épica');
            $this->assertEqualsCanonicalizing(['4.2', '4.3', '4.4', '4.5', '4.6', '4.7'], Version::pluck('name')->all());
        });
    }

    public function test_reimporting_a_new_version_updates_by_code_retires_what_is_gone_and_never_touches_the_work(): void
    {
        $base = $this->fixture('kit-jira-muestra.csv');
        $first = $this->preview($base)->assertOk();
        $this->postJson('/api/proyectos/GPR/kit', ['token' => $first->json('data.token')])->assertCreated();

        // Trabajo hecho en TEC-02: terminada, con responsable, un criterio marcado y un caso de prueba en otro criterio.
        [$tec02, $done, $doneText, $withCaseText] = $this->asSystem(function () {
            $tec02 = Issue::where('kit_code', 'TEC-02')->sole();
            $done = WorkflowState::where('project_id', $tec02->project_id)->where('category', 'terminado')->firstOrFail();
            $items = $tec02->acceptance_criteria;
            $items[0]['done'] = true;
            $tec02->forceFill(['status_id' => $done->id, 'assignee_id' => $this->leader->id, 'estimate_hours' => 12, 'acceptance_criteria' => $items])->save();
            $last = AcceptanceCriterion::where('issue_id', $tec02->id)->orderByDesc('position')->firstOrFail();
            QaTestCase::forceCreate(['org_id' => $tec02->org_id, 'project_id' => $tec02->project_id, 'issue_id' => $tec02->id, 'criterion_id' => $last->id, 'title' => 'Caso del último criterio', 'kind' => 'manual', 'status' => 'aprobado', 'origin' => 'manual', 'created_by' => $this->leader->id]);

            return [$tec02->fresh(), $done, $items[0]['text'], $last->text];
        });

        // Versión nueva: TEC-02 cambia su último criterio, TEC-06 ya no viene y llega TEC-07.
        $rows = $this->rows($base);
        foreach ($rows as $i => $r) {
            if (str_starts_with($r[2], 'TEC-02 ·')) {
                $rows[$i][3] = str_replace('- '.$withCaseText, '- Un criterio nuevo que reemplaza al último', $r[3]);
                $rows[$i][7] = 'High';
            }
        }
        $tec06 = collect($rows)->search(fn ($r) => str_starts_with($r[2], 'TEC-06 ·'));
        $new = $rows[$tec06];
        unset($rows[$tec06]);
        $new[0] = '900';
        $new[2] = 'TEC-07 · Como líder, veo una historia nueva del kit';
        $new[14] = '';
        $rows[] = $new;

        $preview = $this->preview($this->csv($rows), '1.10')->assertOk();
        $preview->assertJsonPath('data.creates', 1)->assertJsonPath('data.updates', 1)->assertJsonPath('data.retires', 1)->assertJsonPath('data.needs_review', 1);
        $changed = collect($preview->json('data.rows'))->firstWhere('code', 'TEC-02');
        $this->assertSame('actualizar', $changed['action']);
        $this->assertEqualsCanonicalizing(['criterios', 'prioridad'], $changed['changes']);
        $this->assertSame('TEC-06', $preview->json('data.retired.0.code'));

        $this->postJson('/api/proyectos/GPR/kit', ['token' => $preview->json('data.token')])->assertCreated()
            ->assertJsonPath('data.counts.creadas', 1)->assertJsonPath('data.counts.actualizadas', 1)->assertJsonPath('data.counts.retiradas', 1);

        $this->asSystem(function () use ($tec02, $done, $doneText, $withCaseText): void {
            $this->assertSame(7, Issue::count(), 'sin duplicados y sin borrar');
            $after = Issue::findOrFail($tec02->id);
            $this->assertSame($done->id, $after->status_id, 'el estado no cambia');
            $this->assertSame($this->leader->id, $after->assignee_id);
            $this->assertSame(12.0, $after->estimate_hours);
            $this->assertSame('alta', $after->priority);
            $this->assertTrue($after->kit_needs_review, 'terminada con criterios cambiados: por volver a verificar');
            $this->assertTrue(collect($after->acceptance_criteria)->firstWhere('text', $doneText)['done'], 'el criterio marcado sigue marcado');
            // El criterio que ya no viene tenía un caso de prueba: queda retirado con su caso, no se borra.
            $old = AcceptanceCriterion::where('issue_id', $after->id)->where('text', $withCaseText)->sole();
            $this->assertNotNull($old->retired_at);
            $this->assertSame($old->id, QaTestCase::sole()->criterion_id);
            $this->assertFalse($after->criteria->contains('id', $old->id), 'los retirados no cuentan para la IA');
            $this->assertSame('retirada', Issue::where('kit_code', 'TEC-06')->value('kit_status'));
            $this->assertSame('vigente', Issue::where('kit_code', 'TEC-07')->value('kit_status'));
            $this->assertSame(0, IssueDependency::whereIn('blocked_id', Issue::where('kit_code', 'TEC-07')->select('id'))->count());
            $this->assertTrue(Label::where('name', 'v4.2')->exists());
        });

        // Si la historia vuelve en una versión siguiente, vuelve a estar vigente.
        $back = $this->preview($base, '1.11')->assertOk();
        $this->assertContains('vuelve a estar vigente', collect($back->json('data.rows'))->firstWhere('code', 'TEC-06')['changes']);
    }

    public function test_only_who_can_edit_all_imports_and_another_org_gets_404(): void
    {
        $other = $this->makeOrg('andina');
        $outsider = $this->makeMember($other, 'admin');
        $this->actingInOrg($outsider, $other);
        $this->preview($this->fixture('kit-jira-muestra.csv'))->assertNotFound();
        $this->getJson('/api/proyectos/GPR/kit/importaciones')->assertNotFound();

        $member = $this->makeMember($this->org, 'usuario');
        $this->actingInOrg($member, $this->org);
        $this->assertContains($this->preview($this->fixture('kit-jira-muestra.csv'))->status(), [403, 404]);
        $this->assertSame(0, $this->asSystem(fn () => Issue::count()));
    }

    private function preview(string $csv, string $version = '1.9'): TestResponse
    {
        return $this->post('/api/proyectos/GPR/kit/vista-previa', ['file' => UploadedFile::fake()->createWithContent('kit.csv', $csv), 'kit_version' => $version], ['Accept' => 'application/json']);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/fixtures/kits/{$name}"));
    }

    /** @return list<list<string>> filas del CSV sin el encabezado */
    private function rows(string $csv): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $rows[] = $r;
        }
        fclose($h);
        array_shift($rows);

        return $rows;
    }

    /** @param  list<list<string>>  $rows */
    private function csv(array $rows): string
    {
        $h = fopen('php://memory', 'r+');
        fputcsv($h, ['Issue Id', 'Issue Type', 'Summary', 'Description', 'Parent', 'Labels', 'Labels', 'Priority', 'Fix Version', 'Fix Version', 'Fix Version', 'Fix Version', 'Fix Version', 'Fix Version', 'Blocked By', 'Blocked By', 'Blocked By'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($h, $r, ',', '"', '');
        }
        rewind($h);

        return (string) stream_get_contents($h); // sin BOM: también se acepta
    }

    /** @return array{criteria: int, dependencies: int} contados directo del CSV */
    private function expectedFromCsv(string $csv): array
    {
        $criteria = $deps = 0;
        foreach ($this->rows($csv) as $r) {
            if ($r[1] === 'Story' && preg_match('/Criterios de aceptación:\n((?:- .*\n?)+)/u', str_replace("\r\n", "\n", $r[3]), $m)) {
                $criteria += count(array_filter(explode("\n", $m[1]), fn ($l) => str_starts_with($l, '- ')));
            }
            $deps += count(array_filter([$r[14] ?? '', $r[15] ?? '', $r[16] ?? ''], fn ($v) => trim($v) !== ''));
        }

        return ['criteria' => $criteria, 'dependencies' => $deps];
    }
}
