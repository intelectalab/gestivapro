<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Version;
use App\Models\WorkflowState;
use App\Support\Projects\Activities;
use App\Support\Projects\IssueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Proyecto · Importar (S7a-4): incidencias desde CSV (separador «;» o «,») o Excel (.xlsx), hasta 1 000
 * filas. Primero una vista previa con los errores de cada fila; después se importa todo o nada.
 * Si «Código» trae una clave del proyecto (PCL-87), esa incidencia se actualiza.
 * Requiere «Editar todas».
 */
class ImportController extends ProjectBaseController
{
    public const MAX_ROWS = 1000;

    private const COLUMNS = ['codigo' => 'Código', 'tipo' => 'Tipo', 'titulo' => 'Título', 'descripcion' => 'Descripción', 'prioridad' => 'Prioridad', 'estado' => 'Estado', 'responsable' => 'Responsable (correo)', 'puntos' => 'Puntos', 'inicio' => 'Inicio', 'vence' => 'Vence', 'horas' => 'Horas estimadas', 'etiquetas' => 'Etiquetas', 'sprint' => 'Sprint', 'version' => 'Versión'];

    private const PRIORITIES = ['critica' => 'critica', 'crítica' => 'critica', 'alta' => 'alta', 'media' => 'media', 'baja' => 'baja'];

