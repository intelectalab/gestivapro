<?php

namespace App\Support\Collab;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Issue;
use App\Models\User;
use App\Support\Files\FileStore;
use App\Support\Notify\Notifier;
use App\Support\Projects\IssueService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Formularios (S7a-3): cada envío crea una incidencia del tipo elegido y avisa al Líder.
 * Contra el spam (sin CAPTCHA de terceros): límite por IP (en la ruta), un campo trampa que solo
 * llenan los robots y un tiempo mínimo de llenado firmado por el servidor.
 */
class Forms
{
    public const TYPES = ['texto' => 'Texto corto', 'texto_largo' => 'Texto largo', 'lista' => 'Lista', 'correo' => 'Correo', 'numero' => 'Número', 'fecha' => 'Fecha', 'archivo' => 'Archivo (imagen o PDF)'];

    public const MIN_SECONDS = 3;

    public const MAX_AGE = 7200;

    public const TRAP = 'sitio_web';

    public function __construct(private readonly Notifier $notifier, private readonly FileStore $files) {}

    public static function newToken(): string
    {
        return Str::random(40);
    }

    /** Marca de tiempo firmada que el navegador devuelve al enviar (para el tiempo mínimo). */
    public static function stamp(Form $form): string
    {
        $t = (string) now()->timestamp;

        return $t.'.'.hash_hmac('sha256', $form->token.'|'.$t, (string) config('app.signing_key'));
    }

    /** @return array<string, mixed> campos para mostrar (sin datos internos) */
    public static function publicView(Form $form): array
    {
        return ['name' => $form->name, 'intro' => $form->intro, 'project' => $form->project?->name, 'access' => $form->access, 'fields' => $form->fields, 'stamp' => self::stamp($form), 'trap' => self::TRAP];
    }

    /** Envío: valida contra la definición del formulario y crea la incidencia. */
    public function submit(Form $form, Request $request, ?User $user): Issue
    {
        if (! $form->active) {
            throw new RuntimeException('Este formulario no está recibiendo respuestas.');
        }
        $this->checkSpam($form, $request);

        $rules = [];
        $messages = [];
        foreach ($form->fields as $f) {
            $key = 'campos.'.$f['key'];
            $base = [$f['required'] ? 'required' : 'nullable'];
            $rules[$key] = match ($f['type']) {
                'texto' => [...$base, 'string', 'max:300'],
                'texto_largo' => [...$base, 'string', 'max:5000'],
                'lista' => [...$base, 'string', 'in:'.implode(',', array_map(fn ($o) => str_replace(',', '', $o), $f['options'] ?? []))],
                'correo' => [...$base, 'email:rfc', 'max:150'],
                'numero' => [...$base, 'numeric'],
                'fecha' => [...$base, 'date_format:Y-m-d'],
                'archivo' => [...$base, 'file', 'max:10240'],
            };
            $messages["{$key}.required"] = "Falta «{$f['label']}».";
            $messages["{$key}.max"] = $f['type'] === 'archivo' ? 'El archivo pasa de 10 MB.' : "«{$f['label']}» es demasiado largo.";
            $messages["{$key}.email"] = "«{$f['label']}» no es un correo válido.";
        }
        $data = $request->validate($rules, $messages)['campos'] ?? [];

        $project = $form->project;
        $actor = $user ?? User::find($form->created_by) ?? User::find($project->lead_id);
        if (! $actor) {
            throw new RuntimeException('El formulario no tiene responsable. Avísale al líder del proyecto.');
        }

        return DB::transaction(function () use ($form, $project, $data, $actor, $user, $request) {
            $lines = [];
            $title = null;
            foreach ($form->fields as $f) {
                if ($f['type'] === 'archivo') {
                    continue;
                }
                $value = $data[$f['key']] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                $title ??= in_array($f['type'], ['texto', 'texto_largo'], true) ? Str::limit(preg_replace('/\s+/', ' ', (string) $value), 120, '…') : null;
                $lines[] = "**{$f['label']}:** ".str_replace(["\r", "\n"], [' ', ' '], (string) $value);
            }
            $origin = $user ? "Enviado por {$user->name} desde el formulario «{$form->name}»." : "Enviado desde el formulario público «{$form->name}».";
            $issue = app(IssueService::class)->create($project, [
                'type_id' => $form->type_id,
                'title' => $form->name.': '.($title ?? 'nuevo envío'),
                'description' => $origin."\n\n".implode("\n\n", $lines),
            ], $actor);

            foreach ($form->fields as $f) {
                if ($f['type'] === 'archivo' && $request->hasFile('campos.'.$f['key'])) {
                    $this->files->store($project, $request->file('campos.'.$f['key']), ['category' => 'evidencia', 'issue_id' => $issue->id, 'source' => 'formulario'], $user, ['imagen', 'pdf'], 10 * 1024 * 1024);
                }
            }

            FormSubmission::create(['form_id' => $form->id, 'issue_id' => $issue->id, 'user_id' => $user?->id, 'ip_hash' => $user ? null : hash('sha256', $request->ip().'|'.config('app.signing_key'))]);
            $form->increment('submissions');
            $this->notifier->send($this->notifier->projectLeads($project), 'form_submission', "Nuevo envío de «{$form->name}»: {$issue->key()}", "/proyectos/{$project->key}/incidencias/{$issue->number}", $project, false, "form:{$form->id}:{$issue->id}");

            return $issue;
        });
    }

    private function checkSpam(Form $form, Request $request): void
    {
        if (filled($request->input(self::TRAP))) {
            throw ValidationException::withMessages(['form' => 'No se pudo enviar.']); // robot: no se explica más
        }
        [$t, $sig] = array_pad(explode('.', (string) $request->input('stamp'), 2), 2, '');
        $valid = ctype_digit($t) && hash_equals(hash_hmac('sha256', $form->token.'|'.$t, (string) config('app.signing_key')), $sig);
        $age = now()->timestamp - (int) $t;
        if (! $valid || $age > self::MAX_AGE) {
            throw ValidationException::withMessages(['form' => 'El formulario venció. Recarga la página y vuelve a enviarlo.']);
        }
        if ($age < self::MIN_SECONDS) {
            throw ValidationException::withMessages(['form' => 'Espera unos segundos y vuelve a enviarlo.']);
        }
    }
}
