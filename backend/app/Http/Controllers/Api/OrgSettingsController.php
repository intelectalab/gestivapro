<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryGateProfile;
use App\Models\Organization;
use App\Models\OrgSetting;
use App\Models\ProjectDeliverySetting;
use App\Support\Audit\AuditLogger;
use App\Support\Delivery\DeliveryGate;
use App\Support\Delivery\DeliverySettings;
use App\Support\Mail\OrgMailer;
use App\Support\Network\PublicAddress;
use App\Support\Ops\PlatformMode;
use App\Support\Organizations\Appearance;
use App\Support\Organizations\BrandColor;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Configuración de la organización: general, apariencia (logo, colores, ingreso, pie), etiquetas,
 * módulos, seguridad de acceso y correo. Cada cambio queda en la bitácora.
 */
class OrgSettingsController extends Controller
{
    /** Nombres de menús y roles que una organización puede cambiar. */
    public const LABEL_KEYS = [
        'menu.dashboard' => 'Dashboard', 'menu.mi_trabajo' => 'Mi trabajo', 'menu.proyectos' => 'Proyectos', 'menu.hoja_de_ruta' => 'Hoja de ruta',
        'menu.objetivos' => 'Objetivos', 'menu.portafolios' => 'Portafolios', 'menu.ciclo_de_vida' => 'Ciclo de vida', 'menu.equipos' => 'Equipos',
        'menu.carga' => 'Carga de trabajo', 'menu.reportes' => 'Reportes', 'menu.tiempo' => 'Tiempo', 'menu.filtros' => 'Filtros',
        'menu.notificaciones' => 'Notificaciones', 'menu.entregas' => 'Entregas', 'menu.auditorias' => 'Auditorías', 'menu.configuracion' => 'Configuración',
        'menu.plan' => 'Plan y pagos', 'menu.ayuda' => 'Ayuda', 'menu.papelera' => 'Papelera',
        'proyecto.singular' => 'Proyecto', 'proyecto.plural' => 'Proyectos', 'incidencia.singular' => 'Incidencia', 'incidencia.plural' => 'Incidencias',
    ];

    private const IMAGE_KINDS = ['logo', 'favicon', 'fondo'];

    public function __construct(private readonly OrgSettings $settings, private readonly OrgContext $context, private readonly AuditLogger $audit) {}

    public function show(Appearance $appearance): JsonResponse
    {
        $org = Organization::findOrFail($this->context->orgId());
        $mail = $this->settings->get('mail');
        $mail['has_password'] = ! empty($mail['password_encrypted']);
        unset($mail['password_encrypted']);

        return response()->json(['data' => [
            'organization' => ['name' => $org->name, 'ruc' => $org->ruc, 'kind' => $org->kind, 'slug' => $org->slug],
            'general' => $this->settings->get('general'),
            'appearance' => $appearance->current(),
            'labels' => ['values' => (object) $this->settings->get('labels'), 'keys' => self::LABEL_KEYS],
            'modules' => ['values' => $this->settings->get('modules'), 'names' => OrgSettings::MODULES],
            'access' => $this->settings->get('access'),
            'mail' => $mail,
            'delivery' => $this->settings->get('delivery') + ['letter_default' => ! PlatformMode::isInternal()],
            'audits' => $this->settings->get('audits'),
        ]]);
    }

