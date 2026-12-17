<?php

namespace App\Support\Kits;

use App\Models\Issue;
use App\Models\IssueDependency;
use App\Models\IssueType;
use App\Models\KitImport;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Support\Audit\AuditLogger;
use App\Support\Planning\Dependencies;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * S46 (KIT-01, KIT-02) · Importar el backlog de un kit: el CSV de Jira que acompaña a cada kit (encabezados en
 * inglés y columnas repetidas). Cada épica queda como incidencia «Épica» y cada historia como «Requisito» con su
 * código (ENT-01) en kit_code, sus criterios y sus dependencias.
 *
 * Reimportar actualiza por kit_code (RN-230): título, descripción, criterios, versión, prioridad, épica y
 * dependencias. Nunca toca estado, responsable, sprint, horas ni comentarios, y nunca borra: lo que ya no viene
 * queda «retirada». Una historia terminada cuyos criterios cambiaron queda «por volver a verificar».
 */
class KitImporter
{
    public const MAX_ROWS = 2000;

    /** «ENT-01 · Como sistema…» → código y título. */
    public const CODE_PATTERN = '/^([A-Za-z][A-Za-z0-9]{0,9}-\d{1,4})\s*·\s*(.+)$/us';

    private const PRIORITIES = ['highest' => 'critica', 'high' => 'alta', 'medium' => 'media', 'low' => 'baja', 'lowest' => 'baja'];

    private const REQUIRED = ['issue id', 'issue type', 'summary'];

    public function __construct(
        private readonly IssueService $issues,
        private readonly Dependencies $dependencies,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Lee el CSV (UTF-8 con o sin BOM) y devuelve una fila por épica o historia, con sus errores y avisos.
     *
     * @return array{items: list<array<string, mixed>>, error: ?string}
     */
    public function parse(string $text): array
    {
        $text = str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            return ['items' => [], 'error' => 'El archivo no está en UTF-8. Expórtalo de nuevo desde el kit sin cambiar la codificación.'];
        }
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        $records = [];
        while (($r = fgetcsv($handle, 0, ',', '"', '')) !== false && count($records) <= self::MAX_ROWS + 1) {
            $records[] = $r;
        }
        fclose($handle);

        $header = array_map(fn ($h) => Str::lower(trim((string) $h)), array_shift($records) ?? []);
        $missing = array_diff(self::REQUIRED, $header);
        if ($missing !== []) {
            return ['items' => [], 'error' => 'No es el CSV de un kit: faltan las columnas '.implode(', ', array_map(fn ($m) => '«'.Str::title($m).'»', $missing)).'.'];
        }
        $records = array_values(array_filter($records, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));
        if (count($records) > self::MAX_ROWS) {
            return ['items' => [], 'error' => 'El archivo tiene más de '.self::MAX_ROWS.' filas.'];
        }
        if ($records === []) {
            return ['items' => [], 'error' => 'El archivo no tiene filas.'];
        }

        $items = [];
        foreach ($records as $i => $r) {
            $items[] = $this->parseRow($header, $r, $i + 1);
        }

        return ['items' => $this->crossCheck($items), 'error' => null];
    }

