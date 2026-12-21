<?php

namespace App\Support\Mail;

use App\Jobs\SendAccessMail;
use App\Support\Ops\Incidents;
use App\Support\Tenancy\OrgContext;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * D-COR (21/12/2026) · Correos que la persona está esperando para entrar: recuperar la contraseña, invitación y código
 * de ingreso. El primer intento se hace apenas se respondió la pantalla (la cola se atiende una vez por minuto y los
 * atrasaría); si el servidor de correo falla, la cola reintenta al minuto y a los 5 minutos. Si no sale, queda en
 * Plataforma › Incidentes. Un enlace vencido o reemplazado por otro más nuevo ya no se envía.
 */
class AccessMail
{
    /** Reintentos por la cola: segundos de espera antes de cada uno. */
    public const RETRIES = [60, 300];

    /** Pausa entre los intentos seguidos del código de ingreso. */
    private const PAUSE = 2;

    public const KINDS = ['recuperar' => 'Recuperar contraseña', 'invitacion' => 'Invitación', 'codigo' => 'Código de ingreso'];

    public function __construct(private readonly OrgContext $context, private readonly OrgMailer $mailer) {}

    /**
     * Envía después de responder. $quick: intentos seguidos antes de pasar a la cola.
     *
     * @param  array{to: string, subject: string, title: string, lines: list<string>, action?: ?string, url?: ?string, code?: ?string}  $mail
     */
    public function later(string $kind, array $mail, DateTimeInterface $until, int $quick = 1): void
    {
        $orgId = $this->context->orgId();
        $id = $this->claim($kind, $mail['to'], $orgId, $until);
        defer(fn () => $this->first($kind, $mail, $until, $orgId, $id, $quick));
    }

    /** Igual que later(), para quien ya está después de la respuesta. */
    public function now(string $kind, array $mail, DateTimeInterface $until, int $quick = 1): void
    {
        $orgId = $this->context->orgId();
        $this->first($kind, $mail, $until, $orgId, $this->claim($kind, $mail['to'], $orgId, $until), $quick);
    }

    /** Un intento. Devuelve false si ya no corresponde enviarlo (vencido o reemplazado). */
    public function attempt(string $kind, array $mail, DateTimeInterface $until, ?string $orgId, string $id): bool
    {
        if (Cache::get(self::key($kind, $mail['to'], $orgId), $id) !== $id) {
            return false;
        }
        if ($until <= now()) {
            self::notSent($kind, $mail['to'], $orgId, $id, 'venció antes de poder enviarse');

            return false;
        }
        $send = fn () => $this->mailer->send($mail['to'], $mail['subject'], $mail['title'], $mail['lines'], $mail['action'] ?? null, $mail['url'] ?? null, $mail['code'] ?? null);
        $orgId ? $this->context->runForOrg($orgId, $send) : $send();

        return true;
    }

    public static function notSent(string $kind, string $to, ?string $orgId, string $id, string $reason): void
    {
        $reason = mb_substr((string) preg_replace('/\S+@\S+/', '[correo]', $reason), 0, 200);
        Incidents::record('correo_fallido', 'alerta', 'No salió el correo «'.(self::KINDS[$kind] ?? $kind).'» para '.self::mask($to).': '.$reason, null, $orgId, 'acceso:'.$id);
    }

    private function first(string $kind, array $mail, DateTimeInterface $until, ?string $orgId, string $id, int $quick): void
    {
        for ($try = 1; $try <= $quick; $try++) {
            try {
                $this->attempt($kind, $mail, $until, $orgId, $id);

                return;
            } catch (Throwable $e) {
                report($e);
                if ($try < $quick) {
                    Sleep::for(self::PAUSE)->seconds();
                }
            }
        }
        SendAccessMail::dispatch($kind, $mail, $until, $orgId, $id)->delay(self::RETRIES[0]);
    }

    /** Anota este correo como el último pedido: uno anterior que siga en la cola ya no se envía. */
    private function claim(string $kind, string $to, ?string $orgId, DateTimeInterface $until): string
    {
        $id = (string) Str::uuid();
        Cache::put(self::key($kind, $to, $orgId), $id, $until);

        return $id;
    }

    private static function key(string $kind, string $to, ?string $orgId): string
    {
        return 'correo-acceso:'.hash('sha256', $kind.'|'.Str::lower($to).'|'.$orgId);
    }

    /** dan.perez@gmail.com → dan***@gmail.com */
    private static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, min(3, max(1, mb_strlen($name) - 1))).'***@'.$domain;
    }
}
