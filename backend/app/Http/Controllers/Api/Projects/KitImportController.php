<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\KitImport;
use App\Models\Project;
use App\Support\Kits\KitImporter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * S46 (KIT-01, KIT-02) · Proyecto › Configuración › Importar kit: el CSV de Jira de un kit, con vista previa
 * (nuevas, cambiadas, sin cambios, retiradas y errores por fila) y luego todo o nada. Requiere «Editar todas».
 * No reemplaza al importador de incidencias (S7a-4), que sirve para otras planillas.
 */
class KitImportController extends ProjectBaseController
{
    private const PREVIEW_ROWS = 2000;

    public function preview(Request $request, Project $project, KitImporter $importer): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'kit_version' => ['required', 'string', 'max:40', 'regex:/^[\pL\pN .,_\-()]+$/u'],
        ], [
            'file.max' => 'El archivo pasa de 5 MB.',
            'kit_version.required' => 'Escribe la versión del kit (por ejemplo 1.9).',
            'kit_version.regex' => 'La versión del kit solo lleva letras, números, puntos y guiones.',
        ]);
        $file = $request->file('file');
        $text = (string) file_get_contents($file->getRealPath());
        $parsed = $importer->parse($text);
        if ($parsed['error']) {
            throw ValidationException::withMessages(['file' => $parsed['error']]);
        }
        $plan = $importer->plan($project, $parsed['items']);
        $token = null;
        if ($plan['errors'] === 0) {
            $token = Str::random(32);
            Cache::put($this->cacheKey($project, $request, $token), [
                'items' => $parsed['items'],
                'meta' => ['file_name' => $file->getClientOriginalName(), 'sha256' => hash('sha256', $text), 'kit_version' => trim($data['kit_version'])],
            ], now()->addMinutes(30));
        }

        return response()->json(['data' => $this->summary($plan) + ['token' => $token]]);
    }

    public function confirm(Request $request, Project $project, KitImporter $importer): JsonResponse
    {
        $this->authorizeChange($project, 'edit_all');
        $token = (string) $request->validate(['token' => ['required', 'string', 'size:32']])['token'];
        $cached = Cache::pull($this->cacheKey($project, $request, $token));
        if (! $cached) {
            return response()->json(['message' => 'La vista previa venció. Vuelve a subir el archivo.'], 422);
        }
        // Se vuelve a comparar con lo que hay ahora: alguien pudo cambiar el proyecto mientras tanto.
        $plan = $importer->plan($project, $cached['items']);
        if ($plan['errors'] > 0) {
            return response()->json(['message' => 'No se importó nada: el proyecto cambió y ahora hay errores. Vuelve a subir el archivo.'], 422);
        }
        try {
            $import = $importer->apply($project, $plan, $request->user(), $cached['meta']);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'No se importó nada: '.collect($e->errors())->flatten()->first()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'No se importó nada: '.$e->getMessage()], 422);
        } catch (QueryException $e) {
            // Dos importaciones a la vez: la segunda choca con el código único de la historia (RN-231).
            if (($e->errorInfo[0] ?? null) === '23505') {
                return response()->json(['message' => 'No se importó nada: otra importación del kit terminó mientras tanto. Vuelve a subir el archivo para ver la vista previa al día.'], 409);
            }
            throw $e;
        }
        $c = $import->counts;

        return response()->json([
            'message' => "Listo: {$c['creadas']} nuevas, {$c['actualizadas']} actualizadas, {$c['sin_cambios']} sin cambios y {$c['retiradas']} retiradas.",
            'data' => $this->row($import),
        ], 201);
    }

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        return response()->json(['data' => KitImport::with('user:id,name')->where('project_id', $project->id)->latest('id')->limit(50)->get()->map(fn (KitImport $i) => $this->row($i))]);
    }

    /** @return array<string, mixed> */
    private function row(KitImport $i): array
    {
        return [
            'id' => $i->id, 'file_name' => $i->file_name, 'sha256' => $i->sha256, 'kit_version' => $i->kit_version,
            'counts' => $i->counts, 'report' => $i->report ?? [], 'user' => $i->user?->name, 'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function summary(array $plan): array
    {
        $items = collect($plan['items']);
        $count = fn (string $action) => $items->where('action', $action)->count();

        return [
            'epics' => $items->where('type', 'epic')->count(),
            'stories' => $items->where('type', 'story')->count(),
            'with_code' => $items->where('type', 'story')->filter(fn ($i) => $i['code'])->count(),
            'criteria' => $items->sum(fn ($i) => count($i['criteria'])),
            'dependencies' => $items->sum(fn ($i) => count($i['blocked_by'])),
            'versions' => $items->pluck('versions')->flatten()->unique()->sort()->values(),
            'new_versions' => $plan['versions'],
            'new_labels' => $plan['labels'],
            'creates' => $count('crear'),
            'updates' => $count('actualizar'),
            'unchanged' => $count('sin_cambios'),
            'retires' => count($plan['retire']),
            'needs_review' => $items->where('needs_review', true)->count(),
            'errors' => $plan['errors'],
            'rows' => $items->take(self::PREVIEW_ROWS)->map(fn ($i) => [
                'row' => $i['row'], 'id' => $i['id'], 'type' => $i['type'], 'code' => $i['code'], 'title' => Str::limit($i['title'], 160),
                'action' => $i['action'] ?? 'crear', 'changes' => $i['changes'] ?? [], 'criteria' => count($i['criteria']),
                'needs_review' => $i['needs_review'] ?? false, 'errors' => $i['errors'], 'warnings' => $i['warnings'],
            ])->values(),
            'retired' => $plan['retire'],
        ];
    }

    private function cacheKey(Project $project, Request $request, string $token): string
    {
        return "kitimport:{$project->id}:{$request->user()->id}:{$token}";
    }
}