    public function updateGeneral(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'ruc' => ['nullable', 'digits:11'],
            'app_name' => ['required', 'string', 'max:60'],
            'public_url' => ['nullable', 'url:https,http', 'max:255'],
            'timezone' => ['required', 'timezone:all'],
        ]);

        $org = Organization::findOrFail($this->context->orgId());
        $before = ['nombre' => $org->name, 'ruc' => $org->ruc];
        $org->update(['name' => $data['name'], 'ruc' => $data['ruc'] ?? null]);
        if ($before !== ['nombre' => $org->name, 'ruc' => $org->ruc]) {
            $this->audit->record('org.update', 'Cambió los datos de la organización', $org, $before, ['nombre' => $org->name, 'ruc' => $org->ruc]);
        }
        $this->settings->put('general', ['app_name' => $data['app_name'], 'public_url' => $data['public_url'] ?? null, 'timezone' => $data['timezone']], 'Cambió la configuración general');

        return response()->json(['message' => 'Guardado.']);
    }

    public function updateAppearance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:60'],
            'primary' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme' => ['required', Rule::in(['claro', 'oscuro', 'auto'])],
            'login_title' => ['required', 'string', 'max:80'],
            'login_text' => ['nullable', 'string', 'max:300'],
            'footer' => ['nullable', 'string', 'max:300'],
        ], ['primary.regex' => 'El color debe tener el formato #RRGGBB.', 'accent.regex' => 'El color debe tener el formato #RRGGBB.']);

        $stored = OrgSetting::where('key', 'appearance')->value('value') ?? [];
        $this->putAppearance(array_merge($stored, $data), 'Cambió la apariencia');
        $adjusted = BrandColor::readable($data['primary']) !== strtoupper($data['primary']);

        return response()->json(['message' => $adjusted ? 'Guardado. El color principal se oscureció un poco para que el texto blanco se lea bien.' : 'Guardado.']);
    }

    /** Logo, favicon o fondo del ingreso: PNG, JPG o WEBP (1 MB; el fondo hasta 2 MB y 3000 px). Se guarda fuera de la carpeta pública (punto S10). */
    public function uploadImage(Request $request, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, self::IMAGE_KINDS, true), 404);
        [$kb, $px] = $kind === 'fondo' ? [2048, 3000] : [1024, 2000];
        $request->validate(['file' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', "max:{$kb}", "dimensions:max_width={$px},max_height={$px}"]], [
            'file.mimes' => 'La imagen debe ser PNG, JPG o WEBP.', 'file.max' => 'La imagen no debe pesar más de '.intdiv($kb, 1024).' MB.', 'file.dimensions' => "La imagen no debe medir más de {$px} × {$px} píxeles.",
        ]);

        $file = $request->file('file');
        $path = $file->storeAs('organizations/'.$this->context->orgId(), $kind.'-'.now()->format('YmdHis').'.'.$file->extension(), 'local');
        $stored = OrgSetting::where('key', 'appearance')->value('value') ?? [];
        $old = $stored[$kind.'_path'] ?? null;
        $this->putAppearance(array_merge($stored, [$kind.'_path' => $path]), match ($kind) {
            'logo' => 'Cambió el logo', 'favicon' => 'Cambió el favicon', default => 'Cambió el fondo del ingreso'
        });
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return response()->json(['message' => 'Imagen guardada.']);
    }

    public function deleteImage(string $kind): JsonResponse
    {
        abort_unless(in_array($kind, self::IMAGE_KINDS, true), 404);
        $stored = OrgSetting::where('key', 'appearance')->value('value') ?? [];
        if (! empty($stored[$kind.'_path'])) {
            Storage::disk('local')->delete($stored[$kind.'_path']);
            unset($stored[$kind.'_path']);
            $this->putAppearance($stored, match ($kind) {
                'logo' => 'Quitó el logo', 'favicon' => 'Quitó el favicon', default => 'Quitó el fondo del ingreso'
            });
        }

        return response()->json(['message' => 'Imagen quitada.']);
    }

    /** Imagen pública de la marca (se ve antes de ingresar). */
    public function image(string $orgId, string $kind): Response
    {
        abort_unless(in_array($kind, self::IMAGE_KINDS, true) && preg_match('/^[0-9a-f-]{36}$/', $orgId) === 1, 404);
        $path = $this->context->runForOrg($orgId, fn () => (OrgSetting::where('key', 'appearance')->value('value') ?? [])[$kind.'_path'] ?? null);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=86400', 'Content-Security-Policy' => "default-src 'none'"]);
    }

    public function updateLabels(Request $request): JsonResponse
    {
        $data = $request->validate(['labels' => ['present', 'array'], 'labels.*' => ['nullable', 'string', 'max:40']]);
        $labels = array_filter(array_intersect_key($data['labels'], self::LABEL_KEYS), fn ($v) => is_string($v) && trim($v) !== '');
        $this->settings->put('labels', array_map('trim', $labels), 'Cambió las etiquetas');

        return response()->json(['message' => 'Etiquetas guardadas.']);
    }

    public function updateModules(Request $request): JsonResponse
    {
        $data = $request->validate(['modules' => ['required', 'array'], 'modules.*' => ['boolean']]);
        $unknown = array_diff(array_keys($data['modules']), array_keys(OrgSettings::MODULES));
        if ($unknown) {
            return response()->json(['message' => 'Módulo desconocido: '.implode(', ', $unknown).'.'], 422);
        }
        $this->settings->put('modules', array_map('boolval', $data['modules']), 'Cambió los módulos');

        return response()->json(['message' => 'Módulos guardados. Al apagar un módulo sus datos se conservan.']);
    }

    public function updateAccess(Request $request): JsonResponse
    {
        $data = $request->validate([
            'min_length' => ['required', 'integer', 'min:12', 'max:64'],
            'expire_days' => ['required', 'integer', 'min:0', 'max:365'],
            'max_attempts' => ['required', 'integer', 'min:3', 'max:10'],
            'lock_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'email_code' => ['required', Rule::in(['off', 'always', 'on_failure'])],
            'mfa' => ['required', Rule::in(['optional', 'admins', 'all'])],
        ]);
        $this->settings->put('access', $data, 'Cambió la seguridad de acceso');

        return response()->json(['message' => 'Seguridad de acceso guardada.']);
    }

    /** S28 (ENT-02): controles obligatorios por nivel de riesgo (los de fábrica, con los cambios de la organización). */
    public function deliveryProfiles(): JsonResponse
    {
        $levels = array_keys(ProjectDeliverySetting::LEVELS);

        return response()->json(['data' => [
            'levels' => ProjectDeliverySetting::LEVELS,
            'controls' => collect(DeliveryGate::CONTROLS)->map(fn ($c, $key) => ['control' => $key, 'label' => $c[0], 'automatic' => $c[1], 'factory' => $c[2]])->values(),
            'required' => collect($levels)->mapWithKeys(fn ($l) => [$l => DeliveryGate::required($l)]),
        ]]);
    }

    public function updateDeliveryProfiles(Request $request): JsonResponse
    {
        $controls = array_keys(DeliveryGate::CONTROLS);
        $data = $request->validate(['required' => ['required', 'array'], 'required.*' => ['array'], 'required.*.*' => ['string', Rule::in($controls)]]);
        $before = collect(array_keys(ProjectDeliverySetting::LEVELS))->mapWithKeys(fn ($l) => [$l => DeliveryGate::required($l)])->all();
        foreach (array_keys(ProjectDeliverySetting::LEVELS) as $level) {
            $wanted = (array) ($data['required'][$level] ?? []);
            foreach ($controls as $control) {
                $row = DeliveryGateProfile::firstOrNew(['risk_level' => $level, 'control' => $control]);
                $row->required = in_array($control, $wanted, true);
                $row->org_id = $this->context->orgId();
                $row->save();
            }
        }
        app(AuditLogger::class)->record('settings.delivery_profiles', 'Cambió los controles obligatorios de entrega por nivel de riesgo', null, $before, $data['required']);

        return response()->json(['message' => 'Controles por nivel guardados. Se aplican en la próxima evaluación de cada expediente.']);
    }

    /** S5 · «Seguridad y entrega»: plazos, prioridad, bloqueo y avisos. Se aplica a los hallazgos nuevos. */
    public function updateDelivery(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sla_critica' => ['required', 'integer', 'min:1', 'max:90'],
            'sla_alta' => ['required', 'integer', 'min:1', 'max:180'],
            'sla_media' => ['required', 'integer', 'min:1', 'max:365'],
            'sla_baja' => ['required', 'integer', 'min:1', 'max:730'],
            'cvss_critical' => ['required', 'numeric', 'min:4', 'max:10'],
            'cvss_high' => ['required', 'numeric', 'min:1', 'max:10', 'lte:cvss_critical'],
            'epss_high' => ['required', 'numeric', 'min:1', 'max:100'],
            'block_from' => ['required', Rule::in(['critica', 'alta', 'media'])],
            'warn_days' => ['required', 'integer', 'min:1', 'max:30'],
            'scan_timeout' => ['required', Rule::in([15, 30, 60])],
            'snippet_days' => ['sometimes', 'integer', 'min:90', 'max:1825'],
            'require_threat_model' => ['sometimes', 'boolean'],
            'require_letter' => ['sometimes', 'nullable', 'boolean'],
        ], ['cvss_high.lte' => 'El CVSS de «alta» no puede ser mayor que el de «crítica».']);
        if (! ($data['sla_critica'] <= $data['sla_alta'] && $data['sla_alta'] <= $data['sla_media'] && $data['sla_media'] <= $data['sla_baja'])) {
            return response()->json(['message' => 'Los plazos deben ir de menor a mayor: crítica ≤ alta ≤ media ≤ baja.', 'errors' => ['sla_critica' => ['Los plazos deben ir de menor a mayor.']]], 422);
        }
        $data['cvss_critical'] = (float) $data['cvss_critical'];
        $data['cvss_high'] = (float) $data['cvss_high'];
        $data['scan_timeout'] = (int) $data['scan_timeout'];
        $data['snippet_days'] = (int) ($data['snippet_days'] ?? $this->settings->get('delivery')['snippet_days'] ?? 365);
        $data['require_threat_model'] = (bool) ($data['require_threat_model'] ?? $this->settings->get('delivery')['require_threat_model']);
        // D-CARTA-2: si no se manda, queda lo que estaba (null = según el modo de la plataforma).
        $data['require_letter'] = array_key_exists('require_letter', $data) ? ($data['require_letter'] === null ? null : (bool) $data['require_letter']) : $this->settings->get('delivery')['require_letter'];
        $this->settings->put('delivery', $data, 'Cambió la seguridad y entrega');
        DeliverySettings::forget($this->context->orgId());

        return response()->json(['message' => 'Guardado. Los plazos nuevos se aplican a los hallazgos que aparezcan desde ahora.']);
    }

    /** S11-3, S11-4 · Dictamen de las auditorías y vigencia del informe. Se aplica a los informes que se emitan desde ahora. */
    public function updateAudits(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pass' => ['required', 'integer', 'min:50', 'max:100'],
            'observe' => ['required', 'integer', 'min:1', 'max:99', 'lt:pass'],
            'validity_months' => ['required', 'integer', 'min:1', 'max:36'],
        ], ['observe.lt' => '«Con observaciones» debe empezar por debajo de «Aprobado».']);
        $this->settings->put('audits', array_map('intval', $data), 'Cambió el dictamen y la vigencia de las auditorías');

        return response()->json(['message' => 'Guardado. Se aplica a los informes que se emitan desde ahora.']);
    }

    public function updateMail(Request $request): JsonResponse
    {
        $data = $this->validateMail($request);
        $this->settings->put('mail', $data, 'Cambió la configuración de correo');

        return response()->json(['message' => 'Correo guardado.']);
    }

    public function testMail(Request $request, OrgMailer $mailer): JsonResponse
    {
        $data = $this->validateMail($request);

        try {
            $mailer->sendTest($request->user()->email, $data);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudo enviar. Revisa el servidor, el puerto, el cifrado y el usuario.'], 422);
        }

        return response()->json(['message' => 'Enviamos un correo de prueba a '.$request->user()->email.'.']);
    }

    /** @return array<string, mixed> */
    private function validateMail(Request $request): array
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['platform', 'smtp', 'log'])],
            'host' => ['required_if:mode,smtp', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => ['required_if:mode,smtp', 'nullable', 'integer', Rule::in([25, 465, 587, 2525])],
            'encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['nullable', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ], ['port.in' => 'El puerto debe ser 25, 465, 587 o 2525.', 'host.regex' => 'El servidor solo puede tener letras, números, puntos y guiones.']);

        // Un cliente SaaS no puede apuntar el SMTP a la red interna del servidor (evita usarlo para sondear la red).
        $kind = Organization::find($this->context->orgId())?->kind;
        if ($data['mode'] === 'smtp' && $kind === 'saas' && ! app()->environment('local', 'testing') && ! PublicAddress::isPublicHost($data['host'])) {
            abort(response()->json(['message' => 'El servidor de correo debe ser una dirección pública de internet.', 'errors' => ['host' => ['El servidor de correo debe ser una dirección pública de internet.']]], 422));
        }

        $current = $this->settings->get('mail');
        // Sin contraseña nueva se conserva la guardada; nunca se devuelve al navegador.
        $data['password_encrypted'] = ! empty($data['password']) ? Crypt::encryptString($data['password']) : $current['password_encrypted'];
        unset($data['password']);

        return $data;
    }

    private function putAppearance(array $value, string $summary): void
    {
        $before = OrgSetting::where('key', 'appearance')->value('value') ?? [];
        $setting = OrgSetting::firstOrNew(['key' => 'appearance']);
        $setting->value = $value;
        $setting->updated_by = auth()->id();
        $setting->save();
        $this->audit->record('settings.appearance', $summary, null, $before, $value);
    }
}
