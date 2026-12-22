<?php

namespace App\Support\Ai;

use App\Jobs\ReviewCodePart;
use App\Jobs\ReviewFindings;
use App\Models\AiReviewedFile;
use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\AiVerificationPart;
use App\Models\ScanJob;
use App\Models\SecAsset;
use App\Models\User;
use App\Support\Projects\Activities;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * D-TAR (22/12/2026) · Pausar, reanudar, detener y eliminar los análisis con IA.
 *
 *  - Pausar: lo revisado se conserva y no se envía nada más. El código que esperaba turno se borra de la cola.
 *  - Reanudar: sigue solo con lo que faltaba. En la revisión del código, el runner vuelve a leer el repositorio y se salta
 *    los archivos que esta corrida ya revisó, así el código nunca queda guardado durante la pausa.
 *  - Detener: definitivo. Lo que la IA ya respondió se paga, así que se guarda y el resultado queda como incompleto.
 *  - Modo económico: de 10 en 10 partes. Las demás esperan cifradas en una cola propia que ningún proceso atiende hasta que
 *    se libera un lugar; al pausar o detener se borran.
 */
class RunControl
{
    /** Partes del modo económico que están a la vez en el proveedor. */
    public const GROUP = 10;

    /** Estados de una parte que ya salió hacia la IA o terminó: sus archivos no se vuelven a pagar. */
    private const SENT = ['revisando', 'enviada', 'recogida', 'ok'];

    /** Estados de una parte que todavía no se envía. */
    private const WAITING = ['pendiente', 'en_espera'];

    public const PAUSABLE = ['en_cola', 'corriendo'];

    public const RESUMABLE = ['pausado', 'en_tope'];

    public const STOPPABLE = ['en_cola', 'corriendo', 'pausado', 'en_tope'];

    /** Solo lo que no terminó bien se puede eliminar. */
    public const DELETABLE = ['cancelado', 'fallo'];

    // ———————————————————————————————————————————— pausar, reanudar y detener

    public function pause(AiVerification $run, User $user): void
    {
        $this->close($run, self::PAUSABLE, ['status' => 'pausado', 'error' => null], $user, 'Ese análisis ya no está en curso.');
        Activities::log($run->project, null, 'ai.verification', Verification::label($run->kind, (array) $run->scope).": en pausa por {$user->name}");
    }

    public function stop(AiVerification $run, User $user): void
    {
        $this->close($run, self::STOPPABLE, ['status' => 'cancelado', 'error' => "Detenida por {$user->name}.", 'finished_at' => now()], $user, 'Ese análisis ya terminó.');
        AiVerificationPart::where('verification_id', $run->id)->whereIn('status', self::WAITING)->update(['status' => 'sin_revisar']);
        Activities::log($run->project, null, 'ai.verification', Verification::label($run->kind, (array) $run->scope).": detenida por {$user->name}");
    }

