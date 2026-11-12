<?php

namespace App\Support\Ops;

use RuntimeException;

/**
 * Cifrado de las copias de seguridad: AES-256-GCM por bloques de 1 MB, con un IV nuevo por bloque.
 * Formato: «TFABK1» + por cada bloque [largo 4 bytes][IV 12][etiqueta 16][datos cifrados].
 * Cada bloque lleva su número y si es el último como datos autenticados: no se pueden quitar,
 * reordenar ni cortar bloques sin que se note.
 */
class BackupCipher
{
    public const MAGIC = 'TFABK1';

    private const CHUNK = 1048576;

    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly string $key) {}

    public static function fromConfig(): self
    {
        $configured = (string) config('backup.key');
        $key = $configured !== '' ? hash('sha256', 'tfa-backups|'.$configured, true) : hash('sha256', 'tfa-backups|'.config('app.signing_key'), true);

        return new self($key);
    }

    public function encryptFile(string $source, string $target): void
    {
        $in = $this->open($source, 'rb');
        $out = $this->open($target, 'wb');
        fwrite($out, self::MAGIC);
        $index = 0;
        $chunk = (string) fread($in, self::CHUNK);
        do {
            $next = feof($in) ? '' : (string) fread($in, self::CHUNK);
            $last = $next === '';
            $iv = random_bytes(12);
            $tag = '';
            $data = openssl_encrypt($chunk, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, $this->aad($index, $last));
            if ($data === false) {
                throw new RuntimeException('No se pudo cifrar la copia.');
            }
            fwrite($out, pack('N', strlen($data)).$iv.$tag.$data);
            $chunk = $next;
            $index++;
        } while (! $last);
        fclose($in);
        fclose($out);
    }

    public function decryptFile(string $source, string $target): void
    {
        $in = $this->open($source, 'rb');
        if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('El archivo no es una copia de GestivaPro.');
        }
        $out = $this->open($target, 'wb');
        $index = 0;
        try {
            while (true) {
                $header = (string) fread($in, 32);
                if (strlen($header) !== 32) {
                    throw new RuntimeException('La copia está incompleta.');
                }
                $length = unpack('N', substr($header, 0, 4))[1];
                if ($length > self::CHUNK + 16) {
                    throw new RuntimeException('La copia está dañada.');
                }
                $data = $length > 0 ? (string) fread($in, $length) : '';
                if (strlen($data) !== $length) {
                    throw new RuntimeException('La copia está incompleta.');
                }
                $last = fread($in, 1) === '';
                if (! $last) {
                    fseek($in, -1, SEEK_CUR);
                }
                $plain = openssl_decrypt($data, self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($header, 4, 12), substr($header, 16, 16), $this->aad($index, $last));
                if ($plain === false) {
                    throw new RuntimeException('La copia fue alterada o la clave no corresponde.');
                }
                fwrite($out, $plain);
                $index++;
                if ($last) {
                    break;
                }
            }
        } catch (RuntimeException $e) {
            fclose($out);
            @unlink($target);
            throw $e;
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
        if (is_resource($out)) {
            fclose($out);
        }
    }

    private function aad(int $index, bool $last): string
    {
        return self::MAGIC.pack('N', $index).($last ? 'F' : 'C');
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el archivo de la copia.');
        }

        return $handle;
    }
}
