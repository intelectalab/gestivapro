<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HelpQuery;
use App\Models\HelpQueryMessage;
use App\Models\Membership;
use App\Models\Project;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Notify\Notifier;
use App\Support\Organizations\OrgSettings;
use App\Support\Projects\ProjectAccess;
use App\Support\Security\ResultParser;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * S48 (AYU-03, DT-23) · «Preguntar a una persona»: la consulta va a los responsables de consultas de la organización (de
 * fábrica, los administradores). Funciona sin IA. Quien pregunta ve sus consultas y repregunta en el mismo hilo; los
 * responsables las ven todas en la bandeja y, al responder, pueden marcar «Falta en la ayuda» (lista «Artículos por
 * escribir»). Una persona solo ve las suyas; otra organización: 404.
 */
class HelpQueriesController extends Controller
{
    public function __construct(private readonly OrgContext $context, private readonly OrgSettings $settings, private readonly Notifier $notifier, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['bandeja' => ['nullable', 'boolean'], 'estado' => ['nullable', 'in:pendiente,respondida,cerrada']]);
        $inbox = (bool) ($data['bandeja'] ?? false);
        if ($inbox && ! $this->isResponder($user)) {
            return response()->json(['message' => 'La bandeja de consultas es de los responsables de consultas de la organización.'], 403);
        }
        $rows = HelpQuery::with('user:id,name', 'project:id,key')->when(! $inbox, fn ($q) => $q->where('user_id', $user->id))
            ->when($data['estado'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderByRaw("case status when 'pendiente' then 0 when 'respondida' then 1 else 2 end")->orderByDesc('updated_at')->limit(200)->get();

        return response()->json(['data' => [
            'rows' => $rows->map(fn (HelpQuery $h) => $this->row($h))->values(),
            'responder' => $this->isResponder($user),
            'counts' => $inbox ? HelpQuery::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n) : null,
        ]]);
    }