    /**
     * Compara lo que trae el archivo con lo que ya hay en el proyecto: nuevas, cambiadas (con qué cambió), sin
     * cambios y retiradas.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{items: list<array<string, mixed>>, retire: list<array{id: int, code: string, title: string}>, versions: list<string>, labels: list<string>, errors: int}
     */
    public function plan(Project $project, array $items): array
    {
        $typeIds = IssueType::whereIn('key', ['epica', 'requisito'])->pluck('id', 'key');
        $epics = Issue::where('project_id', $project->id)->where('type_id', $typeIds['epica'] ?? 0)->get()->keyBy(fn (Issue $i) => Str::lower($i->title));
        $stories = Issue::with('status')->where('project_id', $project->id)->whereNotNull('kit_code')->get()->keyBy(fn (Issue $i) => Str::upper($i->kit_code));
        $versions = Version::where('project_id', $project->id)->get()->keyBy('name');
        $labels = Label::where('project_id', $project->id)->pluck('name')->map(fn ($n) => Str::lower($n))->flip();
        $byId = collect($items)->keyBy('id');
        $refOf = fn (array $it) => $it['type'] === 'story' && $it['code'] ? $it['code'] : 'épica «'.$it['title'].'»';

        foreach ($items as &$it) {
            foreach ($it['versions'] as $v) {
                if (isset($versions[$v]) && $versions[$v]->status === 'cancelada') {
                    $it['errors'][] = "La versión {$v} está cancelada en el proyecto.";
                }
            }
            $existing = $it['type'] === 'epic' ? ($epics[Str::lower($it['title'])] ?? null) : ($it['code'] ? ($stories[$it['code']] ?? null) : null);
            $it['issue_id'] = $existing?->id;
            $it['needs_review'] = false;
            if (! $existing) {
                $it['action'] = 'crear';
                $it['changes'] = [];

                continue;
            }
            $changes = [];
            if ($it['type'] === 'story' && $existing->title !== $it['title']) {
                $changes[] = 'título';
            }
            if (trim((string) $existing->description) !== $it['description']) {
                $changes[] = 'descripción';
            }
            if ($it['type'] === 'story') {
                $current = collect($existing->acceptance_criteria ?? [])->pluck('text')->map(fn ($t) => trim((string) $t))->values()->all();
                if ($current !== $it['criteria']) {
                    $changes[] = 'criterios';
                    $it['needs_review'] = $existing->status?->category === 'terminado';
                }
                if ($existing->priority !== $it['priority']) {
                    $changes[] = 'prioridad';
                }
                $version = $it['versions'][0] ?? null;
                if (($existing->version_id ? $versions->firstWhere('id', $existing->version_id)?->name : null) !== $version) {
                    $changes[] = 'versión';
                }
                $parentTitle = $it['parent'] !== null ? Str::lower((string) ($byId[$it['parent']]['title'] ?? '')) : null;
                if (($parentTitle === null ? null : ($epics[$parentTitle]->id ?? -1)) !== $existing->parent_id) {
                    $changes[] = 'épica';
                }
                $wanted = collect($it['blocked_by'])->filter(fn ($id) => isset($byId[$id]))->map(fn ($id) => $refOf($byId[$id]))->sort()->values()->all();
                if ($this->kitBlockers($existing)->sort()->values()->all() !== $wanted) {
                    $changes[] = 'dependencias';
                }
                if ($existing->kit_status === 'retirada') {
                    $changes[] = 'vuelve a estar vigente';
                }
            }
            $it['action'] = $changes === [] ? 'sin_cambios' : 'actualizar';
            $it['changes'] = $changes;
        }
        unset($it);

        $codes = collect($items)->pluck('code')->filter()->flip();
        $retire = $stories->filter(fn (Issue $i, string $code) => ! isset($codes[$code]) && $i->kit_status !== 'retirada')
            ->map(fn (Issue $i) => ['id' => $i->id, 'code' => $i->kit_code, 'title' => $i->title])->values()->all();
        $allVersions = collect($items)->pluck('versions')->flatten()->unique()->values();
        $allLabels = collect($items)->pluck('labels')->flatten()->unique()->values();

        return [
            'items' => $items,
            'retire' => $retire,
            'versions' => $allVersions->reject(fn ($v) => isset($versions[$v]))->values()->all(),
            'labels' => $allLabels->reject(fn ($l) => isset($labels[Str::lower($l)]))->values()->all(),
            'errors' => array_sum(array_map(fn ($it) => count($it['errors']), $items)),
        ];
    }

