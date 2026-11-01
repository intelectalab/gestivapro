<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Support\Audit\AuditLogger;
use App\Support\Collab\Forms;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Proyecto · Formularios (S7a-3): constructor, enlace (público o interno), activar/desactivar,
 * cambiar el enlace y los envíos. El formulario público se responde sin iniciar sesión
 * (`/api/formularios/{token}`); el interno, con sesión y siendo de la organización.
 * Administrar: «Administrar». Responder uno interno: cualquiera de la organización que vea el proyecto.
 */
class FormController extends ProjectBaseController
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');

        return response()->json(['data' => [
            'forms' => Form::where('project_id', $project->id)->orderBy('id')->get()->map(fn (Form $f) => $this->row($f))->values(),
            'types' => IssueType::where('active', true)->orderBy('id')->get(['id', 'key', 'name']),
            'field_types' => collect(Forms::TYPES)->map(fn ($n, $k) => ['key' => $k, 'name' => $n])->values(),
            'can_edit' => ! $project->isArchived(),
        ]]);
    }

    public function store(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $this->validated($request);
        $form = Form::create($data + ['project_id' => $project->id, 'token' => Forms::newToken(), 'created_by' => $request->user()->id]);
        $audit->record('form.create', "Creó el formulario «{$form->name}» ({$form->access}) en {$project->key}", $form);

        return response()->json(['data' => $this->row($form), 'message' => 'Formulario creado.'], 201);
    }

    public function update(Request $request, Project $project, int $form, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $form);
        $data = $this->validated($request, false);
        $before = $model->only(['access', 'active']);
        $model->update($data);
        $audit->record('form.update', "Cambió el formulario «{$model->name}» de {$project->key}", $model, $before, $model->only(['access', 'active']));

        return response()->json(['message' => 'Formulario guardado.']);
    }

    /** Cambia el enlace: el anterior deja de funcionar. */
    public function rotate(Project $project, int $form, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $form);
        $model->update(['token' => Forms::newToken()]);
        $audit->record('form.rotate', "Cambió el enlace del formulario «{$model->name}» de {$project->key}", $model);

        return response()->json(['data' => $this->row($model), 'message' => 'Enlace nuevo listo; el anterior ya no funciona.']);
    }

    public function destroy(Project $project, int $form, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $model = $this->find($project, $form);
        $model->delete();
        $audit->record('form.delete', "Quitó el formulario «{$model->name}» de {$project->key}", $model);

        return response()->json(['message' => 'Formulario quitado. Las incidencias que creó se conservan.']);
    }

    public function submissions(Project $project, int $form): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $model = $this->find($project, $form);

        return response()->json(['data' => FormSubmission::where('form_id', $model->id)->orderByDesc('id')->limit(200)->get()->map(fn ($s) => ['id' => $s->id, 'at' => $s->created_at?->toIso8601String(), 'issue' => $s->issue_id ? $project->key.'-'.Issue::whereKey($s->issue_id)->value('number') : null, 'public' => $s->user_id === null])->values()]);
    }

    // ---------- Responder (público o interno) ----------

    public function showPublic(Request $request, string $token, OrgContext $context): JsonResponse
    {
        [$form, $orgId] = $this->byToken($token, $context);
        if ($form->access === 'interno') {
            return $this->internalOnly($request, $form, $orgId, $context, fn () => response()->json(['data' => Forms::publicView($form)]));
        }

        return response()->json(['data' => $context->runForOrg($orgId, fn () => Forms::publicView($form->load('project:id,name')))]);
    }

    public function submitPublic(Request $request, string $token, OrgContext $context, Forms $forms): JsonResponse
    {
        [$form, $orgId] = $this->byToken($token, $context);
        $respond = function () use ($form, $request, $forms, $orgId, $context) {
            try {
                $issue = $context->runForOrg($orgId, fn () => $forms->submit($form->load('project'), $request, $form->access === 'interno' ? $request->user() : null));
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return response()->json(['message' => $form->access === 'interno' ? "Enviado. Se creó {$issue->key()}." : 'Gracias, recibimos tu envío.'], 201);
        };

        return $form->access === 'interno' ? $this->internalOnly($request, $form, $orgId, $context, $respond) : $respond();
    }

    /** @return array{0: Form, 1: string} */
    private function byToken(string $token, OrgContext $context): array
    {
        $form = preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1 ? $context->runAsSystem(fn () => Form::with('project:id,name,status,org_id')->where('token', $token)->first()) : null;
        if (! $form || ! $form->active || ! $form->project || $form->project->isArchived()) {
            abort(response()->json(['message' => 'Este formulario no existe o ya no recibe respuestas.'], 404));
        }

        return [$form, $form->org_id];
    }

    /** Un formulario interno solo lo responde alguien con sesión que ve el proyecto. */
    private function internalOnly(Request $request, Form $form, string $orgId, OrgContext $context, callable $then): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Este formulario es interno: ingresa al sistema para responderlo.'], 401);
        }
        $context->setOrg($orgId);
        if (! $this->projects->can($user, $form->project, 'view')) {
            return response()->json(['message' => 'Este formulario no existe o ya no recibe respuestas.'], 404);
        }

        return $then();
    }

    private function find(Project $project, int $id): Form
    {
        $form = Form::where('project_id', $project->id)->find($id);
        if (! $form) {
            abort(response()->json(['message' => 'No encontramos ese formulario.'], 404));
        }

        return $form;
    }

    /** @return array<string, mixed> */
    private function row(Form $f): array
    {
        return $f->only(['id', 'name', 'intro', 'access', 'type_id', 'active', 'fields', 'submissions']) + ['url' => rtrim((string) config('app.frontend_url'), '/').'/f/'.$f->token];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating = true): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'min:3', 'max:150'],
            'intro' => ['nullable', 'string', 'max:500'],
            'access' => [$req, Rule::in(['publico', 'interno'])],
            'type_id' => [$req, 'integer', Rule::exists('issue_types', 'id')->where('org_id', app(OrgContext::class)->orgId())],
            'active' => ['sometimes', 'boolean'],
            'fields' => [$req, 'array', 'min:1', 'max:15'],
            'fields.*.label' => ['required', 'string', 'min:2', 'max:80'],
            'fields.*.type' => ['required', Rule::in(array_keys(Forms::TYPES))],
            'fields.*.required' => ['boolean'],
            'fields.*.options' => ['nullable', 'array', 'max:30'],
            'fields.*.options.*' => ['string', 'max:80'],
        ], ['fields.min' => 'Agrega al menos un campo.', 'type_id.exists' => 'Ese tipo de incidencia no existe.']);
        if (isset($data['fields'])) {
            $seen = [];
            $data['fields'] = array_values(array_map(function ($f) use (&$seen) {
                $key = Str::slug($f['label'], '_') ?: 'campo';
                while (isset($seen[$key])) {
                    $key .= '_2';
                }
                $seen[$key] = true;
                if ($f['type'] === 'lista' && count(array_filter($f['options'] ?? [], 'strlen')) === 0) {
                    abort(response()->json(['message' => "La lista «{$f['label']}» necesita opciones.", 'errors' => ['fields' => ['Agrega opciones a la lista.']]], 422));
                }

                return ['key' => $key, 'label' => trim($f['label']), 'type' => $f['type'], 'required' => (bool) ($f['required'] ?? false), 'options' => $f['type'] === 'lista' ? array_values(array_filter(array_map('trim', $f['options']), 'strlen')) : null];
            }, $data['fields']));
            if (count(array_filter($data['fields'], fn ($f) => $f['type'] === 'archivo')) > 2) {
                abort(response()->json(['message' => 'Máximo dos campos de archivo por formulario.'], 422));
            }
        }

        return $data;
    }
}
