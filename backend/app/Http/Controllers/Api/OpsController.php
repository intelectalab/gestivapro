<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\ErrorEvent;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\MfaService;
use App\Support\Ops\Backups;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use App\Support\Ops\KeyRotation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Plataforma › Copias de seguridad (S5 · F3 y F4), solo superadministrador: copias, salud y errores.
 * La descarga pide el código del segundo factor y queda en la bitácora. Restaurar es solo por consola.
 * /api/salud es pública y responde solo si todo está bien, sin detalles (para un monitor externo).
 */
class OpsController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function status(Health $health): JsonResponse
    {
        $ok = collect($health->checks())->every(fn ($c) => $c['ok']);

        return response()->json(['ok' => $ok], $ok ? 200 : 503);
    }

    public function health(Health $health): JsonResponse
    {
        $stored = $health->stored();

        return response()->json(['data' => [
            'checks' => $health->checks(),
            'last_run_at' => $stored['checked_at'] ?? null,
            'down_since' => ($stored['ok'] ?? true) ? null : ($stored['since'] ?? null),
        ]]);
    }

    public function index(Health $health): JsonResponse
    {
        $backups = Backup::with('creator:id,name')->orderByDesc('created_at')->orderByDesc('id')->limit(60)->get();
        $errors = ErrorEvent::orderByDesc('last_at')->limit(30)->get();

        return response()->json(['data' => [
            'backups' => $backups->map(fn (Backup $b) => [
                'id' => $b->id,
                'created_at' => $b->created_at->toIso8601String(),
                'bytes' => $b->bytes,
                'origin' => $b->origin,
                'weekly' => $b->weekly,
                'note' => $b->note,
                'status' => $b->status,
                'error' => $b->error,
                'by' => $b->creator?->name,
                'restore' => $b->restore_tested_at ? ['at' => $b->restore_tested_at->toIso8601String(), 'ok' => $b->restore_ok, 'detail' => $b->restore_detail] : null,
            ])->values(),
            'health' => $health->checks(),
            'errors' => $errors->map(fn (ErrorEvent $e) => $e->only(['id', 'class', 'message', 'file', 'line', 'count']) + ['reference' => ErrorLog::code($e->hash), 'first_at' => $e->first_at->toIso8601String(), 'last_at' => $e->last_at->toIso8601String()])->values(),
            'keep' => config('backup.keep'),
            // S26 (TEC-09): estado de la clave de cifrado.
            'key' => [
                'signing_separate' => KeyRotation::signingKeyIsSeparate(),
                'rotated_at' => json_decode((string) DB::table('platform_settings')->where('key', 'key_rotation')->value('value'), true)['at'] ?? null,
                'values' => app(KeyRotation::class)->status(),
                'previous_keys' => count((array) config('app.previous_keys')),
            ],
            // S26 (TEC-10): última revisión de la bitácora encadenada.
            'audit_chain' => json_decode((string) DB::table('platform_settings')->where('key', 'audit_chain')->value('value'), true),
        ]]);
    }

    public function store(Request $request, Backups $backups): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $backup = $backups->create('manual', $request->user()->id, $data['note'] ?? null);
        $this->audit->record('platform.backup', $backup->status === 'ok' ? 'Creó una copia de seguridad manual' : 'Intentó crear una copia de seguridad manual (falló)', $backup);

        return $backup->status === 'ok'
            ? response()->json(['message' => 'Copia creada ('.round($backup->bytes / 1048576, 1).' MB).'], 201)
            : response()->json(['message' => 'La copia falló: '.$backup->error], 500);
    }

    public function download(Request $request, int $backup, Backups $backups, MfaService $mfa): BinaryFileResponse|JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => 'Escribe el código de tu app autenticadora.']);
        $model = Backup::where('status', 'ok')->findOrFail($backup);
        $user = $request->user();

        if (! $mfa->verifyLogin($user, $data['code'])) {
            $this->audit->record('platform.backup_download_failed', 'Código de segundo factor incorrecto al descargar una copia', $model);

            return response()->json(['message' => 'El código no es correcto o ya se usó.', 'errors' => ['code' => ['El código no es correcto o ya se usó.']]], 422);
        }
        $path = $backups->path($model);
        if (! is_file($path)) {
            return response()->json(['message' => 'El archivo de esa copia ya no está en el servidor.'], 404);
        }
        $this->audit->record('platform.backup_download', 'Descargó la copia de seguridad del '.$model->created_at->format('d/m/Y H:i'), $model, null, ['sha256' => $model->sha256]);

        return response()->download($path, 'gestivapro-'.$model->created_at->format('Ymd-His').'.tfabak', ['Content-Type' => 'application/octet-stream']);
    }
}