    /**
     * Aplica el plan: todo o nada.
     *
     * @param  array{items: list<array<string, mixed>>, retire: list<array{id: int, code: string, title: string}>, versions: list<string>, labels: list<string>, errors: int}  $plan
     * @param  array{file_name: string, sha256: string, kit_version: string}  $meta
     */
    public function apply(Project $project, array $plan, User $actor, array $meta): KitImport
    {
        return DB::transaction(function () use ($project, $plan, $actor, $meta): KitImport {
            $typeIds = IssueType::whereIn('key', ['epica', 'requisito'])->pluck('id', 'key');
            foreach ($plan['versions'] as $name) {
                Version::create(['project_id' => $project->id, 'name' => $name, 'status' => 'planificada']);
            }
            foreach ($plan['labels'] as $name) {
                Label::create(['project_id' => $project->id, 'name' => $name]);
            }
            $versionIds = Version::where('project_id', $project->id)->pluck('id', 'name');
            $labelIds = Label::where('project_id', $project->id)->get()->mapWithKeys(fn (Label $l) => [Str::lower($l->name) => $l->id]);

            $issueOf = [];
            $counts = ['epicas' => 0, 'historias' => 0, 'creadas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0, 'retiradas' => 0, 'criterios' => 0, 'dependencias' => 0, 'por_volver_a_verificar' => 0];
            $report = [];
            // Primero las épicas: las historias las necesitan como principal.
            $ordered = collect($plan['items'])->sortBy(fn ($it) => $it['type'] === 'epic' ? 0 : 1)->values();
            foreach ($ordered as $it) {
                $counts[$it['type'] === 'epic' ? 'epicas' : 'historias']++;
                $counts['criterios'] += count($it['criteria']);
                $data = [
                    'title' => $it['title'],
                    'description' => $it['description'] !== '' ? $it['description'] : null,
                    'priority' => $it['priority'],
                    'label_ids' => collect($it['labels'])->map(fn ($l) => $labelIds[Str::lower($l)])->values()->all(),
                ];
                if ($it['type'] === 'story') {
                    $data['parent_id'] = $it['parent'] !== null ? ($issueOf[$it['parent']]->id ?? null) : null;
                    $data['version_id'] = isset($it['versions'][0]) ? $versionIds[$it['versions'][0]] : null;
                }

                if ($it['action'] === 'crear') {
                    $data['type_id'] = $typeIds[$it['type'] === 'epic' ? 'epica' : 'requisito'];
                    $data['acceptance_criteria'] = array_map(fn ($t) => ['text' => $t, 'done' => false], $it['criteria']);
                    $issue = $this->issues->create($project, $data, $actor, false);
                    if ($it['type'] === 'story' && $it['code']) {
                        $issue->forceFill(['kit_code' => $it['code'], 'kit_status' => 'vigente'])->save();
                    }
                    $counts['creadas']++;
                } else {
                    $issue = Issue::where('project_id', $project->id)->findOrFail($it['issue_id']);
                    $issue->setRelation('project', $project);
                    if ($it['action'] === 'actualizar') {
                        // Solo lo que viene del kit; estado, responsable, sprint, horas y comentarios no se tocan.
                        $done = collect($issue->acceptance_criteria ?? [])->mapWithKeys(fn ($c) => [trim((string) ($c['text'] ?? '')) => (bool) ($c['done'] ?? false)]);
                        $data['acceptance_criteria'] = array_map(fn ($t) => ['text' => $t, 'done' => $done[$t] ?? false], $it['criteria']);
                        if ($it['type'] === 'epic') {
                            unset($data['acceptance_criteria']);
                        }
                        $data['label_ids'] = array_values(array_unique(array_merge(DB::table('issue_labels')->where('issue_id', $issue->id)->pluck('label_id')->all(), $data['label_ids'])));
                        $issue = $this->issues->update($issue, $data, $actor);
                        $counts['actualizadas']++;
                    } else {
                        $counts['sin_cambios']++;
                    }
                    $fill = $it['type'] === 'story' ? ['kit_status' => 'vigente'] : [];
                    if ($it['needs_review']) {
                        $fill['kit_needs_review'] = true;
                        $counts['por_volver_a_verificar']++;
                    }
                    if ($fill !== []) {
                        $issue->forceFill($fill)->save();
                    }
                }
                $issueOf[$it['id']] = $issue;
                if ($it['action'] !== 'sin_cambios') {
                    $report[] = ['code' => $it['code'] ?? null, 'title' => Str::limit($it['title'], 120), 'action' => $it['action'], 'changes' => $it['changes']];
                }
            }

            foreach ($plan['retire'] as $r) {
                Issue::where('project_id', $project->id)->whereKey($r['id'])->update(['kit_status' => 'retirada']);
                Activities::log($project, Issue::find($r['id']), 'kit.retire', "{$r['code']} ya no viene en el kit: queda retirada (no se borra)");
                $report[] = ['code' => $r['code'], 'title' => Str::limit($r['title'], 120), 'action' => 'retirar', 'changes' => []];
                $counts['retiradas']++;
            }

            $counts['dependencias'] = $this->syncDependencies($project, $plan['items'], $issueOf, $actor);

            $import = KitImport::create([
                'project_id' => $project->id, 'user_id' => $actor->id, 'file_name' => Str::limit($meta['file_name'], 190, ''),
                'sha256' => $meta['sha256'], 'kit_version' => $meta['kit_version'], 'counts' => $counts, 'report' => $report,
            ]);
            $summary = "Importó la versión {$meta['kit_version']} del kit: {$counts['creadas']} nuevas, {$counts['actualizadas']} actualizadas, {$counts['sin_cambios']} sin cambios y {$counts['retiradas']} retiradas";
            Activities::log($project, null, 'kit.import', $summary);
            $this->audit->record('kit.import', "{$project->key}: {$summary}", $import, null, ['sha256' => $meta['sha256'], 'counts' => $counts]);

            return $import;
        });
    }

    /** @return Collection<int, string> lo que bloquea a la incidencia y vino de un kit */
    private function kitBlockers(Issue $issue): Collection
    {
        $epicType = IssueType::where('key', 'epica')->value('id');

        return Issue::whereIn('id', IssueDependency::where('blocked_id', $issue->id)->select('blocker_id'))->get()
            ->map(fn (Issue $b) => $b->kit_code ? Str::upper($b->kit_code) : ($b->type_id === $epicType ? 'épica «'.$b->title.'»' : null))
            ->filter()->values();
    }

    /**
     * Agrega las dependencias que pide el kit y quita las que el kit ya no pide (solo entre incidencias del kit; las
     * que agregó una persona hacia otras incidencias se quedan).
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, Issue>  $issueOf
     */
    private function syncDependencies(Project $project, array $items, array $issueOf, User $actor): int
    {
        $kitIds = collect($issueOf)->map(fn (Issue $i) => $i->id)->flip();
        $total = 0;
        foreach ($items as $it) {
            $blocked = $issueOf[$it['id']];
            $wanted = collect($it['blocked_by'])->map(fn ($id) => $issueOf[$id]->id)->unique();
            $total += $wanted->count();
            $current = IssueDependency::where('blocked_id', $blocked->id)->pluck('blocker_id');
            foreach ($current->diff($wanted)->filter(fn ($id) => isset($kitIds[$id])) as $blockerId) {
                IssueDependency::where('blocked_id', $blocked->id)->where('blocker_id', $blockerId)->delete();
            }
            foreach ($wanted->diff($current) as $blockerId) {
                try {
                    $this->dependencies->add($project, Issue::findOrFail($blockerId)->setRelation('project', $project), $blocked->setRelation('project', $project), $actor);
                } catch (RuntimeException $e) {
                    throw new RuntimeException("Dependencia de {$it['title']}: {$e->getMessage()}");
                }
            }
        }

        return $total;
    }

    /**
     * @param  list<string>  $header
     * @param  list<string|null>  $r
     * @return array<string, mixed>
     */
    private function parseRow(array $header, array $r, int $row): array
    {
        $all = function (string $name) use ($header, $r): array {
            $values = [];
            foreach ($header as $i => $h) {
                if ($h === $name && trim((string) ($r[$i] ?? '')) !== '') {
                    $values[] = trim((string) $r[$i]);
                }
            }

            return $values;
        };
        $one = fn (string $name) => $all($name)[0] ?? '';
        $errors = $warnings = [];

        $id = $one('issue id');
        if (! ctype_digit($id)) {
            $errors[] = 'Falta el Issue Id o no es un número.';
        }
        $type = match (Str::lower($one('issue type'))) {
            'epic' => 'epic',
            'story' => 'story',
            default => null,
        };
        if ($type === null) {
            $errors[] = 'El Issue Type «'.$one('issue type').'» no es Epic ni Story.';
        }
        $summary = preg_replace('/\s+/u', ' ', $one('summary'));
        $code = null;
        $title = $summary;
        if ($type === 'story') {
            if (preg_match(self::CODE_PATTERN, $summary, $m) === 1) {
                $code = Str::upper($m[1]);
                $title = trim($m[2]);
            } else {
                $warnings[] = 'Sin código de historia (ENT-01 · …): se importa sin código y no se podrá reimportar ni vincular por código.';
            }
        }
        if ($title === '') {
            $errors[] = 'Falta el Summary.';
        } elseif (mb_strlen($title) > 200) {
            $errors[] = 'El título pasa de 200 caracteres.';
        }

        [$criteria, $description] = $this->splitDescription(str_replace("\r\n", "\n", $one('description')));
        foreach ($criteria as $c) {
            if (mb_strlen($c) > 1000) {
                $errors[] = 'Un criterio pasa de 1 000 caracteres.';
            }
        }
        if (mb_strlen($description) > 20000) {
            $errors[] = 'La descripción pasa de 20 000 caracteres.';
        }

        $priorityRaw = $one('priority');
        $priority = self::PRIORITIES[Str::lower($priorityRaw)] ?? null;
        if ($priority === null) {
            $priority = 'media';
            if ($priorityRaw !== '') {
                $warnings[] = "La prioridad «{$priorityRaw}» no se reconoce: queda Media.";
            }
        }

        $versions = array_values(array_unique($all('fix version')));
        $labels = array_values(array_unique(array_merge($all('labels'), array_map(fn ($v) => 'v'.$v, $versions))));
        foreach (array_merge($versions, $labels) as $name) {
            if (mb_strlen($name) > 40) {
                $errors[] = "«{$name}» pasa de 40 caracteres (versiones y etiquetas).";
            }
        }

        return [
            'row' => $row, 'id' => $id, 'type' => $type, 'code' => $code, 'title' => $title, 'description' => $description,
            'criteria' => $criteria, 'parent' => $one('parent') !== '' ? $one('parent') : null, 'labels' => $labels, 'priority' => $priority,
            'versions' => $versions, 'blocked_by' => array_values(array_unique($all('blocked by'))), 'errors' => $errors, 'warnings' => $warnings,
        ];
    }

    /**
     * Las líneas «- …» después de «Criterios de aceptación:» son los criterios; el resto queda en la descripción.
     *
     * @return array{0: list<string>, 1: string}
     */
    private function splitDescription(string $text): array
    {
        $lines = explode("\n", $text);
        $criteria = [];
        $rest = [];
        $inside = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^criterios de aceptaci[oó]n\s*:\s*$/iu', $trimmed) === 1) {
                $inside = true;

                continue;
            }
            if ($inside && str_starts_with($trimmed, '- ')) {
                $criteria[] = trim(substr($trimmed, 2));

                continue;
            }
            if ($inside && $trimmed === '' && $criteria === []) {
                continue;
            }
            $inside = false;
            $rest[] = $line;
        }

