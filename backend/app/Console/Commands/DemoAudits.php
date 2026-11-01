<?php

namespace App\Console\Commands;

use App\Models\Audit;
use App\Models\AuditComment;
use App\Models\AuditFinding;
use App\Models\AuditReport;
use App\Models\AuditResult;
use App\Models\AuditStandard;
use App\Models\AuditStandardScope;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Audits\Audits;
use App\Support\Audits\ReportBuilder;
use App\Support\Delivery\Findings;
use Illuminate\Support\Carbon;

/**
 * S11 · Las 4 auditorías del prototipo (solo local): una revocada, dos emitidas (una visible para el
 * cliente en su portal) y la de PCL en ejecución con pentest manual. Los resultados de los controles
 * se reparten de forma fija para llegar cerca del puntaje del prototipo.
 */
class DemoAudits
{
    /** código => [proyecto, título, cliente, proveedor, normas [código => nivel], puntaje buscado, estado, emitido, revocado, visible para el cliente] */
    private const AUDITS = [
        'AUD-2026-004' => ['CRM', 'Tienda en línea 3.2', 'Moda Lima SAC', 'WebPerú SAC', ['OWASP10' => null, 'OWASPAPI10' => null], 58, 'revocada', '2026-03-10', '2026-06-30', false],
        'AUD-2026-005' => ['ERP', 'Intranet de RR. HH.', 'Comercial Andina SAC', 'DevSur SAC', ['ASVS5' => 2, 'ISO27001' => null], 66, 'emitida', '2026-08-02', null, true],
        'AUD-2026-006' => ['CIT', 'App de reservas 1.0', 'Hoteles del Sur SAC', 'CodeAndes EIRL', ['ASVS5' => 1, 'MASVS' => null], 84, 'emitida', '2026-10-14', null, false],
        'AUD-2026-007' => ['PCL', 'Seguridad Portal de Pagos 2.4', 'Comercial Andina SAC', 'DevSur SAC', ['ASVS5' => 2, 'OWASP10' => null, 'LPDP29733' => null], 72, 'en_ejecucion', null, null, true],
    ];

    public function __construct(private readonly Audits $audits, private readonly ReportBuilder $builder) {}

    public function create(User $lead): void
    {
        if (Audit::exists()) {
            return;
        }
        $roles = Role::where('scope', 'project')->pluck('id', 'key');
        $rosa = User::where('email', 'rosa@gsc.test')->firstOrFail();
        $pedro = User::where('email', 'pedro@gsc.test')->firstOrFail();
        $client = User::where('email', 'elena@gsc.test')->firstOrFail();

        foreach (self::AUDITS as $code => [$key, $title, $clientName, $provider, $standards, $target, $status, $issued, $revoked, $visible]) {
            $project = Project::where('key', $key)->firstOrFail();
            foreach ([[$rosa, 'auditor'], [$pedro, 'revisor_auditoria']] as [$user, $role]) {
                ProjectMember::firstOrCreate(['project_id' => $project->id, 'user_id' => $user->id], ['role_id' => $roles[$role], 'added_by' => $lead->id]);
            }
            if ($visible) {
                ProjectMember::firstOrCreate(['project_id' => $project->id, 'user_id' => $client->id], ['role_id' => $roles['cliente_auditado'], 'added_by' => $lead->id]);
            }
            $assets = SecAsset::where('project_id', $project->id)->where('kind', '!=', 'url')->orWhere(fn ($q) => $q->where('project_id', $project->id)->where('environment', 'qa'))->pluck('id')->all();
            if ($assets === []) {
                $assets = [SecAsset::create(['project_id' => $project->id, 'kind' => 'url', 'name' => 'https://qa.'.strtolower($key).'.example.pe', 'ref' => 'https://qa.'.strtolower($key).'.example.pe', 'criticality' => 'alta', 'environment' => 'qa', 'created_by' => $lead->id])->id];
            }
            $start = $issued ? Carbon::parse($issued)->subDays(20) : now()->subDays(9);
            $audit = Audit::create([
                'project_id' => $project->id, 'code' => $code, 'title' => $title, 'client_name' => $clientName, 'provider_name' => $provider,
                'auditor_id' => $rosa->id, 'reviewer_id' => $pedro->id, 'status' => 'en_ejecucion', 'asset_ids' => $assets, 'visible_to_client' => $visible,
                'scope' => $key === 'PCL' ? 'Aplicación web y API de la versión 2.4 en el entorno de QA.' : "Aplicación {$title} en su entorno de pruebas.",
                'out_of_scope' => $key === 'PCL' ? 'Infraestructura del proveedor de pagos; pruebas de carga.' : 'Infraestructura del proveedor; pruebas de carga.',
                'summary' => "Se revisó {$title} contra las normas del alcance. Se encontraron puntos a corregir en control de acceso y configuración; el detalle está en las secciones 3 a 5.",
                'created_by' => $rosa->id, 'started_at' => $start,
            ]);
            $audit->forceFill(['created_at' => $start->copy()->subDays(3)])->save();
            foreach (AuditStandard::whereNull('org_id')->whereIn('code', array_keys($standards))->get() as $std) {
                AuditStandardScope::create(['audit_id' => $audit->id, 'standard_id' => $std->id, 'level' => $standards[$std->code]]);
            }
            $this->fillResults($audit, $target, $status === 'en_ejecucion' ? 0.88 : 1.0, $rosa, $start);
            $this->fillPentest($audit, $key, $assets[0], $rosa, $start);

            if ($issued) {
                $this->builder->issue($audit->fresh(), $pedro, Carbon::parse($issued.' 10:30'));
                $audit->update(['status' => 'emitida', 'submitted_at' => Carbon::parse($issued)->subDays(2)]);
            }
            if ($revoked) {
                AuditReport::where('audit_id', $audit->id)->update(['status' => 'revocado', 'revoked_at' => Carbon::parse($revoked.' 16:00'), 'revoke_reason' => 'Se detectó una vulnerabilidad crítica posterior a la emisión.', 'revoked_by' => $pedro->id]);
                $audit->update(['status' => 'revocada']);
            }
        }

        $intranet = Audit::where('code', 'AUD-2026-005')->first();
        foreach ([[$client, 'Recibimos el informe. ¿El plazo de 7 días para el crítico cuenta desde hoy?', 3], [$rosa, 'Cuenta desde que se reportó el hallazgo; DevSur ya tiene la incidencia asignada.', 2], [$client, 'Gracias, lo seguimos desde aquí.', 1]] as [$who, $text, $days]) {
            AuditComment::create(['audit_id' => $intranet->id, 'user_id' => $who->id, 'user_name' => $who->name, 'body' => $text, 'created_at' => now()->subDays($days)]);
        }
    }

