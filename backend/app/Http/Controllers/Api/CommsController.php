<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\DeliverySettings;
use App\Support\Mail\Templates;
use App\Support\Organizations\OrgSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Configuración · Recordatorios y Plantillas de correo (S7b-3, S7b-4). Solo «Administrar la organización».
 * Los recordatorios son los valores de fábrica de la organización; cada persona apaga los suyos en sus avisos.
 */
class CommsController extends Controller
{
    public function __construct(private readonly OrgSettings $settings, private readonly AuditLogger $audit) {}

    public function reminders(): JsonResponse
    {
        $delivery = $this->settings->get('delivery');

        return response()->json(['data' => $this->settings->get('reminders') + ['delivery_days' => $delivery['warn_days']]]);
    }

    public function updateReminders(Request $request): JsonResponse
    {
        $data = $request->validate([
            'summary' => ['required', Rule::in(['diario', 'semanal', 'off'])],
            'due_days' => ['required', 'integer', Rule::in([0, 1, 2])],
            'sla_days' => ['required', 'integer', Rule::in([1, 2, 3])],
            'delivery_days' => ['required', 'integer', Rule::in([3, 5])],
        ]);
        $this->settings->put('reminders', collect($data)->only(['summary', 'due_days', 'sla_days'])->all(), 'Cambió los recordatorios');
        $this->settings->put('delivery', ['warn_days' => $data['delivery_days']], 'Cambió el aviso de entregas');
        DeliverySettings::forget();

        return response()->json(['message' => 'Recordatorios guardados.']);
    }

    public function templates(): JsonResponse
    {
        $own = EmailTemplate::all()->keyBy('key');

        return response()->json(['data' => collect(Templates::DEFAULTS)->map(fn ($t, $key) => [
            'key' => $key,
            'name' => $t[0],
            'subject' => $own[$key]->subject ?? $t[1],
            'body' => $own[$key]->body ?? $t[2],
            'variables' => $t[3],
            'security' => $t[4],
            'custom' => isset($own[$key]),
        ])->values()]);
    }

    public function updateTemplate(Request $request, string $key): JsonResponse
    {
        abort_unless(isset(Templates::DEFAULTS[$key]), 404);
        $data = $request->validate(['subject' => ['required', 'string', 'min:3', 'max:200'], 'body' => ['required', 'string', 'min:5', 'max:4000']]);
        if (preg_match('/<[a-z!\/][^>]*>/i', $data['subject'].$data['body']) === 1) {
            return response()->json(['message' => 'Las plantillas son texto simple: no se aceptan etiquetas HTML.', 'errors' => ['body' => ['Sin HTML.']]], 422);
        }
        $unknown = array_diff(array_unique(preg_match_all('/\{([a-z_]+)\}/', $data['subject'].$data['body'], $m) ? $m[1] : []), Templates::DEFAULTS[$key][3]);
        if ($unknown) {
            return response()->json(['message' => 'Variables desconocidas: {'.implode('}, {', $unknown).'}.', 'errors' => ['body' => ['Usa solo las variables de la lista.']]], 422);
        }
        $tpl = EmailTemplate::firstOrNew(['key' => $key]);
        $before = $tpl->exists ? $tpl->only(['subject', 'body']) : null;
        $tpl->fill($data + ['updated_by' => $request->user()->id])->save();
        $this->audit->record('settings.template', 'Cambió la plantilla de correo «'.Templates::DEFAULTS[$key][0].'»', $tpl, $before, $tpl->only(['subject', 'body']));

        return response()->json(['message' => 'Plantilla guardada.']);
    }

    public function resetTemplate(string $key): JsonResponse
    {
        abort_unless(isset(Templates::DEFAULTS[$key]), 404);
        EmailTemplate::where('key', $key)->delete();
        $this->audit->record('settings.template', 'Restableció la plantilla de correo «'.Templates::DEFAULTS[$key][0].'»');

        return response()->json(['message' => 'Plantilla restablecida al texto de fábrica.']);
    }

    /** Vista previa con datos de ejemplo (no envía nada). */
    public function previewTemplate(Request $request, string $key): JsonResponse
    {
        abort_unless(isset(Templates::DEFAULTS[$key]), 404);
        $data = $request->validate(['subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:4000']]);
        $vars = ['nombre' => 'Luis Paredes', 'organizacion' => 'GSC', 'invita' => 'Carla Mendoza', 'rol' => 'Usuario', 'enlace' => 'https://…/enlace', 'codigo' => '482913', 'clave' => 'PCL-87', 'titulo' => 'Parametrizar búsqueda de pagos', 'lista' => '• PCL-87 vence mañana', 'proyecto' => 'Portal de Pagos PCL', 'version' => '2.4'];
        $fill = fn (string $t) => preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => $vars[$m[1]] ?? $m[0], strip_tags($t));

        return response()->json(['data' => ['subject' => $fill($data['subject']), 'lines' => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $fill($data['body']))), 'strlen')), 'security' => Templates::DEFAULTS[$key][4]]]);
    }
}
