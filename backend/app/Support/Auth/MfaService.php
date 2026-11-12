<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Models\UserMfa;
use Illuminate\Support\Str;

/**
 * Segundo factor con app autenticadora (TOTP) y 8 códigos de recuperación de un solo uso.
 * La clave se guarda cifrada; los códigos de recuperación, solo como hash.
 */
class MfaService
{
    public const RECOVERY_CODES = 8;

    /** Empieza (o reinicia) la activación: devuelve la clave para el QR. */
    public function start(User $user): string
    {
        $secret = Totp::secret();
        UserMfa::updateOrCreate(['user_id' => $user->id], ['secret_encrypted' => $secret, 'enabled_at' => null, 'recovery_codes' => null, 'last_used_step' => null]);

        return $secret;
    }

    /**
     * Activa el segundo factor si el código coincide. Devuelve los códigos de recuperación
     * (se muestran una sola vez) o null si el código no sirve.
     *
     * @return list<string>|null
     */
    public function enable(User $user, string $code): ?array
    {
        $mfa = $user->mfa;
        if (! $mfa || $mfa->enabled_at !== null) {
            return null;
        }

        $step = Totp::verify($mfa->secret_encrypted, $code);
        if ($step === null) {
            return null;
        }

        $codes = $this->newRecoveryCodes();
        $mfa->update(['enabled_at' => now(), 'last_used_step' => $step, 'last_used_at' => now(), 'recovery_codes' => array_map(fn (string $c): string => $this->hash($c), $codes)]);

        return $codes;
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->newRecoveryCodes();
        $user->mfa->update(['recovery_codes' => array_map(fn (string $c): string => $this->hash($c), $codes)]);

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->mfa()->delete();
    }

    /** Código de la app o, si no, un código de recuperación (que se gasta). */
    public function verifyLogin(User $user, string $code): bool
    {
        $mfa = $user->mfa;
        if (! $mfa || $mfa->enabled_at === null) {
            return false;
        }

        $code = strtoupper(trim($code));
        $step = Totp::verify($mfa->secret_encrypted, $code, $mfa->last_used_step);
        if ($step !== null) {
            $mfa->update(['last_used_step' => $step, 'last_used_at' => now()]);

            return true;
        }

        $hashes = $mfa->recovery_codes ?? [];
        $index = array_search($this->hash($code), $hashes, true);
        if ($index !== false) {
            unset($hashes[$index]);
            $mfa->update(['recovery_codes' => array_values($hashes), 'last_used_at' => now()]);

            return true;
        }

        return false;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($user->mfa?->recovery_codes ?? []);
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $raw = '';
            for ($j = 0; $j < 8; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 4).'-'.substr($raw, 4);
        }

        return $codes;
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', Str::upper($code), (string) config('app.signing_key'));
    }
}
