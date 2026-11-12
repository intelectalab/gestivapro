<?php

namespace App\Http\Controllers\Api\Projects;

use App\Models\Project;
use App\Models\Repository;
use App\Models\Webhook;
use App\Support\Audit\AuditLogger;
use App\Support\Integrations\Webhooks;
use App\Support\Network\PublicAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Configuración del proyecto · Integraciones: estado de GitHub, webhooks de salida (genérico firmado
 * o Slack) y el runner de escaneo (llega en S4). Solo quien administra el proyecto.
 */
class IntegrationController extends ProjectBaseController
{
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project, 'manage');
        $repo = Repository::where('project_id', $project->id)->first();

        return response()->json(['data' => [
            'github' => $repo ? ['full_name' => $repo->fullName(), 'has_token' => $repo->hasToken(), 'last_synced_at' => $repo->last_synced_at?->toIso8601String(), 'last_sync_error' => $repo->last_sync_error] : null,
            'webhooks' => Webhook::where('project_id', $project->id)->orderBy('id')->get()->map(fn (Webhook $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'url' => $w->url,
                'format' => $w->format,
                'events' => $w->events,
                'active' => $w->active,
                'last_status' => $w->last_status,
                'last_error' => $w->last_error,
                'last_sent_at' => $w->last_sent_at?->toIso8601String(),
            ])->values(),
            'events' => Webhooks::EVENT_LABELS,
        ]]);
    }

    public function store(Request $request, Project $project, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $data = $request->validate($this->rules(true));
        if ($problem = PublicAddress::webhookProblem($data['url'])) {
            return response()->json(['message' => $problem, 'errors' => ['url' => [$problem]]], 422);
        }
        if (Webhook::where('project_id', $project->id)->count() >= 10) {
            return response()->json(['message' => 'Un proyecto puede tener hasta 10 webhooks.'], 422);
        }

        $secret = Str::random(40);
        $hook = Webhook::create($data + ['project_id' => $project->id, 'secret_encrypted' => $secret, 'active' => true, 'created_by' => $request->user()->id]);
        $audit->record('webhook.create', "Creó el webhook «{$hook->name}» en {$project->key}", $hook, null, ['url' => $hook->url, 'eventos' => $hook->events]);

        return response()->json([
            'data' => ['id' => $hook->id, 'secret' => $hook->format === 'generico' ? $secret : null],
            'message' => $hook->format === 'generico' ? 'Webhook creado. Copia el secreto ahora: no se vuelve a mostrar.' : 'Webhook de Slack creado.',
        ], 201);
    }

    public function update(Request $request, Project $project, int $webhook, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $hook = Webhook::where('project_id', $project->id)->findOrFail($webhook);
        $data = $request->validate($this->rules(false));
        if (isset($data['url']) && ($problem = PublicAddress::webhookProblem($data['url']))) {
            return response()->json(['message' => $problem, 'errors' => ['url' => [$problem]]], 422);
        }
        $before = $hook->only(['name', 'url', 'events', 'active']);
        $hook->update($data);
        $audit->record('webhook.update', "Cambió el webhook «{$hook->name}» en {$project->key}", $hook, $before, $hook->only(['name', 'url', 'events', 'active']));

        return response()->json(['message' => 'Webhook guardado.']);
    }

    /** S25 (SEC-18): cambia el secreto de un webhook genérico. El nuevo se muestra una sola vez. */
    public function rotate(Project $project, int $webhook, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $hook = Webhook::where('project_id', $project->id)->findOrFail($webhook);
        if ($hook->format !== 'generico') {
            return response()->json(['message' => 'Los webhooks de Slack no usan secreto.'], 422);
        }
        $secret = Str::random(40);
        $hook->forceFill(['secret_encrypted' => $secret])->save();
        $audit->record('webhook.rotate', "Cambió el secreto del webhook «{$hook->name}» en {$project->key}", $hook);

        return response()->json(['data' => ['secret' => $secret], 'message' => 'Secreto cambiado. Cópialo ahora y actualízalo en el sistema que recibe los avisos: el anterior ya no sirve.']);
    }

    public function destroy(Project $project, int $webhook, AuditLogger $audit): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $hook = Webhook::where('project_id', $project->id)->findOrFail($webhook);
        $hook->delete();
        $audit->record('webhook.delete', "Eliminó el webhook «{$hook->name}» de {$project->key}", $hook);

        return response()->json(['message' => 'Webhook eliminado.']);
    }

    /** Envía un aviso de prueba y cuenta qué respondió el destino. */
    public function test(Project $project, int $webhook, Webhooks $webhooks): JsonResponse
    {
        $this->authorizeChange($project, 'manage');
        $hook = Webhook::where('project_id', $project->id)->findOrFail($webhook);
        $result = $webhooks->send($hook, 'ping', 'Aviso de prueba de GestivaPro', ['project' => $project->key], now()->toIso8601String());

        return response()->json(['message' => $result['ok'] ? "El destino respondió {$result['status']}: funciona." : "No funcionó: {$result['error']}", 'data' => $result], $result['ok'] ? 200 : 422);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:80'],
            'url' => [$req, 'string', 'max:500'],
            'format' => [$creating ? 'required' : 'prohibited', Rule::in(['generico', 'slack'])],
            'events' => [$req, 'array', 'min:1'],
            'events.*' => [Rule::in(Webhook::EVENTS)],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
