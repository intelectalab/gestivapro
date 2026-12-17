<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use App\Support\Ai\AiBudget;
use App\Support\Ai\AiClient;
use App\Support\Ai\Verification;
use App\Support\Projects\ProjectAccess;
use App\Support\Security\ResultParser;
use App\Support\Tenancy\OrgContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S38-7 · Chat con la IA del «asistente» (Configuración › IA). Solo para quien trabaja en proyectos de la organización
 * (ve código o seguridad en alguno); sobre un proyecto, solo si la persona puede ver su seguridad. Respeta el tope
 * mensual, limpia secretos y datos personales antes de enviar y deja registro de cada consulta (se borra a los 90 días).
 */
class AiChatController extends Controller
{
    private const MAX_MESSAGES = 20;

    private const MAX_CHARS = 8000;

    /** Toda la conversación que se manda en una consulta (unos 9 000 tokens). */
    private const MAX_TOTAL_CHARS = 30000;

    /** Consultas del chat por persona y por día (además del límite diario de la organización). */
    private const PER_PERSON_DAILY = 60;

    public function __construct(private readonly AiClient $client, private readonly AiBudget $budget, private readonly ProjectAccess $projects, private readonly OrgContext $context) {}

    public function status(Request $request): JsonResponse
    {
        $provider = $this->provider();

        return response()->json(['data' => [
            'allowed' => $this->worksOnProjects($request->user()),
            'ready' => $provider !== null,
            'provider' => $provider?->provider,
            'model' => $provider?->model,
        ]]);
    }

    public function chat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:'.self::MAX_MESSAGES],
            'messages.*.role' => ['required', 'string', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:'.self::MAX_CHARS],
            'project_key' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z][A-Z0-9]{1,9}$/'],
        ]);
        $user = $request->user();
        if (! $this->worksOnProjects($user)) {
            return response()->json(['message' => 'El asistente es para quienes trabajan en los proyectos de la organización.'], 403);
        }
        $provider = $this->provider();
        if (! $provider) {
            return response()->json(['message' => 'El asistente con IA está apagado: lo activa el Administrador en Configuración › IA.'], 422);
        }
        if (! $provider->policy_accepted_at) {
            return response()->json(['message' => 'El chat envía lo que escribes al proveedor de IA: falta que el Administrador acepte la política de datos del asistente en Configuración › IA.'], 422);
        }

        $system = (string) file_get_contents(resource_path('prompts/chat_asistente_v1.md'));
        $project = null;
        if (! empty($data['project_key'])) {
            $project = Project::where('key', $data['project_key'])->first();
            if ($project && $this->projects->can($user, $project, 'sec_view')) {
                $open = Finding::where('project_id', $project->id)->whereIn('status', Finding::OPEN);
                $critical = (clone $open)->where('severity', 'critica')->count();
                $system .= "\n\nProyecto de la conversación: {$project->key} · ".Verification::clean((string) $project->name).". Hallazgos abiertos: {$open->count()} (críticos: {$critical}).";
            } else {
                $project = null; // otro proyecto o sin permiso: se responde sin contexto, sin decir si existe
            }
        }
        $messages = array_slice($data['messages'], -self::MAX_MESSAGES);
        $input = collect($messages)->map(fn ($m) => ($m['role'] === 'assistant' ? 'Asistente' : 'Persona').': '.Verification::clean((string) $m['content']))->implode("\n\n");
        if (mb_strlen($input) > self::MAX_TOTAL_CHARS) {
            return response()->json(['message' => 'La conversación es muy larga: empieza una nueva o acorta el mensaje.'], 422);
        }

        // Límites de uso: el diario de la organización (el mismo del asistente de hallazgos), uno por persona y el tope mensual.
        $orgKey = 'ai-uso:'.$this->context->orgId().':'.today()->toDateString();
        $userKey = 'ai-chat:'.$this->context->orgId().':'.$user->id.':'.today()->toDateString();
        if ((int) Cache::get($orgKey, 0) >= (int) $provider->daily_limit) {
            return response()->json(['message' => "Se llegó al límite de {$provider->daily_limit} consultas de hoy para la organización."], 422);
        }
        if ((int) Cache::get($userKey, 0) >= self::PER_PERSON_DAILY) {
            return response()->json(['message' => 'Llegaste al límite de '.self::PER_PERSON_DAILY.' consultas de hoy al asistente.'], 422);
        }
        $cap = $this->budget->cap();
        $estimate = (int) ceil(mb_strlen($system.$input) / 3.5) + 2500;
        if ($cap > 0 && $this->budget->usedThisMonth() + $estimate > $cap) {
            return response()->json(['message' => 'La organización está por llegar a su tope de tokens de IA de este mes. Lo cambia el Administrador en Configuración › IA.'], 422);
        }
        Cache::put($orgKey, (int) Cache::get($orgKey, 0) + 1, now()->endOfDay());
        Cache::put($userKey, (int) Cache::get($userKey, 0) + 1, now()->endOfDay());

        try {
            $this->budget->assertAvailable($project?->id);
            $result = $this->client->complete($provider, $system, "Conversación hasta ahora (responde al último mensaje de la persona):\n\n{$input}", 2500);
        } catch (QueryException $e) {
            report($e);

            return response()->json(['message' => 'El asistente no pudo responder. Intenta de nuevo en un momento.'], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'El asistente no pudo responder. Intenta de nuevo en un momento.'], 422);
        }
        $this->budget->record($provider, 'asistente', ['project_id' => $project?->id, 'prompt_hash' => hash('sha256', $system), 'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'], 'duration_ms' => $result['ms'], 'status' => 'ok', 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 30_000, '')], 'user_id' => $user->id]);

        return response()->json(['data' => [
            'reply' => ResultParser::cleanAiOutput($result['text']),
            'provider' => $provider->provider,
            'model' => $provider->model,
        ]]);
    }

    /** IA del asistente lista: encendida, con proveedor, modelo y clave. */
    private function provider(): ?AiProvider
    {
        $provider = AiProvider::where('usage', 'asistente')->first();

        return $provider?->ready() ? $provider : null;
    }

    /** Trabaja en algún proyecto: ve su código o su seguridad (los clientes y el portal de auditorías, no). */
    private function worksOnProjects(User $user): bool
    {
        return Cache::remember('ai-chat-permitido:'.$this->context->orgId().':'.$user->id, now()->addMinutes(5),
            fn () => Project::orderBy('id')->limit(500)->get()->contains(fn (Project $p) => $this->projects->can($user, $p, 'code_view') || $this->projects->can($user, $p, 'sec_view')));
    }
}
