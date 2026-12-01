<?php

namespace App\Support\Code;

use RuntimeException;

/** Error al hablar con GitHub, con un mensaje en español para mostrar tal cual. */
class GitHubException extends RuntimeException
{
    /** D-38-2 · Error pasajero (sin conexión, límite de consultas o GitHub caído): vale la pena reintentar. */
    public function isTemporary(): bool
    {
        return $this->getCode() === 429 || $this->getCode() >= 500;
    }
}
