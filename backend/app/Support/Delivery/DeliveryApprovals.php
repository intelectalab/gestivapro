<?php

namespace App\Support\Delivery;

use App\Models\Delivery;
use App\Models\DeliveryApproval;
use App\Models\DeliveryControl;
use App\Models\Membership;
use App\Models\Project;
use App\Models\User;
use App\Support\Ai\AiFixes;
use App\Support\Audit\AuditChain;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Projects\Activities;
use Illuminate\Validation\ValidationException;

/**
 * S29 (ENT-03, RN-164): aprobación independiente del expediente.
 *  - La hace una persona con «Aprobar expedientes», con sesión iniciada y código del segundo factor (S29-2).
 *  - No puede aprobar quien es autor de algún commit del PR: se compara con su cuenta de GitHub confirmada (S28-4).
 *  - Queda guardada con las evidencias del commit vigente y su huella; un commit nuevo la anula.
 */
class DeliveryApprovals
{
    public function __construct(private readonly MfaService $mfa, private readonly AuditLogger $audit) {}

    public function decide(Delivery $delivery, User $user, string $decision, ?string $reason, string $code): DeliveryApproval
    {
        $error = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        if (! $delivery->head_sha || in_array($delivery->state, [...Delivery::FINAL, 'bloqueado'], true)) {
            $error('decision', 'Este expediente no se puede aprobar ahora (sin commit, fusionado o detenido).');
        }
        if ($decision === 'aprobado' && $delivery->state !== 'aprobacion') {
            $error('decision', 'Todavía no está listo para aprobar: primero tienen que pasar los demás controles obligatorios.');
        }
        if ($decision === 'rechazado' && mb_strlen(trim((string) $reason)) < 10) {
            $error('reason', 'Para rechazar escribe el motivo (al menos 10 caracteres).');
        }
        $login = Membership::where('user_id', $user->id)->first();
        if (! $login?->github_login || ! $login->github_verified_at) {
            $error('decision', 'Para aprobar, tu cuenta de GitHub tiene que estar confirmada por el Administrador (Configuración › Usuarios).');
        }
        if (in_array(strtolower($login->github_login), array_map('strtolower', (array) $delivery->author_logins), true)) {
            $error('decision', 'No puedes aprobar un cambio del que eres autor: lo aprueba otra persona.');
        }
        // S50 (COR-01, RN-234): el PR de una corrección con IA lo aprueba una persona distinta de quien la pidió.
        if ($decision === 'aprobado' && AiFixes::forDelivery($delivery)?->requested_by === $user->id) {
            $error('decision', 'Tú pediste esta corrección con IA: la aprueba otra persona.');
        }
        if ($user->mfa?->enabled_at === null) {
            $error('code', 'Para aprobar activa el segundo factor en Mi cuenta.');
        }
        if (! $this->mfa->verifyLogin($user, $code)) {
            $this->audit->record('delivery.approve_mfa_failed', "Código de segundo factor incorrecto al decidir el expediente {$delivery->label()}", $delivery);
            $error('code', 'El código del segundo factor no es correcto o ya se usó.');
        }

        $evidence = DeliveryControl::where('delivery_id', $delivery->id)->where('head_sha', $delivery->head_sha)->orderBy('control')
            ->get(['control', 'result', 'detail', 'evidence'])->map(fn ($c) => $c->only(['control', 'result', 'detail', 'evidence']))->all();
        $approval = new DeliveryApproval([
            'delivery_id' => $delivery->id, 'head_sha' => $delivery->head_sha, 'user_id' => $user->id, 'decision' => $decision,
            'reason' => $reason ? trim($reason) : null, 'evidence' => $evidence, 'evidence_hash' => hash('sha256', AuditChain::canonical($evidence)),
        ]);
        $approval->org_id = $delivery->org_id;
        $approval->save();

        $row = DeliveryControl::firstOrNew(['delivery_id' => $delivery->id, 'head_sha' => $delivery->head_sha, 'control' => 'aprobacion']);
        $row->fill(['result' => $decision === 'aprobado' ? 'pass' : 'fail', 'manual' => true, 'decided_by' => $user->id, 'reason' => $reason, 'detail' => ($decision === 'aprobado' ? 'Aprobado por ' : 'Rechazado por ').$user->name, 'evidence' => ['approval' => $approval->id, 'hash' => $approval->evidence_hash]]);
        $row->org_id = $delivery->org_id;
        $row->save();
        if ($decision === 'rechazado') {
            $delivery->forceFill(['state' => 'rechazado'])->save();
        }
        $project = Project::find($delivery->project_id);
        $this->audit->record('delivery.'.($decision === 'aprobado' ? 'approve' : 'reject'), ($decision === 'aprobado' ? 'Aprobó' : 'Rechazó')." el expediente {$delivery->label()} de {$project->key} (commit ".substr($delivery->head_sha, 0, 7).')', $delivery, null, ['commit' => $delivery->head_sha, 'evidence_hash' => $approval->evidence_hash, 'reason' => $reason]);
        Activities::log($project, null, 'delivery.'.$decision, ($decision === 'aprobado' ? 'Aprobó' : 'Rechazó')." el expediente {$delivery->label()}");
        app(DeliveryGate::class)->evaluate($delivery, refresh: false);

        return $approval;
    }

    /** Un commit nuevo anula la aprobación vigente (RN-164): queda en el historial con el motivo. */
    public function revokeForNewCommit(Delivery $delivery): void
    {
        $revoked = DeliveryApproval::where('delivery_id', $delivery->id)->where('head_sha', '!=', $delivery->head_sha)->whereNull('revoked_at')->where('decision', 'aprobado')
            ->update(['revoked_at' => now(), 'revoked_reason' => 'commit_nuevo']);
        if ($revoked > 0) {
            Activities::log(Project::find($delivery->project_id), null, 'delivery.revoked', "La aprobación del expediente {$delivery->label()} se anuló por un commit nuevo");
        }
    }
}