    public function store(Request $request, ProjectAccess $projects): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:5', 'max:4000'],
            'conversation' => ['nullable', 'array', 'max:12'], 'conversation.*.role' => ['required', 'in:user,assistant'], 'conversation.*.content' => ['required', 'string', 'max:4000'],
            'screen' => ['nullable', 'array'], 'screen.path' => ['nullable', 'string', 'max:300'], 'screen.title' => ['nullable', 'string', 'max:200'],
            'project_key' => ['nullable', 'string', 'max:10'],
        ], ['question.min' => 'Escribe tu consulta (al menos 5 caracteres).']);
        $user = $request->user();
        $project = ! empty($data['project_key']) ? Project::where('key', strtoupper($data['project_key']))->first() : null;
        if ($project && ! $projects->can($user, $project, 'view')) {
            $project = null; // sin acceso: la consulta queda sin proyecto, sin decir si existe
        }
        $query = DB::transaction(function () use ($data, $user, $project): HelpQuery {
            $query = HelpQuery::create([
                'user_id' => $user->id, 'project_id' => $project?->id, 'subject' => Str::limit(trim(preg_replace('/\s+/u', ' ', $data['question'])), 190),
                // Solo una dirección interna («/proyectos/…»): se muestra como enlace en la bandeja.
                'screen_path' => isset($data['screen']['path']) && preg_match('#^/(?!/)[\w\-/?=&.%]*$#u', (string) $data['screen']['path']) ? Str::limit((string) $data['screen']['path'], 290, '') : null,
                'screen_title' => isset($data['screen']['title']) ? Str::limit((string) $data['screen']['title'], 190, '') : null, 'status' => 'pendiente',
            ]);
            if (! empty($data['conversation'])) {
                $text = collect($data['conversation'])->map(fn ($m) => ($m['role'] === 'assistant' ? 'Ayuda' : 'Persona').': '.$m['content'])->implode("\n\n");
                HelpQueryMessage::create(['query_id' => $query->id, 'user_id' => null, 'kind' => 'ayuda', 'body' => Str::limit(ResultParser::redactText($text), 12000)]);
            }
            HelpQueryMessage::create(['query_id' => $query->id, 'user_id' => $user->id, 'kind' => 'pregunta', 'body' => ResultParser::redactText($data['question'])]);

            return $query;
        });
        $this->notifier->send($this->responderIds(), 'help_query', "Consulta nueva de {$user->name}: «".Str::limit($query->subject, 80).'»', "/consultas/{$query->id}", $project, true, "consulta:{$query->id}:nueva");
        $this->audit->record('help.query', 'Envió una consulta a los responsables', $query);

        return response()->json(['data' => $this->row($query->fresh(['user', 'project'])), 'message' => 'Consulta enviada: te avisamos por la campana y por correo cuando respondan.'], 201);
    }

    public function show(Request $request, int $query): JsonResponse
    {
        $row = $this->find($request->user(), $query);

        return response()->json(['data' => $this->row($row) + [
            'messages' => $row->messages()->with('user:id,name')->get()->map(fn (HelpQueryMessage $m) => ['id' => $m->id, 'kind' => $m->kind, 'body' => $m->body, 'by' => $m->user?->name, 'at' => $m->created_at?->toIso8601String()])->values(),
            'can' => ['answer' => $this->isResponder($request->user()), 'ask' => $row->user_id === $request->user()->id],
        ]]);
    }

    /** Quien preguntó repregunta (vuelve a pendiente); un responsable responde (avisa por campana y correo). */
    public function reply(Request $request, int $query): JsonResponse
    {
        $user = $request->user();
        $row = $this->find($user, $query);
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:6000'], 'missing_help' => ['nullable', 'boolean']]);
        $responder = $this->isResponder($user) && $row->user_id !== $user->id;
        if (! $responder && $row->user_id !== $user->id) {
            abort(404);
        }
        HelpQueryMessage::create(['query_id' => $row->id, 'user_id' => $user->id, 'kind' => $responder ? 'respuesta' : 'pregunta', 'body' => ResultParser::redactText($data['body'])]);
        if ($responder) {
            $row->forceFill(['status' => 'respondida', 'answered_by' => $user->id, 'answered_at' => now(), 'closed_at' => null, 'missing_help' => $row->missing_help || (bool) ($data['missing_help'] ?? false)])->save();
            $this->notifier->send([$row->user_id], 'help_query', 'Respondieron tu consulta: «'.Str::limit($row->subject, 80).'»', "/consultas/{$row->id}", $row->project, true, "consulta:{$row->id}:respuesta:".$row->messages()->count());
            $this->audit->record('help.answer', 'Respondió una consulta'.($row->missing_help ? ' (falta en la ayuda)' : ''), $row);

            return response()->json(['message' => 'Respuesta enviada: avisamos a quien preguntó.']);
        }
        $row->forceFill(['status' => 'pendiente', 'closed_at' => null])->save();
        $this->notifier->send($this->responderIds(), 'help_query', "{$user->name} repreguntó: «".Str::limit($row->subject, 80).'»', "/consultas/{$row->id}", $row->project, true, "consulta:{$row->id}:repregunta:".$row->messages()->count());

        return response()->json(['message' => 'Mensaje enviado a los responsables.']);
    }

    public function close(Request $request, int $query): JsonResponse
    {
        $row = $this->find($request->user(), $query);
        $row->forceFill(['status' => 'cerrada', 'closed_at' => now()])->save();

        return response()->json(['message' => 'Consulta cerrada.']);
    }

    /** «Falta en la ayuda»: la pregunta y la respuesta, como borrador de un artículo por escribir. */
    public function missing(Request $request): JsonResponse
    {
        if (! $this->isResponder($request->user())) {
            return response()->json(['message' => 'La lista de artículos por escribir es de los responsables de consultas.'], 403);
        }
        $rows = HelpQuery::with(['messages' => fn ($q) => $q->whereIn('kind', ['pregunta', 'respuesta'])])->where('missing_help', true)->orderByDesc('answered_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (HelpQuery $h) => [
            'id' => $h->id, 'subject' => $h->subject, 'screen' => $h->screen_title, 'at' => $h->answered_at?->toIso8601String(),
            'question' => optional($h->messages->firstWhere('kind', 'pregunta'))->body, 'draft' => optional($h->messages->where('kind', 'respuesta')->last())->body,
        ])->values()]);
    }

    /** Configuración › General: quiénes responden (vacío = los administradores). */
    public function responders(): JsonResponse
    {
        $ids = (array) ($this->settings->get('help')['responders'] ?? []);

        return response()->json(['data' => [
            'responders' => array_values(array_map('intval', $ids)),
            'members' => User::withoutPlatformAdmins()->whereIn('id', Membership::where('status', 'activa')->select('user_id'))->orderBy('name')->get(['id', 'name', 'email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values(),
        ]]);
    }

    public function updateResponders(Request $request): JsonResponse
    {
        $data = $request->validate(['responders' => ['present', 'array', 'max:20'], 'responders.*' => ['integer']]);
        $ids = array_values(array_unique(array_map('intval', $data['responders'])));
        $valid = User::withoutPlatformAdmins()->whereIn('id', Membership::where('status', 'activa')->select('user_id'))->whereIn('id', $ids ?: [0])->count();
        if ($valid !== count($ids)) {
            return response()->json(['message' => 'Alguna persona elegida no es de la organización.', 'errors' => ['responders' => ['Revisa las personas.']]], 422);
        }
        $this->settings->put('help', ['responders' => $ids], 'Cambió quiénes responden las consultas');

        return response()->json(['message' => $ids === [] ? 'Responden los administradores de la organización.' : 'Responsables de consultas guardados.']);
    }

    /** @return list<int> responsables elegidos o, si no hay, los administradores activos */
    private function responderIds(): array
    {
        $ids = array_map('intval', (array) ($this->settings->get('help')['responders'] ?? []));
        $active = Membership::where('status', 'activa')->pluck('user_id')->all();
        $ids = array_values(array_intersect($ids, $active));
        if ($ids !== []) {
            return $ids;
        }

        return Membership::where('status', 'activa')->whereHas('role', fn ($r) => $r->where('key', 'admin'))->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function isResponder(User $user): bool
    {
        return in_array($user->id, $this->responderIds(), true);
    }

    private function find(User $user, int $id): HelpQuery
    {
        $row = HelpQuery::with('user:id,name', 'project:id,key')->find($id);
        if (! $row || ($row->user_id !== $user->id && ! $this->isResponder($user))) {
            abort(404);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function row(HelpQuery $h): array
    {
        return [
            'id' => $h->id, 'subject' => $h->subject, 'status' => $h->status, 'status_label' => HelpQuery::STATUSES[$h->status] ?? $h->status,
            'missing_help' => $h->missing_help, 'by' => $h->user?->name, 'project' => $h->project?->key, 'screen' => $h->screen_title, 'screen_path' => $h->screen_path,
            'created_at' => $h->created_at?->toIso8601String(), 'answered_at' => $h->answered_at?->toIso8601String(),
            'waiting_hours' => $h->status === 'pendiente' ? (int) $h->updated_at?->diffInHours(now()) : null,
        ];
    }
}
