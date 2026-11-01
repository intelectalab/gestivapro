<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\DeliveryCheck;
use App\Models\DocPage;
use App\Models\DocPageVersion;
use App\Models\Project;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\Standard;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Proyecto · Documentación (S7a-2): páginas con texto de formato sencillo (sin HTML) y diagramas
 * Mermaid, con historial de versiones (ver y volver a una anterior) y plantillas. Una página puede
 * usarse como evidencia del punto F7 del Estándar mínimo («Verificar entrega»).
 * Ver: integrantes. Crear y editar: «Crear». Borrar: «Administrar».
 */
class DocController extends ProjectBaseController
{
    public const TEMPLATES = [
        'arquitectura' => ['Arquitectura de la solución', "## Resumen\n\nQué hace el sistema y para quién.\n\n## Componentes\n\n```mermaid\nflowchart LR\n  Usuario --> Frontend --> API --> BaseDeDatos[(Base de datos)]\n```\n\n## Datos y seguridad\n\n- Dónde se guardan los datos\n- Cómo se separa la información de cada cliente\n"],
        'despliegue' => ['Manual de despliegue', "## Requisitos del servidor\n\n- Sistema operativo y versiones\n\n## Pasos\n\n1. Copiar el código\n2. Configurar el archivo de entorno (sin claves en el repositorio)\n3. Migrar la base de datos\n4. Programar las copias de seguridad\n\n## Cómo volver a la versión anterior\n\n"],
        'pruebas' => ['Plan de pruebas', "## Alcance\n\n## Flujos críticos\n\n| Flujo | Cómo se prueba | Resultado esperado |\n|---|---|---|\n| Ingreso | | |\n| Pago | | |\n\n## Pruebas de seguridad\n\n- Acceso a datos de otro usuario (IDOR)\n- Límite de intentos de ingreso\n"],
    ];

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $user = $request->user();