        return [$criteria, trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $rest)))];
    }

    /**
     * Revisa lo que depende de otras filas: Issue Id y códigos repetidos, épica principal y dependencias que existan
     * en el mismo archivo.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function crossCheck(array $items): array
    {
        $ids = array_count_values(array_filter(array_column($items, 'id'), fn ($v) => $v !== ''));
        $codes = array_count_values(array_filter(array_column($items, 'code')));
        $types = array_column($items, 'type', 'id');
        foreach ($items as &$it) {
            if ($it['id'] !== '' && ($ids[$it['id']] ?? 0) > 1) {
                $it['errors'][] = "El Issue Id {$it['id']} está repetido.";
            }
            if ($it['code'] && ($codes[$it['code']] ?? 0) > 1) {
                $it['errors'][] = "El código {$it['code']} está repetido.";
            }
            if ($it['parent'] !== null) {
                if (! isset($types[$it['parent']])) {
                    $it['errors'][] = "Su Parent ({$it['parent']}) no está en el archivo.";
                } elseif ($types[$it['parent']] !== 'epic' || $it['type'] !== 'story') {
                    $it['errors'][] = "Su Parent ({$it['parent']}) debe ser una épica y solo las historias tienen épica.";
                }
            }
            $missing = array_values(array_filter($it['blocked_by'], fn ($b) => ! isset($types[$b])));
            if ($missing !== []) {
                $it['errors'][] = 'Sus Blocked By '.implode(' y ', $missing).' no están en el archivo.';
            }
            if (in_array($it['id'], $it['blocked_by'], true)) {
                $it['errors'][] = 'Se bloquea a sí misma.';
            }
        }

        return $items;
    }
}
