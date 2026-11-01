<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Role;
use App\Support\Organizations\ProvisionOrganization;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Separación entre organizaciones, probada como lo haría un atacante:
 * la organización A intenta leer, crear y modificar datos de la B, tanto por el
 * camino normal (Eloquent) como saltándose el código (SQL directo, que solo frena la RLS).
 */
class OrgIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;

    private Organization $orgB;

    private OrgContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $provision = app(ProvisionOrganization::class);
        $this->orgA = $provision->handle(['slug' => 'comercial-andina', 'name' => 'Comercial Andina SAC']);
        $this->orgB = $provision->handle(['slug' => 'hoteles-del-sur', 'name' => 'Hoteles del Sur SAC']);
        $this->context = app(OrgContext::class);
        $this->context->clear();
    }

    public function test_without_an_organization_nothing_is_visible(): void
    {
        $this->assertSame(0, Role::count());
        $this->assertSame([], DB::select('select id from roles'));
    }

    public function test_an_organization_only_sees_its_own_rows(): void
    {
        $this->context->setOrg($this->orgA->id);

        $orgIds = Role::pluck('org_id')->unique()->values()->all();

        $this->assertSame([$this->orgA->id], $orgIds);
        $this->assertNull(Role::find($this->roleIdOf($this->orgB)));
    }

    public function test_the_database_blocks_raw_sql_reads_of_another_organization(): void
    {
        $this->context->setOrg($this->orgA->id);

        $rows = DB::select('select org_id from roles where org_id = ?', [$this->orgB->id]);

        $this->assertSame([], $rows);
    }

    public function test_the_database_blocks_raw_sql_inserts_into_another_organization(): void
    {
        $this->context->setOrg($this->orgA->id);

        $this->expectException(QueryException::class);

        DB::insert(
            'insert into roles (org_id, key, name, is_system, created_at, updated_at) values (?, ?, ?, false, now(), now())',
            [$this->orgB->id, 'intruso', 'Intruso'],
        );
    }

    public function test_raw_sql_updates_on_another_organization_change_nothing(): void
    {
        $this->context->setOrg($this->orgA->id);

        $affected = DB::update('update roles set name = ? where org_id = ?', ['Hackeado', $this->orgB->id]);

        $this->assertSame(0, $affected);
    }

    public function test_a_record_cannot_be_created_for_another_organization(): void
    {
        $this->context->setOrg($this->orgA->id);

        $this->expectException(LogicException::class);

        Role::forceCreate(['key' => 'intruso', 'name' => 'Intruso', 'org_id' => $this->orgB->id]);
    }

    public function test_a_record_cannot_move_to_another_organization(): void
    {
        $this->context->setOrg($this->orgA->id);
        $role = Role::firstOrFail();

        $this->expectException(LogicException::class);

        $role->org_id = $this->orgB->id;
        $role->save();
    }

    public function test_the_audit_log_cannot_be_modified_or_deleted(): void
    {
        $this->context->setOrg($this->orgA->id);
        $log = AuditLog::create(['org_id' => $this->orgA->id, 'action' => 'prueba', 'summary' => 'Registro de prueba']);

        $this->expectException(QueryException::class);

        DB::delete('delete from audit_logs where id = ?', [$log->id]);
    }

    private function roleIdOf(Organization $org): int
    {
        return $this->context->runForOrg($org->id, fn () => Role::where('key', 'dev')->value('id'));
    }
}