        return response()->json(['data' => [
            'pages' => DocPage::with('editor:id,name')->where('project_id', $project->id)->orderBy('title')->get()->map(fn (DocPage $p) => ['id' => $p->id, 'title' => $p->title, 'template' => $p->template, 'version' => $p->version, 'updated_at' => $p->updated_at?->toIso8601String(), 'editor' => $p->editor?->name, 'f7' => $this->isF7Evidence($project, $p)])->values(),
            'templates' => collect(self::TEMPLATES)->map(fn ($t, $k) => ['key' => $k, 'title' => $t[0]])->values(),
            'can_edit' => $this->projects->can($user, $project, 'create') && ! $project->isArchived(),
        ]]);
    }

    public function show(Request $request, Project $project, int $page): JsonResponse
    {
        $this->authorizeProject($project);
        $model = $this->find($project, $page);
        $user = $request->user();

        return response()->json(['data' => [
            'id' => $model->id,
            'title' => $model->title,
            'body' => $model->body,
            'version' => $model->version,
            'updated_at' => $model->updated_at?->toIso8601String(),
            'editor' => $model->editor?->name,
            'versions' => DocPageVersion::with('user:id,name')->where('page_id', $model->id)->orderByDesc('version')->limit(50)->get()->map(fn ($v) => ['version' => $v->version, 'title' => $v->title, 'by' => $v->user?->name, 'at' => $v->created_at?->toIso8601String()])->values(),
            'f7' => $this->isF7Evidence($project, $model),
            'can' => ['edit' => $this->projects->can($user, $project, 'create') && ! $project->isArchived(), 'delete' => $this->projects->can($user, $project, 'manage') && ! $project->isArchived(), 'f7' => $this->projects->can($user, $project, 'delivery_check') && $project->apply_delivery_standard && ! $project->isArchived()],
        ]]);
    }

    public function version(Project $project, int $page, int $version): JsonResponse
    {
        $this->authorizeProject($project);
        $model = $this->find($project, $page);
        $v = DocPageVersion::where('page_id', $model->id)->where('version', $version)->first();
        if (! $v) {
            return response()->json(['message' => 'No encontramos esa versión.'], 404);
        }

        return response()->json(['data' => ['version' => $v->version, 'title' => $v->title, 'body' => $v->body, 'at' => $v->created_at?->toIso8601String()]]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        $data = $request->validate([
            'template' => ['nullable', Rule::in(array_keys(self::TEMPLATES))],
            'title' => ['required_without:template', 'nullable', 'string', 'min:2', 'max:200'],
            'body' => ['nullable', 'string', 'max:100000'],
        ]);
        $template = isset($data['template']) ? self::TEMPLATES[$data['template']] : null;
        $page = DB::transaction(function () use ($data, $template, $project, $request) {
            $page = DocPage::create(['project_id' => $project->id, 'title' => trim($data['title'] ?? '') ?: $template[0], 'body' => $data['body'] ?? ($template[1] ?? ''), 'template' => $data['template'] ?? null, 'version' => 1, 'updated_by' => $request->user()->id]);
            $this->snapshot($page, $request->user()->id);

            return $page;
        });
        Activities::log($project, null, 'doc.create', "Creó la página «{$page->title}»");

        return response()->json(['data' => ['id' => $page->id], 'message' => 'Página creada.'], 201);
    }

    public function update(Request $request, Project $project, int $page): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        $model = $this->find($project, $page);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'body' => ['present', 'nullable', 'string', 'max:100000'],
            'base_version' => ['required', 'integer'],
        ]);
        // Si otra persona guardó mientras tanto, no se pisa su trabajo.
        if ((int) $data['base_version'] !== $model->version) {
            return response()->json(['message' => "Otra persona guardó la versión {$model->version} mientras editabas. Copia tus cambios, recarga la página y vuelve a aplicarlos."], 409);
        }
        if ($data['title'] === $model->title && (string) $data['body'] === $model->body) {
            return response()->json(['message' => 'No había cambios.']);
        }
        DB::transaction(function () use ($model, $data, $request) {
            $model->update(['title' => $data['title'], 'body' => (string) $data['body'], 'version' => $model->version + 1, 'updated_by' => $request->user()->id]);
            $this->snapshot($model, $request->user()->id);
        });
        Activities::log($project, null, 'doc.update', "Editó la página «{$model->title}» (versión {$model->version})");

        return response()->json(['data' => ['version' => $model->version], 'message' => 'Página guardada.']);
    }

    public function restore(Request $request, Project $project, int $page, int $version): JsonResponse
    {
        $this->authorizeChange($project, 'create');
        $model = $this->find($project, $page);
        $v = DocPageVersion::where('page_id', $model->id)->where('version', $version)->first();
        if (! $v) {
            return response()->json(['message' => 'No encontramos esa versión.'], 404);
        }
        DB::transaction(function () use ($model, $v, $request) {
            $model->update(['title' => $v->title, 'body' => $v->body, 'version' => $model->version + 1, 'updated_by' => $request->user()->id]);
            $this->snapshot($model, $request->user()->id);
        });
        Activities::log($project, null, 'doc.restore', "Volvió la página «{$model->title}» a la versión {$version}");

        return response()->json(['message' => "Se recuperó la versión {$version} (queda guardada como versión {$model->version})."]);
    }

    public function destroy(Project $project, int $page, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $page);
        $model->delete();
        $audit->record('doc.delete', "Envió a la papelera la página «{$model->title}» de {$project->key}", $model);

        return response()->json(['message' => 'Página enviada a la papelera.']);
    }

    /** Usa la página como evidencia del punto F7 («Manual de usuario y de despliegue») de la versión en curso. */
    public function markF7(Request $request, Project $project, int $page, Standard $standard, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'delivery_check');
        $model = $this->find($project, $page);
        $version = $standard->currentVersion($project);
        if (! $project->apply_delivery_standard || ! $version) {
            return response()->json(['message' => 'El proyecto no tiene una versión en curso con el Estándar mínimo.'], 422);
        }
        $check = DeliveryCheck::firstOrNew(['version_id' => $version->id, 'code' => 'F7']);
        $check->fill(['project_id' => $project->id, 'result' => 'cumple', 'evidence' => "Página de documentación «{$model->title}» (versión {$model->version}).", 'link' => rtrim((string) config('app.frontend_url'), '/')."/proyectos/{$project->key}/documentacion/{$model->id}", 'checked_by' => $request->user()->id, 'checked_at' => now()])->save();
        $audit->record('delivery.check', "Marcó F7 como cumple en la versión {$version->name} con la página «{$model->title}» ({$project->key})", $check);

        return response()->json(['message' => "La página quedó como evidencia de F7 en la versión {$version->name}."]);
    }

    private function snapshot(DocPage $page, int $userId): void
    {
        DocPageVersion::create(['page_id' => $page->id, 'version' => $page->version, 'title' => $page->title, 'body' => $page->body, 'user_id' => $userId]);
    }

    private function isF7Evidence(Project $project, DocPage $page): bool
    {
        return DeliveryCheck::where('project_id', $project->id)->where('code', 'F7')->where('result', 'cumple')->where('link', 'like', "%/documentacion/{$page->id}")->exists();
    }

    private function find(Project $project, int $id): DocPage
    {
        $page = DocPage::with('editor:id,name')->where('project_id', $project->id)->find($id);
        if (! $page) {
            abort(response()->json(['message' => 'No encontramos esa página.'], 404));
        }

        return $page;
    }
}
