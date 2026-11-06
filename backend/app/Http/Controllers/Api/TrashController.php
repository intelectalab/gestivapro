<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocPage;
use App\Models\Issue;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Access;
use App\Support\Projects\Activities;
use App\Support\Projects\ProjectAccess;
use App\Support\Trash\Trash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Papelera (S7b-6): incidencias, proyectos, archivos y páginas enviadas a la papelera en los últimos
 * 30 días. Restaura quien lo borró, quien administra el proyecto o el Administrador; «Vaciar» solo el
 * Administrador. Pasados 30 días se borran solos (tfa:trash-purge).
 */
class TrashController extends Controller
{
    public function __construct(private readonly ProjectAccess $projects, private readonly Access $access, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $since = now()->subDays(Trash::DAYS);
        $visible = Project::withTrashed()->get()->filter(fn (Project $p) => $this->canSeeProject($user, $p))->keyBy('id');
        $rows = collect();

        foreach (Project::onlyTrashed()->where('deleted_at', '>=', $since)->get() as $p) {
            if ($this->canRestore($user, $p, $p->deleted_by)) {
                $rows->push($this->row('proyecto', $p, $p->name, $p->key, $user));
            }
        }
        foreach ([['incidencia', Issue::class], ['archivo', ProjectFile::class], ['pagina', DocPage::class]] as [$type, $class]) {
            foreach ($class::onlyTrashed()->whereIn('project_id', $visible->keys())->where('deleted_at', '>=', $since)->orderByDesc('deleted_at')->limit(300)->get() as $m) {
                $project = $visible[$m->project_id];
                $title = match ($type) {
                    'incidencia' => $project->key.'-'.$m->number.' · '.$m->title, 'archivo' => $m->name, default => $m->title
                };
                $rows->push($this->row($type, $m, $title, $project->key, $user, $project));
            }
        }

        return response()->json(['data' => [
            'rows' => $rows->sortByDesc('deleted_at')->values(),
            'days' => Trash::DAYS,
            'can_empty' => $this->access->isOrgAdmin($user),
        ]]);
    }

    public function restore(Request $request, string $type, int $id): JsonResponse
    {
        [$model, $project] = $this->find($request, $type, $id);
        if ($type === 'incidencia' && $project?->trashed()) {
            return response()->json(['message' => 'Primero restaura el proyecto '.$project->key.'.'], 422);
        }
        $model->restore();
        $label = $this->label($type, $model, $project);
        if ($project) {
            Activities::log($project, $type === 'incidencia' ? $model : null, 'trash.restore', "Restauró {$label} de la papelera");
        }
        $this->audit->record('trash.restore', "Restauró {$label} de la papelera", $model);

        return response()->json(['message' => ucfirst($label).' volvió a su lugar.']);
    }

    /** Borrado definitivo de un elemento (solo el Administrador). */
    public function destroy(Request $request, string $type, int $id, Trash $trash): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Borrar para siempre es solo para el Administrador.'], 403);
        }
        [$model, $project] = $this->find($request, $type, $id);
        $label = $this->label($type, $model, $project);
        $trash->forceDelete($model);
        $this->audit->record('trash.delete', "Borró para siempre {$label}", null, null, ['tipo' => $type, 'id' => $id]);

        return response()->json(['message' => 'Borrado para siempre.']);
    }

    public function empty(Request $request, Trash $trash): JsonResponse
    {
        if (! $this->access->isOrgAdmin($request->user())) {
            return response()->json(['message' => 'Vaciar la papelera es solo para el Administrador.'], 403);
        }
        $n = $trash->purge(null);
        $this->audit->record('trash.empty', "Vació la papelera ({$n} elementos)");

        return response()->json(['message' => "Papelera vacía ({$n} elementos borrados para siempre)."]);
    }

    /** @return array{0: Model, 1: Project|null} */
    private function find(Request $request, string $type, int $id): array
    {
        abort_unless(in_array($type, ['proyecto', 'incidencia', 'archivo', 'pagina'], true), 404);
        $class = ['proyecto' => Project::class, 'incidencia' => Issue::class, 'archivo' => ProjectFile::class, 'pagina' => DocPage::class][$type];
        $model = $class::onlyTrashed()->find($id);
        $project = $model ? ($type === 'proyecto' ? $model : Project::withTrashed()->find($model->project_id)) : null;
        if (! $model || ! $project || ! $this->canRestore($request->user(), $project, $model->deleted_by)) {
            abort(response()->json(['message' => 'No encontramos ese elemento en la papelera.'], 404));
        }

        return [$model, $project];
    }

    private function canSeeProject(User $user, Project $p): bool
    {
        return $this->access->isOrgAdmin($user) || $this->projects->can($user, $p, 'view');
    }

    /** Restaura quien lo borró (si todavía ve el proyecto), quien administra el proyecto o el Administrador. */
    private function canRestore(User $user, Project $project, ?int $deletedBy): bool
    {
        if ($this->access->isOrgAdmin($user)) {
            return true;
        }
        $copy = $project->replicate()->forceFill(['id' => $project->id, 'status' => $project->trashed() ? 'activo' : $project->status]);

        return $this->projects->can($user, $copy, 'manage') || ($deletedBy === $user->id && $this->projects->can($user, $copy, 'view'));
    }

    /** @return array<string, mixed> */
    private function row(string $type, Model $m, string $title, string $projectKey, User $user, ?Project $project = null): array
    {
        return [
            'type' => $type,
            'id' => $m->id,
            'title' => $title,
            'project' => $projectKey,
            'deleted_by' => $m->deleted_by ? User::find($m->deleted_by, ['id', 'name'])?->name : null,
            'deleted_at' => $m->deleted_at?->toIso8601String(),
            'purge_on' => $m->deleted_at?->copy()->addDays(Trash::DAYS)->toDateString(),
            'can_restore' => $type === 'proyecto' || $this->canRestore($user, $project, $m->deleted_by),
        ];
    }

    private function label(string $type, Model $m, ?Project $project): string
    {
        return match ($type) {
            'proyecto' => "el proyecto {$m->key}",
            'incidencia' => "la incidencia {$project->key}-{$m->number}",
            'archivo' => "el archivo {$m->name}",
            default => "la página «{$m->title}»",
        };
    }
}
