<?php

namespace App\Support\Billing;

use App\Models\Audit;
use App\Models\AuditReport;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Audit\AuditChain;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Borrado definitivo de una organización (S14-2: 90 días en solo lectura sin pago; S14-6: 30 días después
 * de cerrar la cuenta). Se borran todos sus datos, sus archivos y las cuentas de personas que solo eran de
 * ella (Ley 29733: no guardar datos más tiempo del necesario). De cada informe de auditoría emitido queda
 * solo lo que muestra la verificación pública, para que el QR siga respondiendo «organización cerrada».
 */
class OrgPurge
{
    public function __construct(private readonly OrgContext $context) {}

    public function purge(Organization $org): void
    {
        $orgId = $org->id;
        $name = $org->name;
        $paths = $this->context->runForOrg($orgId, fn () => $this->filePaths());
        $userIds = $this->context->runAsSystem(fn () => Membership::where('org_id', $orgId)->pluck('user_id')->all());

        // S26 (TEC-10): antes de borrar, la última huella de su cadena queda en la cadena de la plataforma.
        $lastHash = $this->context->runAsSystem(fn () => DB::table('audit_logs')->where('chain_key', AuditChain::keyFor($orgId))->orderByDesc('seq')->first(['seq', 'hash']));

        DB::transaction(function () use ($orgId): void {
            $this->context->runAsSystem(function () use ($orgId): void {
                $this->keepReportRecords($orgId);
                DB::select("SELECT set_config('app.purging_org', ?, true)", [$orgId]);
                DB::table('audit_logs')->where('org_id', $orgId)->delete();
                Organization::withTrashed()->whereKey($orgId)->forceDelete();
            });
        });

        foreach ($paths as $path) {
            Storage::disk('local')->delete($path);
        }
        foreach (["archivos/{$orgId}", "comprobantes/{$orgId}"] as $dir) {
            Storage::disk('local')->deleteDirectory($dir);
        }
        $removed = $this->removeOrphanUsers($userIds);

        // Lo registra el sistema (la tarea programada no tiene persona; y quien estuviera en sesión puede ser una de las cuentas borradas).
        $this->context->runAsSystem(fn () => app(AuditChain::class)->append(['org_id' => null, 'user_id' => null, 'action' => 'platform.org_purge', 'summary' => mb_substr("Se borró la organización {$name} y todos sus datos ({$removed} cuentas sin otra organización)", 0, 255),
            'after' => ['org_id' => $orgId, 'chain_last_seq' => $lastHash?->seq, 'chain_last_hash' => $lastHash?->hash]]));
    }

    /** Rutas de archivos guardadas en cualquier columna «…path» de las tablas de la organización. */
    private function filePaths(): array
    {
        $columns = DB::select(<<<'SQL'
            SELECT c.table_name, c.column_name FROM information_schema.columns c
            WHERE c.table_schema = current_schema() AND (c.column_name = 'path' OR c.column_name LIKE '%\_path' ESCAPE '\')
              AND EXISTS (SELECT 1 FROM information_schema.columns o WHERE o.table_schema = c.table_schema AND o.table_name = c.table_name AND o.column_name = 'org_id')
        SQL);
        $paths = [];
        foreach ($columns as $col) {
            $paths = array_merge($paths, DB::table($col->table_name)->whereNotNull($col->column_name)->pluck($col->column_name)->all());
        }

        return array_values(array_unique(array_filter($paths, fn ($p) => is_string($p) && $p !== '' && ! str_contains($p, '..'))));
    }

    private function keepReportRecords(string $orgId): void
    {
        foreach (AuditReport::where('org_id', $orgId)->get() as $report) {
            $s = $report->snapshot;
            DB::table('report_records')->insertOrIgnore(['token' => $report->token, 'data' => json_encode([
                'state' => 'organizacion_cerrada',
                'code' => $s['code'] ?? null, 'issuer' => $s['issuer'] ?? null, 'client' => $s['client'] ?? null, 'title' => $s['title'] ?? null,
                'issued_at' => $report->issued_at?->toDateString(), 'valid_until' => $report->valid_until?->toDateString(),
                'verdict' => $report->verdict, 'verdict_label' => Audit::VERDICTS[$report->verdict] ?? $report->verdict,
                'version' => $report->version, 'sha256' => $report->sha256,
                'revoked_at' => $report->revoked_at?->toDateString(), 'replaced_by' => null,
            ]), 'created_at' => now()]);
        }
    }

    /** Cuentas que ya no pertenecen a ninguna organización (y no son superadministradores). */
    private function removeOrphanUsers(array $userIds): int
    {
        $removed = 0;
        foreach ($this->context->runAsSystem(fn () => User::whereIn('id', $userIds)->where('is_platform_admin', false)->whereDoesntHave('memberships', fn ($q) => $q->withoutGlobalScopes())->get()) as $user) {
            try {
                $this->context->runAsSystem(fn () => DB::transaction(fn () => $user->forceDelete()));
            } catch (Throwable) {
                // Si algo de otra organización la nombra, se anonimiza en vez de borrarla.
                $this->context->runAsSystem(fn () => $user->forceFill(['name' => 'Persona borrada', 'email' => "borrada-{$user->id}@invalid.local", 'password' => bin2hex(random_bytes(32)), 'status' => 'suspendido'])->save());
            }
            $removed++;
        }

        return $removed;
    }
}
