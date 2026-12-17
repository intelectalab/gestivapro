<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use App\Support\Ai\AiBudget;
use App\Support\Ai\AiClient;
use App\Support\Ai\Verification;
use App\Support\Audit\AuditLogger;
use App\Support\Help\HelpIndex;
use App\Support\Help\ProjectFacts;
use App\Support\Security\ResultParser;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S48 (AYU-01, RN-239) · Consultas en modo «Ayuda»: la IA del asistente responde SOLO con los artículos del Centro de ayuda
 * (el texto que guarda el servidor) y la pantalla donde está la persona; cita el artículo; si no está en la ayuda lo dice y
 * ofrece «Preguntar a una persona». Nunca hace acciones. La usan todos, también los clientes; sin IA, quedan los
 * artículos (los busca la pantalla) y la consulta a una persona.
 *
 * S49 (AYU-02): también responde por el estado de los proyectos con los datos de solo lectura que arma ProjectFacts (las
 * mismas consultas y permisos de la cartera). El proyecto que la persona no ve y los pedidos de acción se contestan sin IA.
 */
class HelpController extends Controller
{
    private const MAX_MESSAGES = 12;

    private const MAX_CHARS = 2000;

    /** El mismo límite diario por persona del chat técnico (S38-7): se cuentan juntos. */
    private const PER_PERSON_DAILY = 60;

    private const TEMPLATE = 'prompts/ayuda_v1.md';

    public function __construct(private readonly AiClient $client, private readonly AiBudget $budget, private readonly OrgContext $context, private readonly AuditLogger $audit, private readonly ProjectFacts $facts) {}

