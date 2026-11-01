<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Validation\Validator;

/**
 * Reglas de contraseña: largo mínimo de la organización, no estar en la lista de contraseñas
 * comunes (guardada en el sistema, funciona sin internet) y no contener el correo ni el nombre.
 */
class PasswordPolicy
{
    /** @var array<string, true>|null */
    private static ?array $common = null;

    /** Devuelve el primer problema de la contraseña, o null si sirve. */
    public static function problem(string $password, int $minLength, ?string $email = null, ?string $name = null): ?string
    {
        if (mb_strlen($password) < $minLength) {
            return "La contraseña debe tener al menos {$minLength} caracteres.";
        }

        if (mb_strlen($password) > 128) {
            return 'La contraseña no puede tener más de 128 caracteres.';
        }

        $lower = mb_strtolower($password);

        if (isset(self::common()[$lower]) || preg_match('/^(.)\1+$/u', $password) === 1) {
            return 'Esa contraseña es muy común y fácil de adivinar. Elige otra.';
        }

        $local = $email ? mb_strtolower(strstr($email, '@', true) ?: $email) : null;
        if ($local && mb_strlen($local) >= 4 && str_contains($lower, $local)) {
            return 'La contraseña no debe contener tu correo.';
        }

        foreach (preg_split('/\s+/', mb_strtolower((string) $name)) ?: [] as $part) {
            if (mb_strlen($part) >= 4 && str_contains($lower, $part)) {
                return 'La contraseña no debe contener tu nombre.';
            }
        }

        return null;
    }

    /** Agrega el problema (si lo hay) al validador, en el campo indicado. */
    public static function validate(Validator $validator, string $field, string $password, int $minLength, ?User $user = null, ?string $email = null, ?string $name = null): void
    {
        $problem = self::problem($password, $minLength, $user?->email ?? $email, $user?->name ?? $name);

        if ($problem !== null) {
            $validator->errors()->add($field, $problem);
        }
    }

    /** @return array<string, true> */
    private static function common(): array
    {
        if (self::$common === null) {
            $lines = file(resource_path('security/common-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            self::$common = array_fill_keys(array_map('mb_strtolower', array_map('trim', $lines)), true);
        }

        return self::$common;
    }
}
