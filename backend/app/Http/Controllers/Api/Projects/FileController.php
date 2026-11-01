<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Finding;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Support\Audit\AuditLogger;
use App\Support\Files\FileStore;
use App\Support\Projects\Activities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proyecto · Archivos (S7a-1): lista con categorías, subir (proyecto, incidencia o hallazgo), ver,
 * descargar y borrar. La categoría «Auditoría» y los adjuntos de hallazgos solo los ve quien ve la
 * seguridad. Nada se descarga hasta que el antivirus lo revisa.
 * Ver: integrantes. Subir: «Crear» o «Comentar». Borrar: quien lo subió o «Administrar».
 */
class FileController extends ProjectBaseController
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $f = $request->validate(['category' => ['nullable', Rule::in(array_keys(FileStore::CATEGORIES))], 'issue' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100']]);
        $query = $this->visibleFiles($request, $project)->with(['uploader:id,name', 'issue:id,number,title']);
        if (! empty($f['category'])) {
            $query->where('category', $f['category']);
        }
        if (! empty($f['issue'])) {
            $query->whereHas('issue', fn ($q) => $q->where('number', $f['issue']));
        }
        if (! empty($f['q'])) {
            $query->where('name', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $f['q']).'%');
        }
        $user = $request->user();

        return response()->json(['data' => [
            'files' => $query->orderByDesc('id')->limit(500)->get()->map(fn (ProjectFile $x) => $this->row($project, $x))->values(),
            'categories' => collect(FileStore::CATEGORIES)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(),
            'used_bytes' => (int) ProjectFile::withTrashed()->sum('bytes'),
            'quota_bytes' => FileStore::ORG_QUOTA,
            'max_bytes' => FileStore::MAX_BYTES,
            'can_upload' => $this->canUpload($request, $project),
            'sees_security' => $this->projects->can($user, $project, 'sec_view'),
        ]]);
    }

    public function store(Request $request, Project $project, FileStore $store): JsonResponse
    {
        if (! $this->canUpload($request, $project)) {
            $this->authorizeChange($project, 'create');
        }
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.(FileStore::MAX_BYTES / 1024)],
            'category' => ['nullable', Rule::in(array_keys(FileStore::CATEGORIES))],
            'issue' => ['nullable', 'integer'],
            'finding_id' => ['nullable', 'integer'],
        ], ['file.max' => 'El archivo pasa de 25 MB.']);
        $issueId = ! empty($data['issue']) ? $this->findIssue($project, $data['issue'])->id : null;
        if (! empty($data['finding_id'])) {
            $this->authorizeProject($project, 'sec_view');
            if (! Finding::where('project_id', $project->id)->whereKey($data['finding_id'])->exists()) {
                return response()->json(['message' => 'Ese hallazgo no es de este proyecto.'], 404);
            }
        }
        if (($data['category'] ?? null) === 'auditoria') {
            $this->authorizeProject($project, 'sec_view');
        }
        try {
            $file = $store->store($project, $data['file'], ['category' => $data['category'] ?? ($issueId ? 'otros' : 'otros'), 'issue_id' => $issueId, 'finding_id' => $data['finding_id'] ?? null], $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => $this->row($project, $file->load('uploader:id,name', 'issue:id,number,title')), 'message' => match ($file->scan_status) {
            'limpio' => 'Archivo subido.',
            'infectado' => 'El antivirus encontró una amenaza y el archivo se bloqueó.',
            default => 'Archivo subido. Queda en revisión hasta que el antivirus lo revise.',
        }], $file->scan_status === 'infectado' ? 422 : 201);
    }

    public function download(Request $request, Project $project, int $file): StreamedResponse|JsonResponse
    {
        $this->authorizeProject($project);
        $model = $this->find($request, $project, $file);
        if ($model->scan_status !== 'limpio') {
            return response()->json(['message' => $model->scan_status === 'infectado' ? 'El antivirus bloqueó este archivo.' : 'El archivo todavía está en revisión del antivirus.'], 409);
        }
        $inline = $request->boolean('ver') && in_array($model->kind, ['pdf', 'imagen'], true);

        return Storage::disk('local')->download($model->path, $model->name, [
            'Content-Type' => $model->mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addcslashes($model->name, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    public function update(Request $request, Project $project, int $file): JsonResponse
    {
        $model = $this->find($request, $project, $file);
        $this->authorizeOwnerOrManage($request, $project, $model);
        $data = $request->validate(['category' => ['required', Rule::in(array_keys(FileStore::CATEGORIES))]]);
        if ($data['category'] === 'auditoria') {
            $this->authorizeProject($project, 'sec_view');
        }
        $model->update($data);

        return response()->json(['message' => 'Categoría guardada.']);
    }

    public function destroy(Request $request, Project $project, int $file, AuditLogger $audit): JsonResponse
    {
        $model = $this->find($request, $project, $file);
        $this->authorizeOwnerOrManage($request, $project, $model);
        $model->delete();
        Activities::log($project, null, 'file.delete', "Envió a la papelera el archivo {$model->name}");
        $audit->record('file.delete', "Envió a la papelera el archivo {$model->name} de {$project->key}", $model);

        return response()->json(['message' => 'Archivo enviado a la papelera.']);
    }

    private function visibleFiles(Request $request, Project $project)
    {
        $query = ProjectFile::where('project_id', $project->id);
        if (! $this->projects->can($request->user(), $project, 'sec_view')) {
            $query->where('category', '!=', 'auditoria')->whereNull('finding_id');
        }

        return $query;
    }

    private function find(Request $request, Project $project, int $id): ProjectFile
    {
        $file = $this->visibleFiles($request, $project)->find($id);
        if (! $file) {
            abort(response()->json(['message' => 'No encontramos ese archivo.'], 404));
        }

        return $file;
    }

    private function canUpload(Request $request, Project $project): bool
    {
        $u = $request->user();

        return ! $project->isArchived() && ($this->projects->can($u, $project, 'create') || $this->projects->can($u, $project, 'comment'));
    }

    private function authorizeOwnerOrManage(Request $request, Project $project, ProjectFile $file): void
    {
        if ($project->isArchived() || ! ($file->uploaded_by === $request->user()->id || $this->projects->can($request->user(), $project, 'manage'))) {
            abort(response()->json(['message' => 'Solo quien lo subió o quien administra el proyecto puede cambiarlo.'], 403));
        }
    }

    /** @return array<string, mixed> */
    private function row(Project $project, ProjectFile $f): array
    {
        return [
            'id' => $f->id,
            'name' => $f->name,
            'category' => $f->category,
            'kind' => $f->kind,
            'bytes' => $f->bytes,
            'scan_status' => $f->scan_status,
            'scan_detail' => $f->scan_detail,
            'issue' => $f->issue ? ['number' => $f->issue->number, 'key' => $project->key.'-'.$f->issue->number, 'title' => $f->issue->title] : null,
            'finding_id' => $f->finding_id,
            'source' => $f->source,
            'uploader' => $f->uploader?->name,
            'at' => $f->created_at?->toIso8601String(),
            'previewable' => in_array($f->kind, ['pdf', 'imagen'], true),
            'mine' => $f->uploaded_by === request()->user()->id,
        ];
    }
}
