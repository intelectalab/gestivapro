<?php

namespace App\Support\Mail;

use App\Mail\NoticeMail;
use App\Support\Organizations\Appearance;
use App\Support\Organizations\OrgSettings;
use App\Support\Tenancy\OrgContext;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/**
 * Envía correos con la marca de la organización. Usa el servidor de la plataforma (.env)
 * o el SMTP propio de la organización si lo configuró; en modo «solo registrar» no envía.
 */
class OrgMailer
{
    public function __construct(
        private readonly OrgContext $context,
        private readonly OrgSettings $settings,
        private readonly Appearance $appearance,
    ) {}

    /**
     * @param  list<string>  $lines
     */
    public function send(string $to, string $subject, string $title, array $lines, ?string $actionText = null, ?string $actionUrl = null, ?string $code = null, ?array $file = null): void
    {
        $look = $this->appearance->current();
        $mail = new NoticeMail($subject, $title, $lines, $actionText, $actionUrl, $look['display_name'], $look['primary'], $code, $file);

        $this->mailer()->to($to)->send($mail);
    }

    /** Correo de prueba con la configuración indicada (sin guardarla todavía). */
    public function sendTest(string $to, array $mailSettings): void
    {
        $mail = new NoticeMail('Correo de prueba', 'La configuración de correo funciona', ['Este es un correo de prueba enviado desde Configuración · Correo.']);
        $this->mailerFor($mailSettings)->to($to)->send($mail);
    }

    private function mailer(): Mailer
    {
        if (! $this->context->hasOrg()) {
            return Mail::mailer();
        }

        return $this->mailerFor($this->settings->get('mail'));
    }

    private function mailerFor(array $s): Mailer
    {
        return match ($s['mode'] ?? 'platform') {
            'log' => Mail::mailer('log'),
            'smtp' => tap(Mail::build([
                'transport' => 'smtp',
                'scheme' => ($s['encryption'] ?? 'tls') === 'ssl' ? 'smtps' : 'smtp',
                'host' => $s['host'],
                'port' => (int) $s['port'],
                'username' => $s['username'] ?: null,
                'password' => ! empty($s['password_encrypted']) ? Crypt::decryptString($s['password_encrypted']) : null,
                'timeout' => 15,
            ]), function (Mailer $mailer) use ($s): void {
                if (! empty($s['from_address'])) {
                    $mailer->alwaysFrom($s['from_address'], $s['from_name'] ?: null);
                }
            }),
            default => Mail::mailer(),
        };
    }
}