    public function status(): JsonResponse
    {
        $provider = $this->provider();

        return response()->json(['data' => ['ai' => $provider !== null]]);
    }

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:'.self::MAX_MESSAGES],
            'messages.*.role' => ['required', 'string', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:'.self::MAX_CHARS],
            'slugs' => ['nullable', 'array', 'max:3'], 'slugs.*' => ['string', 'max:80'],
            'screen' => ['nullable', 'array'], 'screen.path' => ['nullable', 'string', 'max:300'], 'screen.title' => ['nullable', 'string', 'max:200'],
            'project_key' => ['nullable', 'string', 'max:20'],
        ]);
        $user = $request->user();
        $messages = array_slice($data['messages'], -self::MAX_MESSAGES);
        $question = (string) (collect($messages)->where('role', 'user')->last()['content'] ?? '');
        $facts = $this->facts->resolve($user, $question, $data['project_key'] ?? null);
        if ($facts['kind'] === 'denied' || $facts['kind'] === 'action') {
            $this->audit->record('help.ask', ($facts['kind'] === 'action' ? 'Pidió una acción a la ayuda (no se hizo): «' : 'Preguntó por un proyecto que no ve: «').Str::limit(Verification::clean($question), 120).'»');

            return response()->json(['data' => ['answer' => $facts['answer'], 'found' => $facts['kind'] === 'action', 'sources' => $facts['sources'] ?? [], 'suggest_person' => false]]);
        }
        $provider = $this->provider();
        if (! $provider) {
            return response()->json(['message' => 'La ayuda con IA está apagada: revisa los artículos o pregunta a una persona.', 'code' => 'ai_off'], 422);
        }
        $orgKey = 'ai-uso:'.$this->context->orgId().':'.today()->toDateString();
        $userKey = 'ai-chat:'.$this->context->orgId().':'.$user->id.':'.today()->toDateString();
        if ((int) Cache::get($orgKey, 0) >= (int) $provider->daily_limit || (int) Cache::get($userKey, 0) >= self::PER_PERSON_DAILY) {
            return response()->json(['message' => 'Se llegó al límite de consultas de hoy. Puedes preguntar a una persona.', 'code' => 'limit'], 422);
        }

        $articles = HelpIndex::pick((array) ($data['slugs'] ?? []), $question);
        $links = $facts['kind'] === 'data' ? $facts['links'] : [];
        $input = $this->input($messages, $articles, (array) ($data['screen'] ?? []), $facts['kind'] === 'data' ? $facts['text'] : null);
        try {
            $this->budget->assertAvailable();
            Cache::put($orgKey, (int) Cache::get($orgKey, 0) + 1, now()->endOfDay());
            Cache::put($userKey, (int) Cache::get($userKey, 0) + 1, now()->endOfDay());
            $template = (string) file_get_contents(resource_path(self::TEMPLATE));
            $result = $this->client->complete($provider, $template, $input, 1500);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'La ayuda no pudo responder. Intenta de nuevo o pregunta a una persona.'], 422);
        }
        $parsed = $this->parse($result['text'], $articles, $links);
        $this->budget->record($provider, 'ayuda', ['prompt_hash' => hash('sha256', $template), 'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'],
            'duration_ms' => $result['ms'], 'status' => $parsed ? 'ok' : 'descartada', 'input' => $input, 'output' => ['raw' => Str::limit($result['text'], 20_000, '')], 'user_id' => $user->id]);
        $this->audit->record('help.ask', 'Consultó la ayuda: «'.Str::limit(Verification::clean($question), 120).'»');

        return response()->json(['data' => $parsed ?? [
            'answer' => 'Esto no está en la ayuda.', 'found' => false, 'sources' => [], 'suggest_person' => true,
        ]]);
    }

    /** IA del asistente lista y con su política aceptada. */
    private function provider(): ?AiProvider
    {
        $provider = AiProvider::where('usage', 'asistente')->first();

        return $provider?->ready() && $provider->policy_accepted_at ? $provider : null;
    }

    /**
     * Lo único que sale hacia la IA: la conversación (limpia), la pantalla y el texto de los artículos.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  list<array<string, string>>  $articles
     * @param  array<string, mixed>  $screen
     */
    private function input(array $messages, array $articles, array $screen, ?string $facts = null): string
    {
        $parts = ['Pantalla: '.Str::limit(Verification::clean((string) ($screen['title'] ?? '')), 120).' ('.Str::limit(preg_replace('/[^\w\/\-?=&.]/u', '', (string) ($screen['path'] ?? '')), 200).')'];
        $parts[] = "\nArtículos del Centro de ayuda:";
        foreach ($articles as $a) {
            $parts[] = "\n--- slug: {$a['slug']} · {$a['title']}\n{$a['text']}";
        }
        if ($articles === []) {
            $parts[] = '(ningún artículo se parece a la pregunta)';
        }
        if ($facts !== null) {
            $parts[] = "\nDatos de solo lectura que la persona ya puede ver (cada cifra con la ruta de su pantalla):\n".$facts;
        }
        $parts[] = "\nConversación (responde al último mensaje de la persona):";
        foreach ($messages as $m) {
            $parts[] = ($m['role'] === 'assistant' ? 'Ayuda' : 'Persona').': '.ResultParser::maskPersonalData(Verification::clean((string) $m['content']));
        }

        return implode("\n", $parts);
    }

    /**
     * La respuesta se valida contra su esquema: solo puede citar los artículos que se le dieron.
     *
     * @param  list<array<string, string>>  $articles
     * @param  array<string, string>  $links  rutas de pantalla que venían en los datos (solo esas se pueden citar)
     * @return array{answer: string, found: bool, sources: list<array{kind: string, ref: string, title: string}>, suggest_person: bool}|null
     */
    private function parse(string $text, array $articles, array $links = []): ?array
    {
        $json = json_decode(trim(preg_replace('/^```(json)?|```$/m', '', $text) ?? $text), true);
        if (! is_array($json) || ! is_string($json['answer'] ?? null) || ! is_bool($json['found'] ?? null)) {
            return null;
        }
        $given = collect($articles)->keyBy('slug');
        $sources = collect((array) ($json['sources'] ?? []))->filter(fn ($s) => is_array($s) && ($s['kind'] ?? '') === 'articulo' && $given->has($s['ref'] ?? ''))
            ->map(fn ($s) => ['kind' => 'articulo', 'ref' => (string) $s['ref'], 'title' => (string) $given[$s['ref']]['title']])->unique('ref')->values()
            ->merge(collect((array) ($json['sources'] ?? []))->filter(fn ($s) => is_array($s) && ($s['kind'] ?? '') === 'pantalla' && isset($links[$s['ref'] ?? '']))
                ->map(fn ($s) => ['kind' => 'pantalla', 'ref' => (string) $s['ref'], 'title' => (string) $links[$s['ref']]])->unique('ref')->values())->take(6)->values()->all();
        $found = $json['found'] && $sources !== [];

        return [
            'answer' => $found ? Str::limit(ResultParser::cleanAiOutput((string) $json['answer']), 4000) : 'Esto no está en la ayuda.',
            'found' => $found,
            'sources' => $found ? $sources : [],
            'suggest_person' => ! $found || (bool) ($json['suggest_person'] ?? false),
        ];
    }
}
