<?php

namespace App\Support\Help;

use App\Models\AiVerification;
use App\Models\AiVerificationItem;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Support\Ai\Verification;
use App\Support\Portfolio\PortfolioBoard;
use App\Support\Projects\ProjectAccess;
use App\Support\Security\ResultParser;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * S49 (AYU-02, RN-239) · Datos de solo lectura para la ayuda. La IA no llama funciones: el servidor lee la pregunta, ve qué
 * se pide (un proyecto por su nombre o clave, el código de una historia del kit o la cartera entera) y arma un paquete
 * pequeño con lo que la persona ya puede ver, con las mismas consultas y permisos de la cartera (PortfolioBoard). Nunca van
 * fragmentos de código ni proyectos ajenos.
 *
 * Sin IA se resuelven dos casos: el proyecto nombrado que la persona no ve («No tienes acceso a ese proyecto», igual exista o
 * no) y los pedidos de acción («aprueba la entrega 12»): el asistente no puede hacer nada y dice dónde se hace.
 */
class ProjectFacts
{
    /** Sin proyecto nombrado, solo los de más riesgo para que el costo no crezca con la cartera (decisión S49-2). */
    public const MAX_SUMMARY = 30;

    private const MAX_PROJECTS = 3;

    private const MAX_LIST = 5;

    private const MAX_STORIES = 10;

    public const DENIED = 'No tienes acceso a ese proyecto. Si crees que deberías verlo, pídeselo al líder del proyecto o a un administrador.';

    /** Verbos de mando: en una pregunta de «cómo» son ayuda; dichos como orden, son un pedido de acción. */
    private const ACTION = '/\b(aprueba|apruebe|aprobar|apruebalo|apruebala|rechaza|rechazar|fusiona|fusionar|cambia|cambiar|mueve|mover|cierra|cerrar|reabre|reabrir|asigna|asignar|marca|marcar|corre|correr|ejecuta|ejecutar|lanza|lanzar|borra|borrar|elimina|eliminar|corrige|corregir|arregla|arreglar|propon|proponer|crea|crear|desactiva|desactivar|activa|activar)\b/u';

    private const HOW = '/^\s*(como|donde|cuando|quien|quienes|que|por que|porque|para que|se puede|es posible|puedo|cual|cuales)\b/u';

    private const ASK = '/\b(puedes|podrias|quiero que|necesito que|hazme|haz)\b/u';

    /** Palabras que dicen que la pregunta es por el estado de los proyectos y no por cómo usar el sistema. */
    private const STATUS = '/\b(avance|avanza|avanzado|commits?|hallazgos?|criticos?|entregas?|consumo|consumido|gasto|gastado|tokens?|cartera|kit|riesgo|atrasados?|falta|faltan|estado|como va|como esta|como van|parado|detenido|inactivos?|sin actividad|proyectos?)\b/u';

    private const ALL = '/\b(proyectos|que proyecto|cual proyecto|cuales proyectos|cartera|todos|ranking|el que mas|el de mas)\b/u';

    private const STORY = '/\b([A-Za-z][A-Za-z0-9]{1,7}-\d{1,4})\b/u';

    public function __construct(private readonly PortfolioBoard $board, private readonly ProjectAccess $access) {}

