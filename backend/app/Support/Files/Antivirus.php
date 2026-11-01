<?php

namespace App\Support\Files;

use RuntimeException;

/**
 * Cliente mínimo de ClamAV (clamd) por TCP con el comando INSTREAM: el archivo se envía en trozos y
 * clamd responde «stream: OK» o «stream: <firma> FOUND». El antivirus corre en su propio contenedor.
 */
class Antivirus
{
    private const CHUNK = 64 * 1024;

    /**
     * @return array{clean: bool, detail: string}
     *
     * @throws RuntimeException si el antivirus no responde
     */
    public function scan(string $content): array
    {
        $host = (string) config('services.clamav.host', '127.0.0.1');
        $port = (int) config('services.clamav.port', 3310);
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $error, (float) config('services.clamav.timeout', 5));
        if (! $socket) {
            throw new RuntimeException("El antivirus no responde ({$error}).");
        }
        stream_set_timeout($socket, 60);

        try {
            fwrite($socket, "zINSTREAM\0");
            foreach (str_split($content, self::CHUNK) ?: [] as $chunk) {
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fwrite($socket, pack('N', 0));
            $reply = trim((string) stream_get_contents($socket), "\0\r\n ");
        } finally {
            fclose($socket);
        }

        if (str_ends_with($reply, 'OK')) {
            return ['clean' => true, 'detail' => 'Sin amenazas'];
        }
        if (str_ends_with($reply, 'FOUND')) {
            return ['clean' => false, 'detail' => trim(str_replace(['stream:', 'FOUND'], '', $reply))];
        }

        throw new RuntimeException('Respuesta inesperada del antivirus: '.mb_substr($reply, 0, 120));
    }

    public function ping(): bool
    {
        $socket = @stream_socket_client('tcp://'.config('services.clamav.host', '127.0.0.1').':'.config('services.clamav.port', 3310), $errno, $error, 2);
        if (! $socket) {
            return false;
        }
        fwrite($socket, "zPING\0");
        $reply = trim((string) fread($socket, 64), "\0\r\n ");
        fclose($socket);

        return $reply === 'PONG';
    }
}
