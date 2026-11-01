<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CiToken;
use App\Models\Finding;
use App\Models\Notice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\SbomChange;
use App\Models\SbomComponent;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Sbom\Licenses;
use App\Support\Tenancy\OrgContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S10 · Componentes y licencias: inventario desde el SBOM (solo de la rama principal), historial,
 * licencias (OR / AND), hallazgo por licencia prohibida que se cierra al cambiar la política, vigilancia
 * con OSV (simulado) sin re-escanear, exportar CycloneDX y SPDX. Ataques: otra organización, rol sin permiso.
 */
class SbomTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->org = $this->makeOrg('gsc', 'GSC', 'interna');
        $this->leader = $this->makeMember($this->org, 'lider_proyectos');
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos', ['name' => 'Portal', 'key' => 'PCL', 'template' => 'scrum', 'lifecycle' => 'agil', 'visibility' => 'privado'])->assertCreated();
        $this->postJson('/api/proyectos/PCL/seguridad/activos', ['kind' => 'repo', 'ref' => 'https://github.com/pcl/portal', 'criticality' => 'alta', 'branch' => 'main'])->assertCreated();
    }

    public function test_license_expressions(): void
    {
        $p = Licenses::DEFAULT_POLICY;
        $this->assertSame('permitida', Licenses::status('MIT', $p));
        $this->assertSame('permitida', Licenses::status('MIT OR GPL-3.0-only', $p)); // se elige la permisiva
        $this->assertSame('prohibida', Licenses::status('MIT AND GPL-2.0', $p)); // hay que cumplir ambas
        $this->assertSame('revisar', Licenses::status('(LGPL-2.1-only OR GPL-3.0-only)', $p));
        $this->assertSame('prohibida', Licenses::status('AGPL-3.0-or-later', $p));
        $this->assertSame('revisar', Licenses::status(null, $p));
        $this->assertSame('permitida', Licenses::status('Apache-2.0 WITH LLVM-exception', $p));
    }

    public function test_sbom_becomes_inventory_with_history_and_license_findings(): void
    {
        $this->sendSbom([['axios', '1.6.0', 'MIT', 'npm'], ['readline-gpl', '2.0.0', 'GPL-3.0-only', 'npm'], ['lodash', '4.17.20', 'MIT', 'npm']], 'main');
        $this->assertSame(3, $this->asSystem(fn () => SbomComponent::count()));
        $gpl = $this->asSystem(fn () => Finding::where('category', 'licencia')->first());
        $this->assertSame('alta', $gpl->priority);
        $this->assertSame('nuevo', $gpl->status);

        // Otra rama no cambia el inventario.
        $this->sendSbom([['axios', '9.9.9', 'MIT', 'npm']], 'feature/x');
        $this->assertSame('1.6.0', $this->asSystem(fn () => SbomComponent::where('name', 'axios')->value('version')));

        // Nuevo SBOM de main: axios sube, se quita la GPL, entra uno nuevo.
        $this->sendSbom([['axios', '1.7.2', 'MIT', 'npm'], ['lodash', '4.17.20', 'MIT', 'npm'], ['left-pad', '1.3.0', 'WTFPL', 'npm']], 'main');
        $changes = $this->asSystem(fn () => SbomChange::orderBy('id')->get()->map(fn ($c) => $c->change.':'.$c->name)->all());
        $this->assertContains('actualizado:axios', $changes);
        $this->assertContains('quitado:readline-gpl', $changes);
        $this->assertContains('agregado:left-pad', $changes);
        $this->assertSame('cerrado', $this->asSystem(fn () => $gpl->fresh()->status)); // se fue el componente

        $list = $this->getJson('/api/proyectos/PCL/seguridad/componentes')->assertOk();
        $this->assertSame(3, $list->json('data.total'));
    }

    public function test_policy_change_reclassifies_and_opens_or_closes_findings(): void
    {
        $this->sendSbom([['qt-lib', '5.0.0', 'LGPL-3.0-only', 'npm']], 'main');
        $this->assertSame(0, $this->asSystem(fn () => Finding::where('category', 'licencia')->count()));
        $admin = $this->withMfa($this->makeMember($this->org, 'admin'));
        $this->actingInOrg($admin, $this->org)->putJson('/api/org/politica-licencias', ['permisivas' => 'permitida', 'debiles' => 'prohibida', 'fuertes' => 'prohibida', 'red' => 'prohibida', 'sin' => 'revisar', 'otras' => 'revisar'])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => Finding::where('category', 'licencia')->whereIn('status', Finding::OPEN)->count()));
        $this->putJson('/api/org/politica-licencias', ['permisivas' => 'permitida', 'debiles' => 'revisar', 'fuertes' => 'prohibida', 'red' => 'prohibida', 'sin' => 'revisar', 'otras' => 'revisar'])->assertOk();
        $this->assertSame(0, $this->asSystem(fn () => Finding::where('category', 'licencia')->whereIn('status', Finding::OPEN)->count()));
        $this->actingInOrg($this->leader, $this->org)->putJson('/api/org/politica-licencias', ['permisivas' => 'prohibida', 'debiles' => 'revisar', 'fuertes' => 'prohibida', 'red' => 'prohibida', 'sin' => 'revisar', 'otras' => 'revisar'])->assertForbidden();
    }

    public function test_osv_watch_creates_finding_without_rescanning_and_only_sends_purls(): void
    {
        $this->sendSbom([['axios', '1.6.0', 'MIT', 'npm']], 'main');
        Http::fake([
            'api.osv.dev/v1/querybatch' => Http::response(['results' => [['vulns' => [['id' => 'GHSA-wf5p-g6vw-rhxx']]]]]),
            'api.osv.dev/v1/vulns/*' => Http::response(['id' => 'GHSA-wf5p-g6vw-rhxx', 'aliases' => ['CVE-2023-45857'], 'summary' => 'Axios Cross-Site Request Forgery', 'database_specific' => ['severity' => 'MODERATE'], 'affected' => [['ranges' => [['events' => [['introduced' => '0'], ['fixed' => '1.6.1']]]]]]]),
        ]);
        $this->artisan('tfa:osv-watch')->assertSuccessful();
        $this->artisan('tfa:osv-watch')->assertSuccessful(); // no se duplica
        $f = $this->asSystem(fn () => Finding::where('engine', 'osv')->get());
        $this->assertCount(1, $f);
        $this->assertSame('CVE-2023-45857', $f[0]->cve);
        $this->assertSame('1.6.1', $f[0]->fixed_version);
        $this->assertSame(1, $this->asSystem(fn () => Notice::where('kind', 'sbom_vuln')->count()));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'querybatch') && $r['queries'][0]['package']['purl'] === 'pkg:npm/axios@1.6.0' && count($r['queries'][0]['package']) === 1);
    }

    public function test_export_formats_and_access(): void
    {
        $this->sendSbom([['axios', '1.6.0', 'MIT', 'npm']], 'main');
        $asset = $this->asSystem(fn () => SbomComponent::value('asset_id'));
        $this->getJson("/api/proyectos/PCL/seguridad/componentes/{$asset}/exportar/cyclonedx")->assertOk()->assertJsonPath('bomFormat', 'CycloneDX')->assertJsonPath('components.0.purl', 'pkg:npm/axios@1.6.0');
        $this->getJson("/api/proyectos/PCL/seguridad/componentes/{$asset}/exportar/spdx")->assertOk()->assertJsonPath('spdxVersion', 'SPDX-2.3');
        $this->assertSame(2, $this->asSystem(fn () => AuditLog::where('action', 'sbom.export')->count()));

        $client = $this->addToProject('cliente');
        $this->actingInOrg($client, $this->org)->getJson('/api/proyectos/PCL/seguridad/componentes')->assertForbidden();
        $outsider = $this->makeMember($this->makeOrg('andina'), 'revision');
        $this->actingInOrg($outsider, Organization::where('slug', 'andina')->first())->getJson("/api/proyectos/PCL/seguridad/componentes/{$asset}/exportar/spdx")->assertNotFound();
        app(OrgContext::class)->setOrg(Organization::where('slug', 'andina')->value('id'));
        $this->assertSame([], DB::select('select id from sbom_components'));
        $this->assertSame([], DB::select('select id from sbom_changes'));
    }

    /** @param  list<array{0: string, 1: string, 2: string, 3: string}>  $components */
    private function sendSbom(array $components, string $branch): void
    {
        $bom = ['bomFormat' => 'CycloneDX', 'specVersion' => '1.5', 'components' => array_map(fn ($c) => ['type' => 'library', 'name' => $c[0], 'version' => $c[1], 'purl' => "pkg:{$c[3]}/{$c[0]}@{$c[1]}", 'licenses' => [['license' => ['id' => $c[2]]]]], $components)];
        $plain = 'tfc_'.bin2hex(random_bytes(20));
        $this->asSystem(fn () => CiToken::forceCreate(['org_id' => $this->org->id, 'project_id' => Project::where('key', 'PCL')->value('id'), 'name' => 'CI', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear()]));
        $saved = $this->defaultHeaders;
        $user = auth()->user();
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->withHeaders(['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json', 'Origin' => '', 'Referer' => ''])->post('/api/v1/escaneos', ['branch' => $branch, 'files' => [UploadedFile::fake()->createWithContent('sbom.cdx.json', json_encode($bom))]])->assertStatus(202);
        $this->defaultHeaders = $saved;
        if ($user) {
            $this->actingInOrg($user, $this->org);
        }
    }

    private function addToProject(string $roleKey): User
    {
        $user = $this->makeMember($this->org, 'usuario');
        $role = $this->asSystem(fn () => Role::where('org_id', $this->org->id)->where('scope', 'project')->where('key', $roleKey)->value('id'));
        $this->actingInOrg($this->leader, $this->org)->postJson('/api/proyectos/PCL/equipo', ['email' => $user->email, 'role_id' => $role])->assertCreated();

        return $user;
    }

    private function withMfa(User $user): User
    {
        $mfa = app(MfaService::class);
        $mfa->enable($user, Totp::code($mfa->start($user), intdiv(time(), 30)));

        return $user->fresh();
    }
}
