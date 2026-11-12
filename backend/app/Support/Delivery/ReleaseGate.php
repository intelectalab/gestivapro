<?php

namespace App\Support\Delivery;

use App\Models\Delivery;
use App\Models\DeliveryCheck;
use App\Models\DeliveryTask;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Support\Audit\AuditChain;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Collection;

/**
 * S29 (ENT-04): liberar una versión de un proyecto con la compuerta de entrega encendida (S29-5: en los demás
 * proyectos, «Liberar» funciona como siempre). Se suma al Estándar mínimo sin cambiarlo:
 *  - todos los expedientes vinculados a incidencias de la versión deben estar fusionados con aprobación, o con
 *    excepción vigente para la versión;
 *  - deben estar marcadas como cumple las evidencias F3 (restauración probada) y F4 (monitoreo y aviso de caída).
 * El «expediente de liberación» queda con su huella en la bitácora encadenada.
 */
class ReleaseGate
{
    /** @return list<string> lo que falta (vacío = se puede liberar) */
    public function problems(Project $project, Version $version): array
    {
        if (! DeliveryGate::settings($project->id)->gate_enabled) {
            return [];
        }
        $problems = [];
        foreach ($this->deliveries($version) as $d) {
            $approved = $d->state === 'liberado' || ($d->state === 'fusionado' && ! $d->merged_without_approval);
            if (! $approved && ! GateExceptions::active(null, 'aprobacion', $version->id)) {
                $problems[] = "El expediente {$d->label()} no está fusionado con aprobación ({$d->state}".($d->merged_without_approval ? ', fusionado sin aprobación' : '').').';
            }
        }
        foreach (['F3' => 'restauración probada', 'F4' => 'monitoreo y aviso de caída'] as $code => $label) {
            $ok = DeliveryCheck::where('version_id', $version->id)->where('code', $code)->where('result', 'cumple')->exists();
            if (! $ok && ! GateExceptions::active(null, strtolower($code), $version->id)) {
                $problems[] = "Falta la evidencia {$code} ({$label}) del Estándar mínimo.";
            }
        }

        return $problems;
    }

    /** Deja el expediente de liberación (con su huella) y pasa los expedientes a «liberado». */
    public function record(Project $project, Version $version, User $user): void
    {
        if (! DeliveryGate::settings($project->id)->gate_enabled) {
            return;
        }
        $deliveries = $this->deliveries($version);
        $payload = [
            'version' => $version->name,
            'deliveries' => $deliveries->map(fn (Delivery $d) => ['id' => $d->id, 'key' => $d->delivery_key, 'head_sha' => $d->head_sha, 'state' => $d->state])->values()->all(),
            'evidence' => DeliveryCheck::where('version_id', $version->id)->whereIn('code', ['F3', 'F4'])->get(['code', 'result', 'file_sha256'])->map(fn ($c) => $c->only(['code', 'result', 'file_sha256']))->all(),
        ];
        $hash = hash('sha256', AuditChain::canonical($payload));
        Delivery::whereIn('id', $deliveries->pluck('id'))->where('state', 'fusionado')->update(['state' => 'liberado']);
        app(AuditLogger::class)->record('delivery.release', "Liberó la versión {$version->name} de {$project->key} con su expediente de liberación", $version, null, $payload + ['hash' => $hash]);
    }

    /** @return Collection<int, Delivery> */
    private function deliveries(Version $version)
    {
        $issueIds = Issue::where('version_id', $version->id)->pluck('id');
        $ids = DeliveryTask::whereIn('issue_id', $issueIds->all() ?: [0])->pluck('delivery_id')->unique();

        return Delivery::whereIn('id', $ids->all() ?: [0])->get();
    }
}