    public function template(Project $project): StreamedResponse
    {
        $this->authorizeProject($project, 'edit_all');
        $rows = [array_values(self::COLUMNS), ['', 'Tarea', 'Revisar el formulario de pago', 'Texto de ejemplo', 'Media', '', '', '3', today()->toDateString(), today()->addWeek()->toDateString(), '6', 'seguridad, pagos', '', '']];

        return response()->streamDownload(function () use ($rows) {
            echo "\u{FEFF}";
            foreach ($rows as $r) {
                echo implode(';', array_map(fn ($v) => preg_match('/[;"\n]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v, $r))."\r\n";
            }
        }, "plantilla-incidencias-{$project->key}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function preview(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $request->validate(['file' => ['required', 'file', 'max:5120']], ['file.max' => 'El archivo pasa de 5 MB.']);
        try {
            $raw = $this->read($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalName());
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            return response()->json(['message' => 'No se pudo leer el archivo. Usa la plantilla CSV o un Excel (.xlsx).'], 422);
        }
        [$header, $rows] = [array_shift($raw) ?? [], $raw];
        $map = $this->mapHeader($header);
        if (! isset($map['titulo']) && ! isset($map['codigo'])) {
            return response()->json(['message' => 'Falta la columna «Título» (o «Código» para actualizar). Usa la plantilla.'], 422);
        }
        $rows = array_values(array_filter($rows, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));
        if (count($rows) > self::MAX_ROWS) {
            return response()->json(['message' => 'El archivo tiene '.count($rows).' filas; el máximo es '.self::MAX_ROWS.'.'], 422);
        }
        if ($rows === []) {
            return response()->json(['message' => 'El archivo no tiene filas.'], 422);
        }

        $ctx = $this->context($project);
        $parsed = [];
        foreach ($rows as $i => $r) {
            $parsed[] = $this->parseRow($project, $ctx, $map, $r, $i + 2);
        }
        $errors = array_sum(array_map(fn ($p) => count($p['errors']), $parsed));
        $token = Str::random(32);
        if ($errors === 0) {
            Cache::put("import:{$project->id}:{$request->user()->id}:{$token}", $parsed, now()->addMinutes(30));
        }

        return response()->json(['data' => [
            'token' => $errors === 0 ? $token : null,
            'rows' => array_map(fn ($p) => ['line' => $p['line'], 'action' => $p['action'], 'key' => $p['key'], 'title' => $p['data']['title'] ?? $p['title_shown'], 'errors' => $p['errors'], 'warnings' => $p['warnings']], array_slice($parsed, 0, 1000)),
            'creates' => count(array_filter($parsed, fn ($p) => $p['action'] === 'crear')),
            'updates' => count(array_filter($parsed, fn ($p) => $p['action'] === 'actualizar')),
            'errors' => $errors,
            'columns' => array_values(array_intersect_key(self::COLUMNS, $map)),
        ]]);
    }

    public function confirm(Request $request, Project $project, IssueService $issues): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $token = (string) $request->validate(['token' => ['required', 'string', 'size:32']])['token'];
        $key = "import:{$project->id}:{$request->user()->id}:{$token}";
        $parsed = Cache::pull($key);
        if (! $parsed) {
            return response()->json(['message' => 'La vista previa venció. Vuelve a subir el archivo.'], 422);
        }
        try {
            [$created, $updated] = DB::transaction(function () use ($parsed, $project, $issues, $request) {
                $created = $updated = 0;
                foreach ($parsed as $p) {
                    if ($p['action'] === 'actualizar') {
                        $issue = Issue::where('project_id', $project->id)->findOrFail($p['issue_id']);
                        $issue->setRelation('project', $project);
                        $issues->update($issue, $p['data'], $request->user());
                        $updated++;
                    } else {
                        $issue = $issues->create($project, $p['data'], $request->user(), false);
                        if (isset($p['data']['status_id']) && $p['data']['status_id'] !== $issue->status_id) {
                            $issue->forceFill(['status_id' => $p['data']['status_id']])->save();
                        }
                        $created++;
                    }
                }

                return [$created, $updated];
            });
        } catch (ValidationException $e) {
            return response()->json(['message' => 'No se importó nada: '.collect($e->errors())->flatten()->first()], 422);
        }
        Activities::log($project, null, 'issue.import', "Importó {$created} incidencias nuevas y actualizó {$updated}");

        return response()->json(['message' => "Listo: {$created} nuevas y {$updated} actualizadas."]);
    }

    /** @return list<list<string>> */
    private function read(string $path, string $name): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if (str_starts_with($head, "PK\x03\x04")) {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getActiveSheet();
            $rows = [];
            foreach ($sheet->getRowIterator(1, self::MAX_ROWS + 5) as $row) {
                $cells = [];
                foreach ($row->getCellIterator('A', 'P') as $cell) {
                    $v = $cell->getValue();
                    $cells[] = Date::isDateTime($cell) && is_numeric($v) ? Date::excelToDateTimeObject($v)->format('Y-m-d') : trim((string) $v);
                }
                $rows[] = $cells;
            }

            return $rows;
        }
        $text = (string) file_get_contents($path);
        $text = str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($text, "\n") ?: '';
        $sep = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        $rows = [];
        while (($r = fgetcsv($handle, 0, $sep, '"', '')) !== false && count($rows) <= self::MAX_ROWS + 5) {
            $rows[] = array_map(fn ($v) => trim((string) $v), $r);
        }
        fclose($handle);

        return $rows;
    }

    /** @return array<string, int> columna => posición */
    private function mapHeader(array $header): array
    {
        $norm = fn (string $s) => Str::of($s)->lower()->ascii()->replaceMatches('/\(.*\)/', '')->trim()->value();
        $wanted = collect(self::COLUMNS)->mapWithKeys(fn ($label, $k) => [$norm($label) => $k])->all() + ['horas' => 'horas', 'clave' => 'codigo'];
        $map = [];
        foreach ($header as $i => $h) {
            $k = $wanted[$norm((string) $h)] ?? null;
            if ($k && ! isset($map[$k])) {
                $map[$k] = $i;
            }
        }

        return $map;
    }

    private function context(Project $project): array
    {
        return [
            'types' => IssueType::where('active', true)->get()->mapWithKeys(fn ($t) => [Str::lower(Str::ascii($t->name)) => $t->id, $t->key => $t->id])->all(),
            'default_type' => IssueType::where('key', 'tarea')->value('id') ?? IssueType::orderBy('id')->value('id'),
            'states' => WorkflowState::where('project_id', $project->id)->get()->mapWithKeys(fn ($s) => [Str::lower(Str::ascii($s->name)) => $s->id])->all(),
            'users' => User::withoutPlatformAdmins()->whereIn('id', DB::table('project_members')->where('project_id', $project->id)->select('user_id'))->pluck('id', 'email')->mapWithKeys(fn ($id, $email) => [Str::lower($email) => $id])->all(),
            'labels' => Label::where('project_id', $project->id)->get()->mapWithKeys(fn ($l) => [Str::lower($l->name) => $l->id])->all(),
            'sprints' => Sprint::where('project_id', $project->id)->get()->mapWithKeys(fn ($s) => [Str::lower($s->name) => $s->id])->all(),
            'versions' => Version::where('project_id', $project->id)->pluck('id', 'name')->all(),
            'issues' => Issue::where('project_id', $project->id)->pluck('id', 'number')->all(),
        ];
    }

    private function parseRow(Project $project, array $ctx, array $map, array $r, int $line): array
    {
        $get = fn (string $k) => isset($map[$k]) ? trim((string) ($r[$map[$k]] ?? '')) : null;
        $errors = $warnings = [];
        $data = [];
        $action = 'crear';
        $issueId = null;
        $key = null;

        if (($code = $get('codigo')) !== null && $code !== '') {
            if (preg_match('/^'.preg_quote($project->key, '/').'-(\d+)$/i', $code, $m) === 1 && isset($ctx['issues'][(int) $m[1]])) {
                $action = 'actualizar';
                $issueId = $ctx['issues'][(int) $m[1]];
                $key = strtoupper($code);
            } else {
                $errors[] = "El código «{$code}» no es una incidencia de {$project->key}.";
            }
        }
        $set = function (string $field, $value) use (&$data) {
            $data[$field] = $value;
        };
        if (($v = $get('titulo')) !== null && $v !== '') {
            mb_strlen($v) > 200 ? $errors[] = 'El título pasa de 200 caracteres.' : $set('title', $v);
        } elseif ($action === 'crear') {
            $errors[] = 'Falta el título.';
        }
        if (($v = $get('descripcion')) !== null && $v !== '') {
            $set('description', mb_substr($v, 0, 20000));
        }
        if (($v = $get('tipo')) !== null && $v !== '') {
            ($id = $ctx['types'][Str::lower(Str::ascii($v))] ?? null) ? $set('type_id', $id) : $errors[] = "El tipo «{$v}» no existe.";
        } elseif ($action === 'crear') {
            $set('type_id', $ctx['default_type']);
        }
        if (($v = $get('prioridad')) !== null && $v !== '') {
            ($p = self::PRIORITIES[Str::lower($v)] ?? null) ? $set('priority', $p) : $errors[] = "La prioridad «{$v}» no existe (Crítica, Alta, Media o Baja).";
        }
        if (($v = $get('estado')) !== null && $v !== '') {
            ($id = $ctx['states'][Str::lower(Str::ascii($v))] ?? null) ? $set('status_id', $id) : $errors[] = "El estado «{$v}» no existe en el flujo del proyecto.";
        }
        if (($v = $get('responsable')) !== null && $v !== '') {
            ($id = $ctx['users'][Str::lower($v)] ?? null) ? $set('assignee_id', $id) : $errors[] = "«{$v}» no es del equipo del proyecto.";
        }
        if (($v = $get('puntos')) !== null && $v !== '') {
            ctype_digit($v) && (int) $v <= 100 ? $set('points', (int) $v) : $errors[] = 'Los puntos van de 0 a 100.';
        }
        if (($v = $get('horas')) !== null && $v !== '') {
            is_numeric(str_replace(',', '.', $v)) && (float) str_replace(',', '.', $v) <= 999 ? $set('estimate_hours', (float) str_replace(',', '.', $v)) : $errors[] = 'Las horas estimadas no son un número válido.';
        }
        foreach (['inicio' => 'start_on', 'vence' => 'due_on'] as $col => $field) {
            if (($v = $get($col)) !== null && $v !== '') {
                $date = $this->date($v);
                $date ? $set($field, $date) : $errors[] = "La fecha «{$v}» no es válida (usa AAAA-MM-DD o DD/MM/AAAA).";
            }
        }
        if (isset($data['start_on'], $data['due_on']) && $data['start_on'] > $data['due_on']) {
            $errors[] = 'El inicio es después del vencimiento.';
        }
        if (($v = $get('etiquetas')) !== null && $v !== '') {
            $ids = [];
            foreach (array_filter(array_map('trim', explode(',', $v))) as $name) {
                isset($ctx['labels'][Str::lower($name)]) ? $ids[] = $ctx['labels'][Str::lower($name)] : $warnings[] = "La etiqueta «{$name}» no existe y se ignora.";
            }
            $set('label_ids', $ids);
        }
        if (($v = $get('sprint')) !== null && $v !== '') {
            ($id = $ctx['sprints'][Str::lower($v)] ?? null) ? $set('sprint_id', $id) : $errors[] = "El sprint «{$v}» no existe.";
        }
        if (($v = $get('version')) !== null && $v !== '') {
            ($id = $ctx['versions'][$v] ?? null) ? $set('version_id', $id) : $errors[] = "La versión «{$v}» no existe.";
        }

        return ['line' => $line, 'action' => $action, 'issue_id' => $issueId, 'key' => $key, 'data' => $data, 'errors' => $errors, 'warnings' => $warnings, 'title_shown' => $key];
    }

    private function date(string $v): ?string
    {
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $fmt) {
            $d = \DateTime::createFromFormat('!'.$fmt, $v);
            if ($d && $d->format($fmt) === $v) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }
}