    /** Reparte resultados de forma fija (sin azar) para acercarse al puntaje buscado. */
    private function fillResults(Audit $audit, int $target, float $share, User $by, Carbon $start): void
    {
        $controls = $this->audits->controls($audit);
        $limit = (int) floor($controls->count() * $share);
        // Por cada norma y dimensión: un 10 % parcial y los «cumple» justos para llegar al puntaje.
        $plan = [];
        foreach ($controls->take($limit)->reject(fn ($c) => str_starts_with($c->code, 'V17.'))->groupBy(fn ($c) => $c->standard_id.'|'.($c->dimension ?? $c->standard->dimension)) as $group) {
            $sorted = $group->sortBy(fn ($c) => crc32($audit->code.$c->code))->values();
            $n = $sorted->count();
            $partial = (int) round($n * 0.1);
            $full = max(0, min($n - $partial, (int) round($target / 100 * $n - $partial / 2)));
            if ($n <= 2) {
                $full = $target >= 75 ? $n : 0;
                $partial = $target >= 75 ? 0 : $n;
            }
            foreach ($sorted as $i => $c) {
                $plan[$c->id] = $i < $full ? 'cumple' : ($i < $full + $partial ? 'parcial' : 'no_cumple');
            }
        }
        foreach ($controls->take($limit)->values() as $i => $control) {
            $result = $plan[$control->id] ?? 'no_aplica';
            AuditResult::create([
                'audit_id' => $audit->id, 'control_id' => $control->id, 'result' => $result,
                'evidence' => match ($result) {
                    'cumple' => 'Revisado en el entorno de QA.',
                    'no_aplica' => 'La aplicación no usa esta tecnología.',
                    default => 'Prueba manual: el control no se aplica en todas las pantallas. Ver capturas del anexo.',
                },
                'evaluated_by' => $by->id, 'evaluated_at' => $start->copy()->addDays(1 + $i % 15),
            ]);
        }
    }

    private function fillPentest(Audit $audit, string $key, int $assetId, User $by, Carbon $start): void
    {
        $items = match ($key) {
            'PCL' => [['IDOR en consulta de pagos ajenos', 'critica', 'CWE-639', 'pendiente', null], ['Sesión que no expira al cerrar', 'media', 'CWE-613', 'corregido', null], ['Enumeración de usuarios en recuperación', 'baja', 'CWE-204', 'no_iniciado', null]],
            'ERP' => [['Acceso a fichas de otros empleados cambiando el número en la dirección', 'critica', 'CWE-639', 'pendiente', -4], ['Contraseñas guardadas con un método débil', 'alta', 'CWE-916', 'pendiente', -1], ['Librería de PDF con vulnerabilidad conocida', 'alta', 'CWE-1395', 'no_iniciado', 12], ['Faltan cabeceras de seguridad en el navegador', 'media', 'CWE-693', 'pendiente', 40]],
            'CIT' => [['Falta de límite de peticiones en API', 'media', 'CWE-770', 'corregido', null]],
            // CRM: el informe se revocó en junio; después el proveedor corrigió y el re-test lo confirmó.
            default => [['Carga de archivos sin validar el contenido', 'alta', 'CWE-434', 'corregido', null], ['Inyección SQL en el buscador de productos', 'critica', 'CWE-89', 'corregido', null]],
        };
        foreach ($items as [$title, $severity, $cwe, $retest, $dueIn]) {
            $finding = $this->audits->addPentest($audit, ['asset_id' => $assetId, 'title' => $title, 'severity' => $severity, 'cwe' => $cwe, 'description' => 'Encontrado en la prueba manual. Petición y respuesta en el anexo.'], null, $by);
            $seen = $start->copy()->addDays(4);
            $finding->forceFill([
                'first_seen_at' => $seen, 'last_seen_at' => $seen,
                'due_on' => $dueIn !== null ? today()->addDays($dueIn)->toDateString() : Findings::dueOn($audit->org_id, $severity, $seen),
                'status' => $retest === 'corregido' ? 'cerrado' : ($title === 'Faltan cabeceras de seguridad en el navegador' ? 'corregido' : 'en_correccion'),
                'closed_at' => $retest === 'corregido' ? $seen->copy()->addDays(['PCL' => 5, 'CIT' => 12][$key] ?? 120) : null, // WebPerú (CRM) corrigió fuera de plazo
            ])->save();
            AuditFinding::where('audit_id', $audit->id)->where('finding_id', $finding->id)->update(['retest' => $retest]);
        }
    }
}