    /**
     * @return array{kind: 'none'}|array{kind: 'denied', answer: string}|array{kind: 'action', answer: string, sources: list<array{kind: string, ref: string, title: string}>}|array{kind: 'data', text: string, links: array<string, string>}
     */
    public function resolve(User $user, string $question, ?string $screenKey = null): array
    {
        $q = self::normalize($question);
        $all = Project::query()->get(['id', 'key', 'name', 'status']);
        $named = $this->named($all, $q);
        $visibleIds = $this->access->visibleQuery($user)->pluck('projects.id')->all();
        $seen = $named->filter(fn (Project $p) => in_array($p->id, $visibleIds, true))->values();
        $screen = $screenKey ? $all->first(fn (Project $p) => strcasecmp($p->key, $screenKey) === 0 && in_array($p->id, $visibleIds, true)) : null;

        if ($this->isAction($q)) {
            return $this->action($q, $seen->first() ?? $screen);
        }
        if ($named->isNotEmpty() && $seen->isEmpty()) {
            return ['kind' => 'denied', 'answer' => self::DENIED];
        }

        $codes = $this->storyCodes($question, $all);
        $statusQuestion = (bool) preg_match(self::STATUS, $q);
        if ($seen->isEmpty() && $codes === [] && ! $statusQuestion) {
            return ['kind' => 'none'];
        }

        ['rows' => $rows] = $this->board->build($user);
        $links = [];
        $parts = [];
        if ($codes !== []) {
            $parts[] = $this->stories($user, $codes, $seen->isNotEmpty() ? $seen : ($screen ? collect([$screen]) : collect()), $visibleIds, $links);
        }
        $targets = $seen->isNotEmpty() ? $seen : (($codes === [] && $screen && ! preg_match(self::ALL, $q)) ? collect([$screen]) : collect());
        foreach ($targets->take(self::MAX_PROJECTS) as $project) {
            $row = $rows->firstWhere('key', $project->key);
            if ($row) {
                $parts[] = $this->detail($user, $project, $row, $links);
            }
        }
        if ($targets->isEmpty() && $codes === []) {
            $parts[] = $this->summary($rows, $links);
        }
        $parts = array_values(array_filter($parts));
        if ($parts === []) {
            return ['kind' => 'none'];
        }

        return ['kind' => 'data', 'text' => implode("\n\n", $parts), 'links' => $links];
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', preg_replace('/[¿?¡!.,;:«»"()]/u', ' ', Str::lower(Str::ascii($text))) ?? ''));
    }

    /** Proyectos de la organización nombrados por su nombre (también junto: «BoticaPro» o «Botica Pro») o su clave. */
    private function named(Collection $all, string $q): Collection
    {
        $compact = preg_replace('/[^a-z0-9]/', '', $q) ?? '';

        return $all->filter(function (Project $p) use ($q, $compact) {
            $name = self::normalize($p->name);
            $nameCompact = preg_replace('/[^a-z0-9]/', '', $name) ?? '';
            $key = Str::lower($p->key);

            return ($name !== '' && preg_match('/\b'.preg_quote($name, '/').'\b/u', $q))
                || (strlen($nameCompact) >= 5 && str_contains($compact, $nameCompact))
                || (strlen($key) >= 3 && preg_match('/\b'.preg_quote($key, '/').'\b/u', $q) && ! preg_match('/\b'.preg_quote($key, '/').'-\d/u', $q));
        })->values();
    }

    private function isAction(string $q): bool
    {
        if (! preg_match(self::ACTION, $q)) {
            return false;
        }

        return ! preg_match(self::HOW, $q) || (bool) preg_match(self::ASK, $q);
    }

    /** @return array{kind: 'action', answer: string, sources: list<array{kind: string, ref: string, title: string}>} */
    private function action(string $q, ?Project $project): array
    {
        $base = $project ? "/proyectos/{$project->key}" : null;
        [$title, $path] = match (true) {
            (bool) preg_match('/\b(entregas?|pr|pull request)\b/u', $q) => ['Entregas', $base ? "$base/entregas" : '/entregas'],
            (bool) preg_match('/\b(hallazgos?|vulnerabilidad|vulnerabilidades)\b/u', $q) => ['Hallazgos', $base ? "$base/seguridad/hallazgos" : '/cartera'],
            (bool) preg_match('/\b(analisis|verificacion|avance del kit|evaluacion|escaneo)\b/u', $q) => ['Verificación con IA', $base ? "$base/verificacion-ia" : '/cartera'],
            (bool) preg_match('/\b(incidencias?|historias?|tareas?|estado)\b/u', $q) => ['Lista de incidencias', $base ? "$base/lista" : '/cartera'],
            default => [$project ? $project->name : 'Cartera', $base ?? '/cartera'],
        };

        return ['kind' => 'action', 'answer' => "No puedo hacer cambios: la ayuda solo lee. Puedes hacerlo tú en [{$title}]({$path}); ahí ves si tu rol tiene el permiso. Si no lo tiene, pídeselo al líder del proyecto.",
            'sources' => [['kind' => 'pantalla', 'ref' => $path, 'title' => $title]]];
    }

    /** @return list<string> */
    private function storyCodes(string $question, Collection $all): array
    {
        preg_match_all(self::STORY, $question, $m);
        $keys = $all->pluck('key')->map(fn ($k) => Str::upper($k))->all();

        return collect($m[1] ?? [])->map(fn ($c) => Str::upper($c))
            ->reject(fn ($c) => in_array(Str::before($c, '-'), $keys, true))->unique()->take(3)->values()->all();
    }

    /** @param  array<string, string>  $links */
    private function stories(User $user, array $codes, Collection $scope, array $visibleIds, array &$links): string
    {
        $ids = $scope->isNotEmpty() ? $scope->pluck('id')->all() : $visibleIds;
        $issues = Issue::whereIn('project_id', $ids ?: [0])->whereIn('kit_code', $codes)->with('project:id,key,name')->orderBy('project_id')->limit(6)->get()
            ->filter(fn (Issue $i) => $i->project && $this->access->can($user, $i->project, 'code_view'));
        if ($issues->isEmpty()) {
            return 'Historias del kit: no hay ninguna con el código '.implode(', ', $codes).' en los proyectos que la persona puede ver.';
        }
        $runs = AiVerification::whereIn('project_id', $issues->pluck('project_id')->unique()->all())->where('kind', 'kit')->where('status', 'terminado')
            ->orderByDesc('id')->get(['id', 'project_id', 'finished_at'])->unique('project_id')->keyBy('project_id');
        $items = AiVerificationItem::whereIn('verification_id', $runs->pluck('id')->all() ?: [0])->whereIn('issue_id', $issues->pluck('id')->all())->get()->keyBy('issue_id');
        $out = ['Historias del kit:'];
        foreach ($issues as $issue) {
            $p = $issue->project;
            $link = "/proyectos/{$p->key}/incidencias/{$issue->number}";
            $links[$link] = "{$issue->kit_code} en {$p->name}";
            $item = $items[$issue->id] ?? null;
            $run = $runs[$issue->project_id] ?? null;
            $out[] = "- {$issue->kit_code} «".self::clean($issue->title)."» del proyecto {$p->name} → {$link}";
            $out[] = '  Estado en el kit: '.($issue->kit_status === 'vigente' ? 'vigente' : (string) $issue->kit_status).($issue->kit_needs_review ? '; por volver a verificar' : '');
            if ($item && $run) {
                $kitLink = "/proyectos/{$p->key}/verificacion-ia?tab=kit";
                $links[$kitLink] = "Avance del kit de {$p->name}";
                $out[] = '  Último avance del kit ('.$run->finished_at?->format('d/m/Y').'): '.self::verdict((string) $item->verdict).' → '.$kitLink;
                if ($item->missing) {
                    $out[] = '  Lo que falta según esa verificación: '.self::clean((string) $item->missing, 600);
                }
                if ($item->agreement) {
                    $out[] = '  La persona que revisó dijo: '.($item->agreement === 'de_acuerdo' ? 'de acuerdo' : 'no de acuerdo').($item->agreement_note ? ' («'.self::clean((string) $item->agreement_note, 300).'»)' : '');
                }
            } else {
                $out[] = '  Todavía no tiene una verificación del avance del kit.';
            }
        }

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $links
     */
    private function detail(User $user, Project $project, array $row, array &$links): string
    {
        $out = [$this->line($row, $links)];
        $key = $project->key;
        if ($row['findings'] && ($row['findings']['critica'] + $row['findings']['alta']) > 0) {
            $list = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN)->whereIn('severity', ['critica', 'alta'])
                ->orderByRaw("case when severity = 'critica' then 0 else 1 end")->orderByDesc('id')->limit(self::MAX_LIST)->get(['id', 'title', 'severity']);
            $out[] = '  Hallazgos críticos y altos abiertos (los más recientes):';
            foreach ($list as $f) {
                $link = "/proyectos/{$key}/seguridad/hallazgos/{$f->id}";
                $links[$link] = 'Hallazgo '.$f->id;
                $out[] = '  - '.($f->severity === 'critica' ? 'Crítico' : 'Alto').': '.self::clean((string) $f->title, 160).' → '.$link;
            }
        }
        if ($row['deliveries'] && $row['deliveries']['waiting'] > 0) {
            $list = Delivery::where('project_id', $project->id)->where('state', 'aprobacion')->orderBy('id')->limit(self::MAX_LIST)->get(['id', 'title', 'pr_number']);
            $out[] = '  Entregas esperando aprobación:';
            foreach ($list as $d) {
                $link = "/proyectos/{$key}/entregas/{$d->id}";
                $links[$link] = 'Entrega '.$d->id;
                $out[] = '  - '.self::clean((string) $d->title, 160).($d->pr_number ? " (PR #{$d->pr_number})" : '').' → '.$link;
            }
        }
        if ($row['kit'] && ($row['kit']['stories'] ?? 0) > 0 && $this->access->can($user, $project, 'code_view')) {
            $run = AiVerification::where('project_id', $project->id)->where('kind', 'kit')->where('status', 'terminado')->orderByDesc('id')->first(['id']);
            if ($run) {
                $pending = AiVerificationItem::where('verification_id', $run->id)->where('verdict', '!=', 'cumple')->with('issue:id,number,kit_code,title')
                    ->orderBy('id')->limit(self::MAX_STORIES)->get();
                if ($pending->isNotEmpty()) {
                    $out[] = '  Historias que aún no cumplen en la última verificación (hasta '.self::MAX_STORIES.'):';
                    foreach ($pending as $item) {
                        if (! $item->issue) {
                            continue;
                        }
                        $out[] = '  - '.($item->issue->kit_code ?? '#'.$item->issue->number).' «'.self::clean((string) $item->issue->title, 120).'»: '.self::verdict((string) $item->verdict);
                    }
                }
            }
        }

        return implode("\n", $out);
    }

    /** @param  array<string, string>  $links */
    private function summary(Collection $rows, array &$links): string
    {
        if ($rows->isEmpty()) {
            return 'Cartera: la persona no tiene proyectos a la vista.';
        }
        $links['/cartera'] = 'Cartera';
        $out = ['Cartera (proyectos que la persona puede ver, del de más riesgo al de menos; '.min($rows->count(), self::MAX_SUMMARY).' de '.$rows->count().') → /cartera'];
        foreach ($rows->take(self::MAX_SUMMARY) as $row) {
            $out[] = $this->line($row, $links);
        }

        return implode("\n", $out);
    }

    /**
     * Una fila de la cartera en una línea, con el enlace de cada cifra.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $links
     */
    private function line(array $row, array &$links): string
    {
        $key = $row['key'];
        $home = "/proyectos/{$key}";
        $links[$home] = (string) $row['name'];
        $bits = [];
        if ($row['paused'] ?? false) {
            $bits[] = 'en pausa';
        }
        if ($row['standard']) {
            $links[$row['standard']['link']] = 'Estándar mínimo';
            $bits[] = "Estándar mínimo {$row['standard']['light']} ({$row['standard']['pass']} de {$row['standard']['total']} puntos) → {$row['standard']['link']}";
        }
        if ($row['kit'] !== null) {
            if (($row['kit']['stories'] ?? 0) === 0) {
                $bits[] = 'sin kit importado';
            } else {
                $links[$row['kit']['link']] = 'Avance del kit';
                $bits[] = $row['kit']['pct'] === null
                    ? "kit con {$row['kit']['stories']} historias, todavía sin verificar → {$row['kit']['link']}"
                    : "avance del kit {$row['kit']['pct']} % de {$row['kit']['stories']} historias (verificado el ".substr((string) $row['kit']['at'], 0, 10).')'.($row['kit']['independent'] === false ? ', revisión no independiente' : '')." → {$row['kit']['link']}";
                if (($row['kit']['needs_review'] ?? 0) > 0) {
                    $links[$row['kit']['review_link']] = 'Lista de incidencias';
                    $bits[] = "{$row['kit']['needs_review']} historias por volver a verificar → {$row['kit']['review_link']}";
                }
            }
        }
        if ($row['findings']) {
            $links[$row['findings']['link']] = 'Hallazgos';
            $bits[] = "hallazgos abiertos: {$row['findings']['critica']} críticos y {$row['findings']['alta']} altos → {$row['findings']['link']}";
        }
        if ($row['deliveries']) {
            $links[$row['deliveries']['link']] = 'Entregas';
            $bits[] = "{$row['deliveries']['waiting']} entregas esperando aprobación → {$row['deliveries']['link']}";
        }
        if ($row['ai']) {
            $links['/cartera'] = 'Cartera';
            $bits[] = 'IA del mes: '.number_format($row['ai']['tokens'], 0, ',', '.').' tokens'.($row['ai']['cap'] ? ' de un tope de '.number_format($row['ai']['cap'], 0, ',', '.') : '').' → /cartera';
        }
        if ($row['activity']) {
            if (! $row['activity']['repo']) {
                $bits[] = 'sin repositorio conectado';
            } else {
                $links[$row['activity']['link']] = 'Código';
                $bits[] = $row['activity']['last_commit']
                    ? 'último commit el '.substr((string) $row['activity']['last_commit'], 0, 10)." ({$row['activity']['days']} días sin commits) → {$row['activity']['link']}"
                    : "repositorio sin commits sincronizados → {$row['activity']['link']}";
            }
        }

        return "- {$row['name']} (clave {$key}) → {$home}: ".($bits === [] ? 'sin datos que la persona pueda ver' : implode('; ', $bits));
    }

    private static function verdict(string $v): string
    {
        return ['cumple' => 'cumple', 'parcial' => 'cumple en parte', 'no_visto' => 'no se vio en el código', 'sin_evidencia' => 'sin evidencia en el repositorio', 'pendiente' => 'sin evaluar'][$v] ?? $v;
    }

    private static function clean(string $text, int $max = 200): string
    {
        return Str::limit(ResultParser::maskPersonalData(Verification::clean($text)), $max);
    }
}
