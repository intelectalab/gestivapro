<?php

namespace App\Jobs;

use App\Support\Mail\AccessMail;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * D-COR · Reintento de un correo de acceso que no salió al primer intento. Va cifrado en la cola: lleva el enlace o el
 * código que permiten entrar a la cuenta.
 */
class SendAccessMail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** @param  array<string, mixed>  $mail */
    public function __construct(public string $kind, public array $mail, public DateTimeInterface $until, public ?string $orgId, public string $id) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return array_slice(AccessMail::RETRIES, 1);
    }

    public function handle(AccessMail $access): void
    {
        $access->attempt($this->kind, $this->mail, $this->until, $this->orgId, $this->id);
    }

    public function failed(?Throwable $e): void
    {
        AccessMail::notSent($this->kind, $this->mail['to'], $this->orgId, $this->id, 'falló en todos los intentos'.($e ? ' ('.$e->getMessage().')' : ''));
    }
}
