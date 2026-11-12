<?php

namespace App\Support\Defects;

use App\Models\AiObservation;
use App\Models\DefectOccurrence;
use App\Models\DefectPattern;
use App\Models\Delivery;
use App\Models\Finding;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\OrgRule;
use App\Models\Project;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * S34b · Errores recurrentes (kit 1.8, LEC-01 a LEC-03; RN-210 y RN-211).
 *  - Biblioteca: un defecto nace de un hallazgo, de un defecto escapado (etiqueta «defecto-produccion») o de una
 *    observación confirmada del supervisor; queda en borrador hasta que una persona con «Errores recurrentes» lo cura.
 *  - Reglas propias: Opengrep, con casos positivos y negativos que el runner de código prueba; solo se activa si pasan y
 *    alguien con el permiso la aprueba. Cada cambio es una versión nueva.
 *  - Reincidencia: cada aparición del patrón (a mano o porque su regla lo detectó) queda con proyecto, persona y tecnología.
 */
class Defects
{
    public const IMPACTS = ['critica', 'alta', 'media', 'baja'];

    public const SOURCES = ['hallazgo', 'defecto', 'supervisor', 'manual'];

    /** Lenguajes de las reglas propias con la extensión de archivo de sus casos. */
    public const LANGUAGES = ['php' => 'php', 'javascript' => 'js', 'typescript' => 'ts', 'python' => 'py', 'java' => 'java', 'go' => 'go', 'csharp' => 'cs', 'ruby' => 'rb', 'kotlin' => 'kt', 'swift' => 'swift', 'generic' => 'txt'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * LEC-01: crea un defecto desde su origen (y su primera aparición).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(Project $project, string $kind, ?int $sourceId, array $data, User $by): DefectPattern
    {
        [$userId, $findingId, $issueId, $deliveryId] = match ($kind) {
            'hallazgo' => $this->fromFinding($project, (int) $sourceId),
            'defecto' => $this->fromIssue($project, (int) $sourceId),
            'supervisor' => $this->fromObservation($project, (int) $sourceId),
            default => [null, null, null, null],
        };

        return DB::transaction(function () use ($project, $kind, $sourceId, $data, $by, $userId, $findingId, $issueId, $deliveryId) {
            $pattern = DefectPattern::create(array_intersect_key($data, array_flip(['title', 'root_cause', 'pattern', 'technology', 'impact', 'fix', 'regression_test', 'lesson'])) + [
                'source_kind' => $kind, 'source_id' => $kind === 'manual' ? null : $sourceId, 'source_project_id' => $project->id, 'status' => 'borrador', 'created_by' => $by->id,
            ]);
            if ($kind !== 'manual') {
                DefectOccurrence::create(['pattern_id' => $pattern->id, 'project_id' => $project->id, 'user_id' => $userId, 'finding_id' => $findingId, 'issue_id' => $issueId, 'delivery_id' => $deliveryId, 'technology' => $pattern->technology, 'detected_at' => now()]);
            }
            $this->audit->record('defect.create', "Registró el defecto «{$pattern->title}» en la biblioteca", $pattern);

            return $pattern;
        });
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int, 3: ?int} */
    private function fromFinding(Project $project, int $id): array
    {
        $f = Finding::where('project_id', $project->id)->find($id) ?? throw new RuntimeException('No encontramos ese hallazgo en el proyecto.');

        return [$f->assignee_id, $f->id, null, null];
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int, 3: ?int} */
    private function fromIssue(Project $project, int $number): array
    {
        $i = Issue::where('project_id', $project->id)->where('number', $number)->first() ?? throw new RuntimeException('No encontramos esa incidencia en el proyecto.');
        if (! $i->labels()->where('name', 'defecto-produccion')->exists()) {
            throw new RuntimeException('Solo los errores con la etiqueta «defecto-produccion» (defectos escapados) pasan a la biblioteca desde una incidencia.');
        }

        return [$i->assignee_id, null, $i->id, null];
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int, 3: ?int} */
    private function fromObservation(Project $project, int $id): array
    {
        $o = AiObservation::find($id);
        $delivery = $o ? Delivery::where('project_id', $project->id)->find($o->delivery_id) : null;
        if (! $o || ! $delivery) {
            throw new RuntimeException('No encontramos esa observación del supervisor en el proyecto.');
        }
        if ($o->status !== 'confirmada') {
            throw new RuntimeException('Solo las observaciones confirmadas por una persona pasan a la biblioteca.');
        }

        return [$this->authorUser($delivery), null, null, $delivery->id];
    }

    /** La persona de la organización cuyo usuario de GitHub confirmado es autor del PR. */
    private function authorUser(Delivery $delivery): ?int
    {
        $logins = array_map('strtolower', (array) $delivery->author_logins);

        return $logins === [] ? null : Membership::whereNotNull('github_verified_at')->whereIn(DB::raw('lower(github_login)'), $logins)->value('user_id');
    }

    /** LEC-03: una aparición más (desde una regla propia que detectó el patrón en un hallazgo nuevo). */
    public function recordFromFinding(Finding $finding): void
    {
        if (! preg_match('/gp-org-(\d+)/', (string) $finding->rule_id, $m)) {
            return;
        }
        $rule = OrgRule::where('rule_id', 'gp-org-'.$m[1])->where('status', 'activa')->first();
        if (! $rule?->pattern_id) {
            return;
        }
        DefectOccurrence::firstOrCreate(['pattern_id' => $rule->pattern_id, 'finding_id' => $finding->id], ['project_id' => $finding->project_id, 'user_id' => $finding->assignee_id, 'technology' => DefectPattern::find($rule->pattern_id)?->technology, 'detected_at' => now()]);
    }

    /**
     * LEC-02: guarda una regla (o una versión nueva). Valida el YAML, le pone el id de la organización y deja los casos.
     *
     * @param  list<string>  $positive
     * @param  list<string>  $negative
     */
    public function saveRule(?OrgRule $previous, ?DefectPattern $pattern, string $language, string $yaml, array $positive, array $negative, User $by): OrgRule
    {
        if (! isset(self::LANGUAGES[$language])) {
            throw new RuntimeException('Lenguaje no admitido.');
        }
        if ($positive === [] || $negative === []) {
            throw new RuntimeException('La regla necesita al menos un caso positivo (código que debe detectar) y uno negativo (código que no debe detectar).');
        }
        try {
            $doc = Yaml::parse($yaml);
        } catch (ParseException $e) {
            throw new RuntimeException('El YAML de la regla no es válido: '.$e->getMessage());
        }
        $rule = is_array($doc) && isset($doc['rules'][0]) && count($doc['rules']) === 1 ? $doc['rules'][0] : (is_array($doc) && isset($doc['message']) ? $doc : null);
        if (! is_array($rule) || empty($rule['message']) || ! array_intersect(array_keys($rule), ['pattern', 'patterns', 'pattern-either', 'pattern-regex'])) {
            throw new RuntimeException('Debe ser una sola regla con «message» y un patrón («pattern», «patterns», «pattern-either» o «pattern-regex»).');
        }
        if ($extra = array_diff(array_keys($rule), ['id', 'message', 'severity', 'languages', 'pattern', 'patterns', 'pattern-either', 'pattern-regex', 'pattern-not', 'pattern-inside', 'metadata', 'paths'])) {
            throw new RuntimeException('La regla tiene claves no permitidas: '.implode(', ', $extra).'.');
        }
        $ruleId = $previous?->rule_id ?? 'gp-org-'.(((int) OrgRule::max('id')) + 1);
        $rule['id'] = $ruleId;
        $rule['languages'] = [$language];
        $rule['severity'] = in_array($rule['severity'] ?? '', ['ERROR', 'WARNING', 'INFO'], true) ? $rule['severity'] : 'WARNING';
        $rule['metadata'] = array_merge(is_array($rule['metadata'] ?? null) ? $rule['metadata'] : [], ['gestivapro' => 'regla propia de la organización', 'patron' => $pattern?->id]);
        $body = Yaml::dump(['rules' => [$rule]], 8, 2);

        $saved = OrgRule::create([
            'pattern_id' => $pattern?->id ?? $previous?->pattern_id, 'engine' => 'opengrep', 'rule_id' => $ruleId, 'version' => ($previous ? (int) OrgRule::where('rule_id', $ruleId)->max('version') : 0) + 1,
            'language' => $language, 'body' => $body, 'positive_cases' => array_values($positive), 'negative_cases' => array_values($negative), 'test_status' => 'en_prueba', 'status' => 'borrador', 'created_by' => $by->id,
        ]);
        $this->audit->record('defect.rule_saved', "Guardó la regla propia {$ruleId} v{$saved->version} (se prueba antes de activarla)", $saved);

        return $saved;
    }

    /** RN-211: se activa solo si pasó sus casos; la versión activa anterior se retira. */
    public function approve(OrgRule $rule, User $by): void
    {
        if ($rule->test_status !== 'ok') {
            throw new RuntimeException('La regla todavía no pasó sus casos positivos y negativos.');
        }
        if ($rule->created_by === $by->id) {
            throw new RuntimeException('Quien escribió la regla no puede activarla: la activa otra persona con «Errores recurrentes».');
        }
        DB::transaction(function () use ($rule, $by): void {
            OrgRule::where('rule_id', $rule->rule_id)->where('id', '!=', $rule->id)->where('status', 'activa')->update(['status' => 'retirada']);
            $rule->forceFill(['status' => 'activa', 'approved_by' => $by->id, 'approved_at' => now()])->save();
        });
        $this->audit->record('defect.rule_approved', "Activó la regla propia {$rule->rule_id} v{$rule->version}", $rule);
    }

    /** El YAML con las reglas activas de la organización (lo pide el runner para el trabajo). */
    public static function activeRulesYaml(): string
    {
        $rules = [];
        foreach (OrgRule::where('status', 'activa')->orderBy('rule_id')->get() as $r) {
            $doc = Yaml::parse($r->body);
            foreach ($doc['rules'] ?? [] as $rule) {
                $rules[] = $rule;
            }
        }

        return $rules === [] ? '' : Yaml::dump(['rules' => $rules], 8, 2);
    }

    /**
     * Resultado de la prueba de la regla que hizo el runner: cada caso positivo detectado y ningún negativo.
     *
     * @param  list<int>  $positiveHits  números de los casos positivos que la regla detectó (desde 1)
     * @param  list<int>  $negativeHits  números de los casos negativos que la regla detectó (no debería ninguno)
     */
    public function recordTest(OrgRule $rule, array $positiveHits, array $negativeHits, ?string $error): void
    {
        $missing = array_values(array_diff(range(1, count($rule->positive_cases)), $positiveHits));
        $ok = $error === null && $missing === [] && $negativeHits === [];
        $detail = $error !== null ? 'Opengrep no pudo correr la regla: '.mb_substr($error, 0, 400) : ($ok ? 'Detecta los '.count($rule->positive_cases).' casos positivos y ninguno negativo.' : trim(($missing ? 'No detecta los casos positivos '.implode(', ', $missing).'. ' : '').($negativeHits ? 'Detecta por error los casos negativos '.implode(', ', $negativeHits).'.' : '')));
        $rule->forceFill(['test_status' => $ok ? 'ok' : 'falla', 'test_detail' => $detail, 'tested_at' => now()])->save();
    }

    /**
     * LEC-03: reincidencia por tecnología y equipo para todos; por persona, solo con el permiso (RN-210).
     *
     * @return array<string, mixed>
     */
    public function recurrence(bool $withPeople, int $days = 180): array
    {
        $since = now()->subDays($days);
        $occ = DefectOccurrence::where('detected_at', '>=', $since)->get();
        $patterns = DefectPattern::whereIn('id', $occ->pluck('pattern_id')->unique())->get()->keyBy('id');
        // Una aparición es «recurrente» si el patrón ya estaba en la biblioteca antes de esa aparición (y no es la que lo originó).
        $isRecurring = fn (DefectOccurrence $o) => ($p = $patterns[$o->pattern_id] ?? null) && $o->detected_at->gt($p->created_at->copy()->addMinute());
        $group = function (Collection $rows, callable $key, callable $label) use ($isRecurring): array {
            return $rows->groupBy($key)->map(fn (Collection $g, $k) => ['key' => (string) $k, 'label' => $label($k), 'recurring' => $g->filter($isRecurring)->count(), 'new' => $g->reject($isRecurring)->count()])->sortByDesc('recurring')->values()->all();
        };
        $teams = DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')->whereIn('team_members.user_id', $occ->pluck('user_id')->filter()->unique())->get(['team_members.user_id', 'teams.name'])->groupBy('user_id');
        $byTeam = [];
        foreach ($occ as $o) {
            foreach (($teams[$o->user_id] ?? collect([(object) ['name' => 'Sin equipo']])) as $t) {
                $byTeam[$t->name][] = $o;
            }
        }
        $users = $withPeople ? User::whereIn('id', $occ->pluck('user_id')->filter()->unique())->pluck('name', 'id') : collect();
        $rules = OrgRule::whereNotNull('pattern_id')->where('status', 'activa')->get();

        return [
            'days' => $days,
            'total' => $occ->count(),
            'recurring' => $occ->filter($isRecurring)->count(),
            'by_technology' => $group($occ, fn ($o) => $o->technology ?: 'Sin tecnología', fn ($k) => $k),
            'by_team' => collect($byTeam)->map(fn ($rows, $name) => ['key' => $name, 'label' => $name, 'recurring' => collect($rows)->filter($isRecurring)->count(), 'new' => collect($rows)->reject($isRecurring)->count()])->sortByDesc('recurring')->values()->all(),
            'by_person' => $withPeople ? $group($occ->whereNotNull('user_id'), fn ($o) => $o->user_id, fn ($k) => $users[$k] ?? 'Persona') : null,
            'by_pattern' => $group($occ, fn ($o) => $o->pattern_id, fn ($k) => $patterns[$k]->title ?? 'Patrón'),
            // Efecto de cada regla propia: apariciones del patrón en los 90 días antes y después de activarla.
            'rules' => $rules->map(fn (OrgRule $r) => [
                'rule_id' => $r->rule_id, 'version' => $r->version, 'pattern' => DefectPattern::find($r->pattern_id)?->title, 'since' => $r->approved_at?->toDateString(),
                'before' => DefectOccurrence::where('pattern_id', $r->pattern_id)->whereBetween('detected_at', [$r->approved_at?->copy()->subDays(90), $r->approved_at])->count(),
                'after' => DefectOccurrence::where('pattern_id', $r->pattern_id)->where('detected_at', '>', $r->approved_at)->count(),
            ])->values()->all(),
        ];
    }
}
