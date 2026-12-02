<?php

namespace Tests\Feature;

use App\Models\Finding;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\SbomComponent;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Pentest\ProjectReports;
use App\Support\Sbom\Technologies;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * S40 · Tecnologías y versiones: frameworks del inventario y lenguaje de los archivos del proyecto, comparados con su
 * fin de soporte (endoflife.date simulado); hallazgos que se abren y se cierran solos; la sección en los informes;
 * permisos y separación entre organizaciones.
 */
class TechnologiesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    private int $repoAsset;

    private int $zipAsset;

    /** @var list<string> productos consultados */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();

        // ZIP con Dockerfile (PHP 8.1) y package.json (Node 16), dentro de una carpeta del proyecto.
        $zipPath = 'activos/portal.zip';
        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('portal/Dockerfile', "FROM composer:2 AS deps\nFROM php:8.1-fpm-alpine\n");
        $zip->addFromString('portal/package.json', json_encode(['name' => 'portal', 'engines' => ['node' => '>=16']]));
        $zip->addFromString('portal/vendor/x/composer.json', json_encode(['require' => ['php' => '^5.6']])); // muy adentro: no cuenta
        $zip->close();
        Storage::disk('local')->put($zipPath, file_get_contents($tmp));

        [$this->repoAsset, $this->zipAsset] = app(OrgContext::class)->runForOrg($this->org->id, function () use ($zipPath): array {
            $project = Project::where('key', 'PCL')->firstOrFail();
            $repo = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'image', 'name' => 'portal:1', 'ref' => 'registry/portal:1', 'criticality' => 'alta']);
            $zip = SecAsset::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'kind' => 'zip', 'name' => 'portal.zip', 'ref' => 'portal.zip', 'file_path' => $zipPath, 'criticality' => 'media']);
            foreach ([['composer', 'laravel/framework', '9.52.16'], ['npm', 'react', '18.3.1'], ['npm', 'jquery', '3.7.1'], ['npm', 'lodash', '4.17.21']] as [$eco, $name, $version]) {
                SbomComponent::forceCreate(['org_id' => $this->org->id, 'project_id' => $project->id, 'asset_id' => $repo->id, 'ecosystem' => $eco, 'name' => $name, 'version' => $version, 'purl' => "pkg:{$eco}/{$name}@{$version}", 'license_status' => 'permitida', 'first_seen_at' => now()]);
            }

            return [$repo->id, $zip->id];
        });

        Http::fake(function (HttpRequest $request) {
            if (! str_starts_with($request->url(), 'https://endoflife.date/api/')) {
                return Http::response([], 404);
            }
            $product = basename($request->url(), '.json');
            $this->asked[] = $product;

            return Http::response(match ($product) {
                'laravel' => [['cycle' => '13', 'latest' => '13.2.0', 'eol' => '2028-02-01'], ['cycle' => '12', 'latest' => '12.40.0', 'eol' => '2027-02-24'], ['cycle' => '11', 'latest' => '11.48.0', 'eol' => '2026-03-12'], ['cycle' => '10', 'latest' => '10.48.0', 'eol' => '2025-02-04'], ['cycle' => '9', 'latest' => '9.52.16', 'eol' => '2024-02-06']],
                'react' => [['cycle' => '19', 'latest' => '19.2.0', 'eol' => false], ['cycle' => '18', 'latest' => '18.3.1', 'eol' => false], ['cycle' => '17', 'latest' => '17.0.2', 'eol' => true]],
                'jquery' => [['cycle' => '4', 'latest' => '4.0.0', 'eol' => false], ['cycle' => '3', 'latest' => '3.7.1', 'eol' => false]],
                'php' => [['cycle' => '8.5', 'latest' => '8.5.0', 'eol' => '2029-12-31'], ['cycle' => '8.4', 'latest' => '8.4.14', 'eol' => '2028-12-31'], ['cycle' => '8.3', 'latest' => '8.3.27', 'eol' => '2027-12-31'], ['cycle' => '8.2', 'latest' => '8.2.29', 'eol' => '2026-12-31'], ['cycle' => '8.1', 'latest' => '8.1.33', 'eol' => '2025-12-31']],
                'nodejs' => [['cycle' => '24', 'latest' => '24.11.0', 'eol' => '2028-04-30'], ['cycle' => '22', 'latest' => '22.21.0', 'eol' => '2027-04-30'], ['cycle' => '16', 'latest' => '16.20.2', 'eol' => '2023-09-11']],
                default => [],
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_versions_come_from_the_inventory_and_the_project_files_with_their_support_status(): void
    {
        $rows = collect($this->getJson('/api/proyectos/PCL/seguridad/tecnologias')->assertOk()->assertJsonMissingPath('data.rows.0.asset_id')->json('data.rows'))->keyBy('name');

        $this->assertSame(['sin_soporte', '13.2.0', '2024-02-06'], [$rows['Laravel']['status'], $rows['Laravel']['latest'], $rows['Laravel']['eol']]);
        $this->assertSame(['sin_soporte', 'Dockerfile'], [$rows['PHP']['status'], $rows['PHP']['source']]); // FROM php:8.1-fpm-alpine (y no el composer.json de vendor)
        $this->assertSame('8.1', $rows['PHP']['version']);
        $this->assertSame(['sin_soporte', 'package.json'], [$rows['Node.js']['status'], $rows['Node.js']['source']]);
        $this->assertSame('al_dia', $rows['React']['status']);
        $this->assertSame('al_dia', $rows['jQuery']['status']);
        $this->assertArrayNotHasKey('lodash', $rows->all()); // solo lenguajes y frameworks del catálogo
        // Lo peor primero.
        $this->assertSame('sin_soporte', $this->getJson('/api/proyectos/PCL/seguridad/tecnologias')->json('data.rows.0.status'));
    }

    public function test_support_rules_by_date_and_distance_to_the_latest(): void
    {
        $t = app(Technologies::class);
        $this->assertSame('por_vencer', $t->evaluate('php', '8.2.10')['status']); // termina el 31/12/2026, en menos de 6 meses
        $this->assertSame('desactualizada', $t->evaluate('php', '8.3')['status']); // con soporte, pero 2 versiones detrás
        $this->assertSame('al_dia', $t->evaluate('php', '8.4.1')['status']);
        $this->assertSame('sin_soporte', $t->evaluate('react', '17.0.2')['status']); // eol = true
        $this->assertSame('sin_informacion', $t->evaluate('laravel', '4.2')['status']);
        $this->assertSame('sin_informacion', $t->evaluate('no-existe', '1.0')['status']);

        // Se consulta una vez por producto (se guarda un día) y nunca un producto fuera del catálogo.
        $t->evaluate('php', '8.4');
        $this->assertSame(1, collect($this->asked)->filter(fn ($p) => $p === 'php')->count());
        $this->assertNotContains('no-existe', $this->asked);
    }

    public function test_unsupported_technologies_open_findings_that_close_when_updated(): void
    {
        $this->postJson('/api/proyectos/PCL/seguridad/tecnologias/revisar')->assertOk();
        $findings = $this->asSystem(fn () => Finding::where('engine', 'versiones')->orderBy('title')->get());
        $this->assertSame(['Laravel 9.52.16 sin soporte de seguridad', 'Node.js 16 sin soporte de seguridad', 'PHP 8.1 sin soporte de seguridad'], $findings->pluck('title')->all());
        $this->assertSame(['alta'], $findings->pluck('severity')->unique()->values()->all());
        $this->assertSame('13.2.0', $findings->firstWhere('package', 'Laravel')->fixed_version);

        // Repetir no duplica.
        $this->postJson('/api/proyectos/PCL/seguridad/tecnologias/revisar')->assertOk();
        $this->assertSame(3, $this->asSystem(fn () => Finding::where('engine', 'versiones')->count()));

        // Quien decide que es un riesgo aceptado, lo mantiene; al actualizar Laravel, su hallazgo se cierra solo.
        $this->asSystem(fn () => Finding::where('package', 'Node.js')->update(['status' => 'riesgo_aceptado']));
        $this->asSystem(fn () => SbomComponent::where('name', 'laravel/framework')->update(['version' => '13.1.0']));
        $this->postJson('/api/proyectos/PCL/seguridad/tecnologias/revisar')->assertOk();
        $this->assertSame('cerrado', $this->asSystem(fn () => Finding::where('package', 'Laravel')->value('status')));
        $this->assertSame('riesgo_aceptado', $this->asSystem(fn () => Finding::where('package', 'Node.js')->value('status')));
        $this->assertSame('nuevo', $this->asSystem(fn () => Finding::where('package', 'PHP')->value('status')));

        // La tarea diaria hace lo mismo para todos los proyectos.
        $this->artisan('tfa:tecnologias')->assertSuccessful();
    }

    public function test_the_project_report_shows_the_technologies_and_warns(): void
    {
        $report = app(OrgContext::class)->runForOrg($this->org->id, fn () => app(ProjectReports::class)->readiness(Project::where('key', 'PCL')->firstOrFail(), $this->leader));
        $tech = $report->snapshot['technologies'];
        $this->assertSame(3, $tech['unsupported']);
        $this->assertContains('Laravel', array_column($tech['rows'], 'name'));
        $html = view('reports.partials.tecnologias', ['tech' => $tech])->render();
        $this->assertStringContainsString('ya no tienen soporte de seguridad', $html);
        $this->assertStringContainsString('Laravel', $html);
    }

    /**
     * S43 · Qué hacer con cada tecnología: el mínimo seguro (el salto más corto a una versión con más de 6 meses de soporte),
     * la recomendada (la de soporte largo o la última), la prioridad y el plazo; y la sección «Recomendaciones» del informe.
     */
    public function test_each_technology_says_what_to_do_with_priority_and_deadline(): void
    {
        $this->postJson('/api/proyectos/PCL/seguridad/tecnologias/revisar')->assertOk();
        $data = $this->getJson('/api/proyectos/PCL/seguridad/tecnologias')->assertOk()->json('data');
        $rows = collect($data['rows'])->keyBy('name');
        $this->assertSame('Urgente', $data['priorities']['urgente']);

        // PHP 8.1: la 8.2 termina en menos de 6 meses, así que el mínimo seguro es la 8.3; la recomendada, la última (8.5).
        $php = $rows['PHP'];
        $this->assertSame(['urgente', '8.3 (8.3.27)', '8.5 (8.5.0)'], [$php['priority'], $php['min_version'], $php['recommended_version']]);
        $this->assertStringContainsString('Mínimo seguro: la 8.3 (8.3.27), con soporte hasta el 31/12/2027 (el salto más corto). Recomendada: la 8.5 (8.5.0)', $php['action']);
        $due = $this->asSystem(fn () => Finding::where('package', 'PHP')->value('due_on'));
        $this->assertSame(Carbon::parse($due)->toDateString(), $php['deadline']); // el plazo de lo urgente es el del hallazgo
        $this->assertStringContainsString('plazo del hallazgo', $php['action']);
        $this->assertSame('8.3.27', $this->asSystem(fn () => Finding::where('package', 'PHP')->value('fixed_version'))); // versión corregida: el mínimo seguro
        $this->assertStringContainsString('Qué hacer:', $this->asSystem(fn () => Finding::where('package', 'PHP')->value('description')));

        // Laravel 9: la 12 termina pronto, el salto más corto ya es la 13 (una sola opción).
        $this->assertSame([null, '13 (13.2.0)'], [$rows['Laravel']['min_version'], $rows['Laravel']['recommended_version']]);
        $this->assertSame('al_dia', $rows['React']['status']);
        $this->assertSame(['ninguna', 'Nada por ahora.'], [$rows['React']['priority'], $rows['React']['action']]);

        $t = app(Technologies::class);
        $soon = $t->evaluate('php', '8.2.10'); // por vencer: antes de su fin de soporte
        $this->assertSame(['antes', '2026-12-31'], [$soon['priority'], $soon['deadline']]);
        $this->assertStringStartsWith('Actualizar antes del 31/12/2026.', $soon['action']);
        $old = $t->evaluate('php', '8.3');
        $this->assertSame('planificar', $old['priority']);
        $this->assertStringContainsString('planificar en los próximos meses el paso a la 8.5', $old['action']);
        $this->assertSame('revisar', $t->evaluate('laravel', '4.2')['priority']);

        // Si el producto tiene versión de soporte largo, esa es la recomendada (no la última).
        $cycles = [
            ['cycle' => '26', 'latest' => '26.1.0', 'eol' => '2029-04-30', 'lts' => false],
            ['cycle' => '24', 'latest' => '24.11.0', 'eol' => '2028-04-30', 'lts' => '2025-10-28'],
            ['cycle' => '22', 'latest' => '22.21.0', 'eol' => '2027-10-30', 'lts' => true],
            ['cycle' => '20', 'latest' => '20.19.0', 'eol' => '2026-04-30', 'lts' => true],
        ];
        $advice = Technologies::advise($cycles, 3, 'sin_soporte', Carbon::parse('2026-04-30'));
        $this->assertSame(['22 (22.21.0)', '24 (24.11.0)'], [$advice['min_version'], $advice['recommended_version']]);

        // El informe trae la columna «Qué hacer» y la lista de recomendaciones, lo urgente primero.
        $report = app(OrgContext::class)->runForOrg($this->org->id, fn () => app(ProjectReports::class)->readiness(Project::where('key', 'PCL')->firstOrFail(), $this->leader));
        $tech = $report->snapshot['technologies'];
        $this->assertSame('urgente', $tech['recommendations'][0]['priority']);
        $this->assertNotContains('React', array_column($tech['recommendations'], 'name')); // lo que está al día no pide nada
        $html = view('reports.partials.tecnologias', ['tech' => $tech])->render();
        $this->assertStringContainsString('Qué hacer', $html);
        $this->assertStringContainsString('Recomendaciones', $html);
        $this->assertStringContainsString('Mínimo seguro: la 8.3', $html);
        // Una foto de antes de S43 (sin esos datos) se sigue mostrando, sin la columna.
        $legacy = ['rows' => [['name' => 'PHP', 'kind' => 'lenguaje', 'version' => '8.1', 'source' => 'Dockerfile', 'latest' => '8.5.0', 'eol' => '2025-12-31', 'status' => 'sin_soporte', 'note' => 'x']], 'unsupported' => 1, 'expiring' => 0];
        $this->assertStringNotContainsString('Qué hacer', view('reports.partials.tecnologias', ['tech' => $legacy])->render());
    }

    public function test_who_sees_and_who_refreshes_the_versions(): void
    {
        $dev = $this->addToProject('dev');
        $client = $this->addToProject('cliente');
        $this->actingInOrg($dev, $this->org)->getJson('/api/proyectos/PCL/seguridad/tecnologias')->assertOk()->assertJsonPath('data.can.refresh', true);
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/seguridad/tecnologias')->assertForbidden();
        $this->postJson('/api/proyectos/PCL/seguridad/tecnologias/revisar')->assertForbidden();
        $other = $this->makeOrg('otra', 'Otra', 'cliente');
        $this->actingInOrg($this->makeMember($other, 'admin'), $other)->getJson('/api/proyectos/PCL/seguridad/tecnologias')->assertNotFound();
    }

    public function test_runtime_files_are_parsed(): void
    {
        $this->assertSame([['php', '8.3']], Technologies::parseRuntime('Dockerfile', "FROM php:8.3-apache\n"));
        $this->assertSame([['nodejs', '20']], Technologies::parseRuntime('Dockerfile', 'FROM docker.io/library/node:20-alpine AS build'));
        $this->assertSame([['php', '8.2']], Technologies::parseRuntime('composer.json', json_encode(['require' => ['php' => '^8.2']])));
        $this->assertSame([['nodejs', '20.11']], Technologies::parseRuntime('.nvmrc', "v20.11.1\n"));
        $this->assertSame([['python', '3.12']], Technologies::parseRuntime('pyproject.toml', "requires-python = \">=3.12\"\n"));
        $this->assertSame([['go', '1.22']], Technologies::parseRuntime('go.mod', "module x\n\ngo 1.22\n"));
        $this->assertSame([], Technologies::parseRuntime('composer.json', '{no es json'));
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }
}
