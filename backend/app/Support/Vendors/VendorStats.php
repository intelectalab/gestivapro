<?php

namespace App\Support\Vendors;

use App\Models\Audit;
use App\Models\AuditFinding;
use App\Models\AuditReport;
use App\Models\Finding;
use App\Models\Vendor;
use Illuminate\Support\Collection;

/**
 * Indicadores de un proveedor (S12-2), desde sus auditorías emitidas:
 *  - puntaje medio de los informes vigentes o vencidos (los revocados no cuentan);
 *  - días promedio para corregir los hallazgos de esas auditorías (desde que se vieron hasta que se cerraron);
 *  - % de hallazgos cerrados dentro de su plazo;
 *  - tendencia: el último puntaje frente al anterior.
 */
class VendorStats
{
    /** @param  list<int>|null  $projectIds  solo auditorías de estos proyectos (lo que ve la persona) */
    public function for(Vendor $vendor, ?array $projectIds = null): array
    {
        $audits = Audit::where('vendor_id', $vendor->id)->when($projectIds !== null, fn ($q) => $q->whereIn('project_id', $projectIds ?: [0]))->orderBy('code')->get();
        $reports = AuditReport::whereIn('audit_id', $audits->pluck('id')->all() ?: [0])->where('status', '!=', 'reemplazado')->get()->keyBy('audit_id');
        $scored = $audits->map(fn (Audit $a) => $reports[$a->id] ?? null)->filter(fn ($r) => $r && $r->status !== 'revocado')->sortBy('issued_at')->values();

        $findingIds = AuditFinding::whereIn('audit_id', $audits->pluck('id')->all() ?: [0])->where('included', true)->pluck('finding_id');
        $closed = Finding::whereIn('id', $findingIds->all() ?: [0])->whereNotNull('closed_at')->get(['first_seen_at', 'closed_at', 'due_on']);

        $last = $scored->last()?->score;
        $previous = $scored->count() > 1 ? $scored[$scored->count() - 2]->score : null;

        return [
            'id' => $vendor->id,
            'name' => $vendor->name,
            'audits' => $audits->count(),
            'score' => $scored->isEmpty() ? null : round($scored->avg('score'), 1),
            'days_to_fix' => $closed->isEmpty() ? null : (int) round($closed->avg(fn (Finding $f) => $f->first_seen_at->diffInDays($f->closed_at))),
            'sla_pct' => $closed->whereNotNull('due_on')->isEmpty() ? null : (int) round(100 * $closed->filter(fn (Finding $f) => $f->due_on && $f->closed_at->toDateString() <= $f->due_on->toDateString())->count() / $closed->whereNotNull('due_on')->count()),
            'trend' => $last === null || $previous === null ? null : ($last > $previous + 2 ? 'sube' : ($last < $previous - 2 ? 'baja' : 'igual')),
            'history' => $this->history($audits, $reports),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function history(Collection $audits, Collection $reports): array
    {
        return $audits->map(function (Audit $a) use ($reports) {
            $r = $reports[$a->id] ?? null;

            return ['id' => $a->id, 'code' => $a->code, 'title' => $a->title, 'status' => $a->status, 'date' => $r?->issued_at?->toDateString(), 'score' => $r?->score, 'verdict' => $r?->verdict, 'revoked' => $r?->status === 'revocado'];
        })->values()->all();
    }
}
