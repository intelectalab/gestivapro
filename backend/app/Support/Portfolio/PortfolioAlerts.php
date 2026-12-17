<?php

namespace App\Support\Portfolio;

use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Membership;
use App\Models\Project;
use App\Models\RepoCommit;
use App\Models\Repository;
use App\Models\User;
use App\Support\Mail\OrgMailer;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * S49 (CAR-02, RN-237) · Avisos de la cartera para el Administrador y el líder del proyecto, una sola vez por hecho:
 *  - un proyecto activo sin commits en ninguna rama en inactividad_dias (7): se vuelve a avisar solo si el proyecto se
 *    reactiva y se vuelve a detener (la clave del aviso lleva la fecha del último commit). Los proyectos en pausa no avisan;
 *  - el % del kit baja entre las dos últimas verificaciones;
 *  - aparece un hallazgo crítico (al líder ya le llega «Hallazgo crítico nuevo»: aquí va a los administradores);
 *  - una entrega se fusionó sin aprobación.
 * Y el resumen semanal por correo de los lunes (08:00, Lima) con la tabla de la cartera, que cada persona apaga en sus avisos.
 */
class PortfolioAlerts
{
    /** Solo hechos recientes: al instalar no se avisa de todo lo viejo. */
    private const RECENT_DAYS = 2;

    public function __construct(private readonly Notifier $notifier, private readonly OrgSettings $settings, private readonly PortfolioBoard $board, private readonly OrgMailer $mailer) {}

    /** @return int avisos nuevos */
    public function check(string $orgId): int
    {
        $admins = $this->admins($orgId);
        $days = max(1, (int) ($this->settings->get('portfolio')['inactive_days'] ?? 7));
        $sent = 0;
        foreach (Project::whereIn('status', ['activo', 'pausado'])->orderBy('id')->get() as $project) {
            $to = array_values(array_unique([...$admins, ...$this->notifier->projectLeads($project)]));
            $base = "/proyectos/{$project->key}";
            if ($project->status === 'activo' && ($last = $this->lastCommit($project)) && $last->lt(now()->subDays($days))) {
                $sent += $this->notifier->send($to, 'portfolio_alert', "{$project->name} lleva ".(int) $last->copy()->startOfDay()->diffInDays(today()).' días sin commits', "{$base}/codigo", $project, false, "cartera:inactivo:{$project->id}:".$last->format('Y-m-d'));
            }
            if ($drop = $this->kitDrop($project)) {
                $sent += $this->notifier->send($to, 'portfolio_alert', "El avance del kit de {$project->name} bajó de {$drop['before']} % a {$drop['after']} %", "{$base}/verificacion-ia?tab=kit", $project, false, "cartera:kit:{$drop['run']}");
            }
            $critical = Finding::where('project_id', $project->id)->where('severity', 'critica')->whereIn('status', Finding::OPEN)->where('first_seen_at', '>=', now()->subDays(self::RECENT_DAYS))->orderBy('id')->get(['id', 'title']);
            $adminsOnly = array_values(array_diff($admins, $this->notifier->projectLeads($project)));
            foreach ($critical as $f) {
                $sent += $this->notifier->send($adminsOnly, 'portfolio_alert', "Hallazgo crítico en {$project->name}: ".Str::limit((string) $f->title, 120), "{$base}/seguridad/hallazgos/{$f->id}", $project, true, "cartera:critico:{$f->id}");
            }
            $merged = Delivery::where('project_id', $project->id)->where('merged_without_approval', true)->where('merged_at', '>=', now()->subDays(self::RECENT_DAYS))->orderBy('id')->get(['id', 'title', 'pr_number']);
            foreach ($merged as $d) {
                $sent += $this->notifier->send($to, 'portfolio_alert', "En {$project->name} se fusionó una entrega sin aprobación: ".Str::limit((string) $d->title, 120), "{$base}/entregas/{$d->id}", $project, true, "cartera:sin-aprobacion:{$d->id}");
            }
        }

        return $sent;
    }

    /** @return int correos enviados */
    public function weekly(string $orgId): int
    {
        $count = 0;
        foreach (User::whereIn('id', $this->admins($orgId))->orderBy('id')->get() as $admin) {
            if (! $this->notifier->wantsEmail($admin->id, $orgId, 'portfolio_weekly')) {
                continue;
            }
            ['rows' => $rows] = $this->board->build($admin);
            $lines = $rows->isEmpty() ? ['No hay proyectos activos en la cartera.'] : $rows->take(40)->map(fn (array $r) => '• '.$this->line($r))->values()->all();
            if ($rows->count() > 40) {
                $lines[] = 'Y '.($rows->count() - 40).' proyectos más en la Cartera.';
            }
            $lines[] = 'Puedes apagarlo en Notificaciones › Qué me llega por correo.';
            try {
                $this->mailer->send($admin->email, 'Cartera de proyectos: resumen de la semana', 'Cartera de proyectos', $lines, 'Abrir la Cartera', rtrim((string) config('app.frontend_url'), '/').'/cartera');
                $count++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $count;
    }

    /** @param  array<string, mixed>  $r */
    private function line(array $r): string
    {
        $bits = [];
        if ($r['paused'] ?? false) {
            $bits[] = 'en pausa';
        }
        if ($r['standard']) {
            $bits[] = 'Estándar '.$r['standard']['light'];
        }
        if (($r['kit']['pct'] ?? null) !== null) {
            $bits[] = "kit {$r['kit']['pct']} %";
        }
        if ($r['findings']) {
            $bits[] = "{$r['findings']['critica']} críticos, {$r['findings']['alta']} altos";
        }
        if ($r['deliveries']) {
            $bits[] = "{$r['deliveries']['waiting']} entregas por aprobar";
        }
        if (($r['activity']['days'] ?? null) !== null) {
            $bits[] = "{$r['activity']['days']} días sin commits";
        }

        return $r['name'].($bits === [] ? '' : ': '.implode(' · ', $bits));
    }

    private function lastCommit(Project $project): ?Carbon
    {
        $repos = Repository::where('project_id', $project->id)->pluck('id');
        if ($repos->isEmpty()) {
            return null;
        }
        $at = RepoCommit::whereIn('repository_id', $repos)->max('committed_at');

        return $at ? Carbon::parse($at) : null;
    }

    /** @return array{before: int, after: int, run: int}|null */
    private function kitDrop(Project $project): ?array
    {
        $runs = AiVerification::where('project_id', $project->id)->where('kind', 'kit')->where('status', 'terminado')->orderByDesc('id')->limit(2)->get(['id']);
        if ($runs->count() < 2) {
            return null;
        }
        $pct = $this->pct($runs->pluck('id'));
        [$after, $before] = [$pct[$runs[0]->id] ?? null, $pct[$runs[1]->id] ?? null];

        return $after !== null && $before !== null && $after < $before ? ['before' => $before, 'after' => $after, 'run' => $runs[0]->id] : null;
    }

    /** @param  Collection<int, int>  $ids @return array<int, int> */
    private function pct(Collection $ids): array
    {
        return AiVerificationItem::whereIn('verification_id', $ids)->selectRaw("verification_id, count(*) as n, sum(case when verdict = 'cumple' then 1 else 0 end) as done")
            ->groupBy('verification_id')->get()->mapWithKeys(fn ($r) => [(int) $r->verification_id => $r->n ? (int) round($r->done * 100 / $r->n) : 0])->all();
    }

    /** @return list<int> */
    private function admins(string $orgId): array
    {
        return Membership::where('org_id', $orgId)->where('status', 'activa')->whereHas('role', fn ($q) => $q->where('key', 'admin'))->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}