    /**
     * @param  list<string>  $from  estados desde los que se puede
     * @param  array<string, mixed>  $changes
     */
    private function close(AiVerification $run, array $from, array $changes, User $user, string $problem): void
    {
        DB::transaction(function () use ($run, $from, $changes, $user, $problem): void {
            $locked = AiVerification::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, $from, true)) {
                throw new RuntimeException($problem);
            }
            $locked->forceFill($changes)->save();
            $this->purge($locked->id);
            $job = $locked->scan_job_id ? ScanJob::find($locked->scan_job_id) : null;
            if ($job?->status === 'en_cola') {
                $job->forceFill(['status' => 'cancelado', 'error' => $changes['status'] === 'pausado' ? 'Análisis en pausa.' : 'Análisis detenido.', 'finished_at' => now()])->save();
            } elseif ($job?->status === 'corriendo') {
                $job->forceFill(['stop_requested_at' => now(), 'stop_requested_by' => $user->id])->save();
            }
        });
        app(Verification::class)->recount($run->fresh());
    }

    /**
     * Prepara la corrida para seguir y vuelve a poner en marcha lo que faltaba. El avance y el kit siguen por incidencia
     * (Verification::resume); aquí van la revisión del código y la de hallazgos.
     */
    public function resumeParts(AiVerification $locked, User $user): void
    {
        $waiting = AiVerificationPart::where('verification_id', $locked->id)->whereIn('status', self::WAITING)->orderBy('number')->get();
        if ($locked->kind === 'hallazgos') {
            $locked->forceFill(['status' => 'corriendo', 'error' => null])->save();
            foreach ($waiting as $part) {
                ReviewFindings::dispatch($locked->org_id, $locked->id, $part->number, array_map('intval', (array) $part->files))->onConnection(Verification::connection())->onQueue('ia')->afterCommit();
            }

            return;
        }
        if ($waiting->isEmpty() && $locked->runner_done) {
            $locked->forceFill(['status' => 'corriendo', 'error' => null])->save(); // solo faltaba recoger respuestas ya pedidas

            return;
        }
        $asset = SecAsset::where('project_id', $locked->project_id)->where('active', true)->find((int) ($locked->scope['asset_id'] ?? 0));
        if (! $asset) {
            throw new RuntimeException('El repositorio o el ZIP de este análisis ya no está activo en Seguridad › Activos.');
        }
        if (ScanJob::where('asset_id', $asset->id)->whereIn('status', ['en_cola', 'corriendo'])->exists()) {
            throw new RuntimeException('Ese activo tiene un escaneo en cola o corriendo: espera a que termine y vuelve a reanudar.');
        }
        // Las partes sin enviar se vuelven a armar con números nuevos: un trabajo viejo que siga en la cola ya no las encuentra.
        AiVerificationPart::whereIn('id', $waiting->pluck('id'))->update(['status' => 'reemplazada']);
        $scope = (array) $locked->scope;
        $scope['resume'] = [
            'offset' => (int) AiVerificationPart::where('verification_id', $locked->id)->max('number'),
            'base' => AiVerificationPart::where('verification_id', $locked->id)->whereNotIn('status', ['reemplazada'])->count(),
        ];
        $scope['jobs'] = array_values(array_unique([...((array) ($scope['jobs'] ?? [])), ...array_filter([$locked->scan_job_id])]));
        $locked->forceFill(['status' => 'en_cola', 'error' => null, 'scope' => $scope, 'parts_received' => [], 'runner_done' => false])->save();
        app(Verification::class)->queueRunnerJob($locked, $asset, $user);
    }

    /** Partes que ya contaban antes de reanudar (0 si no se reanudó). */
    public static function base(AiVerification $run): int
    {
        return (int) ($run->scope['resume']['base'] ?? 0);
    }

    /** Lo que se suma al número que manda el runner, para no repetir los de antes de la pausa. */
    public static function offset(AiVerification $run): int
    {
        return (int) ($run->scope['resume']['offset'] ?? 0);
    }

    /** Partes que se aceptan del runner. Al reanudar se reagrupan los archivos y pueden salir algunas más. */
    public static function maxParts(AiVerification $run): int
    {
        $left = max(1, $run->parts_total - self::base($run));

        return min(Verification::MAX_WHOLE_PARTS, (int) ceil($left * 1.25) + (self::base($run) > 0 ? 5 : 0));
    }

    /**
     * Archivos que esta corrida ya revisó o tiene en camino, con su huella: el runner se los salta. Un archivo partido solo
     * cuenta si salieron todos sus trozos.
     *
     * @return array<string, string> ruta => huella
     */
    public static function reviewedFiles(AiVerification $run): array
    {
        return AiVerificationPart::where('verification_id', $run->id)->whereIn('status', self::SENT)->get()
            ->flatMap(fn (AiVerificationPart $p) => (array) $p->files)->filter(fn ($f) => ! empty($f['sha']))
            ->groupBy(fn ($f) => $f['path']."\n".$f['sha'])
            ->filter(fn ($g) => $g->pluck('piece')->unique()->count() >= (int) $g->first()['pieces'])
            ->mapWithKeys(fn ($g) => [$g->first()['path'] => $g->first()['sha']])->all();
    }

    // ———————————————————————————————————————————— turno de cada parte

    /** Toma una parte para enviarla. false = ya la tomó otro trabajo, o quedó atrás al pausar. */
    public function claim(AiVerification $run, int $number): bool
    {
        $parts = AiVerificationPart::where('verification_id', $run->id)->where('number', $number);

        return (clone $parts)->where('status', 'pendiente')->update(['status' => 'revisando']) === 1 || ! (clone $parts)->exists();
    }

    /** La parte vuelve a esperar (por ejemplo, si el proyecto llegó a su tope de IA). */
    public function unclaim(AiVerification $run, int $number): void
    {
        AiVerificationPart::where('verification_id', $run->id)->where('number', $number)->where('status', 'revisando')->update(['status' => 'pendiente']);
    }

    /** Partes que ya salieron hacia la IA y se cobran aunque se detenga. */
    public static function sending(AiVerification $run): int
    {
        return AiVerificationPart::where('verification_id', $run->id)->whereIn('status', ['revisando', 'enviada'])->count();
    }

    /**
     * Pone en la cola una parte del código o, en modo económico con 10 en camino, en su lugar de espera. Se llama con la
     * corrida bloqueada.
     *
     * @param  list<array{path: string, content: string}>  $files
     */
    public function queuePart(AiVerification $run, AiVerificationPart $part, array $files): void
    {
        $waits = ReviewScope::from((array) $run->scope)->economic && Verification::connection() !== 'sync' && $this->active($run->id) > self::GROUP;
        if ($waits) {
            $part->forceFill(['status' => 'en_espera'])->save();
        }
        ReviewCodePart::dispatch($run->org_id, $run->id, $part->number, $files)->onConnection(Verification::connection())->onQueue($waits ? self::queue($run->id, $part->number) : 'ia')->afterCommit();
    }

    /** Pasa a la cola las siguientes partes que esperan, hasta completar el grupo. */
    public function releaseWaiting(AiVerification $run): int
    {
        return DB::transaction(function () use ($run): int {
            $locked = AiVerification::whereKey($run->id)->lockForUpdate()->first();
            if (! $locked?->isOpen()) {
                return 0;
            }
            $next = AiVerificationPart::where('verification_id', $locked->id)->where('status', 'en_espera')->orderBy('number')->limit(max(0, self::GROUP - $this->active($locked->id)))->get();
            foreach ($next as $part) {
                $part->forceFill(['status' => 'pendiente'])->save();
                if ($this->jobs()->where('queue', self::queue($locked->id, $part->number))->update(['queue' => 'ia', 'available_at' => now()->getTimestamp()]) === 0) {
                    app(Verification::class)->partLost($locked, $part->number);
                }
            }

            return $next->count();
        });
    }

    /** Borra de la cola el código que esperaba turno. */
    public function purge(int $runId): void
    {
        $this->jobs()->where('queue', 'like', "ia-espera-{$runId}-%")->delete();
    }

    /** Partes que ocupan un lugar: en la cola, tomadas o en el proveedor. */
    private function active(int $runId): int
    {
        return AiVerificationPart::where('verification_id', $runId)->whereIn('status', ['pendiente', 'revisando', 'enviada'])->count();
    }

    private static function queue(int $runId, int $number): string
    {
        return "ia-espera-{$runId}-{$number}";
    }

    private function jobs(): Builder
    {
        return DB::connection(config('queue.connections.'.Verification::QUEUE.'.connection'))->table((string) config('queue.connections.'.Verification::QUEUE.'.table', 'jobs'));
    }

    // ———————————————————————————————————————————— eliminar

    /**
     * Elimina un análisis detenido o fallido con sus resultados y sus tareas del runner. El consumo (lo gastado) y la
     * bitácora se conservan. Los archivos que solo revisó esta corrida se vuelven a revisar la próxima vez, porque sus
     * observaciones ya no están.
     *
     * @return array{findings: int, parts: int}
     */
    public function delete(AiVerification $run): array
    {
        return DB::transaction(function () use ($run): array {
            $locked = AiVerification::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, self::DELETABLE, true)) {
                throw new RuntimeException('Solo se elimina un análisis detenido o que falló. Si está en curso o en pausa, detenlo primero.');
            }
            if (AiVerificationPart::where('verification_id', $locked->id)->whereNotNull('batch_id')->where('batch_deleted', false)->exists()) {
                throw new RuntimeException('Todavía se están cerrando los envíos con el proveedor de IA: espera un par de minutos.');
            }
            $count = ['findings' => $locked->findings()->count(), 'parts' => max($locked->parts_total, AiVerificationItem::where('verification_id', $locked->id)->count())];
            $this->purge($locked->id);
            AiReviewedFile::where('verification_id', $locked->id)->delete();
            $jobs = array_filter([$locked->scan_job_id, ...((array) ($locked->scope['jobs'] ?? []))]);
            $locked->delete();
            ScanJob::where('project_id', $run->project_id)->whereIn('id', $jobs)->whereNotIn('status', ['en_cola', 'corriendo'])->get()
                ->filter(fn (ScanJob $j) => array_diff((array) $j->engines, ['revision_ia', 'kit_ia']) === [])->each->delete();

            return $count;
        });
    }
}
