<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Auth\PasswordPolicy;
use App\Support\Organizations\Invitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Página pública de la invitación: ver de quién es y aceptarla. */
class InvitationController extends Controller
{
    public function __construct(private readonly Invitations $invitations) {}

    public function show(string $token): JsonResponse
    {
        $invitation = $this->valid($token);
        $exists = User::where('email', $invitation->email)->exists();

        return response()->json(['data' => [
            'organization' => $invitation->organization->name,
            'role' => $invitation->role->name,
            'inviter' => $invitation->inviter?->name,
            'email' => $invitation->email,
            'has_account' => $exists,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ]]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $invitation = $this->valid($token);
        $user = User::where('email', $invitation->email)->first();

        if ($user) {
            $data = $request->validate(['password' => ['required', 'string']]);
            if (! Hash::check($data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => 'La contraseña no es correcta.']);
            }
        } else {
            $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'password' => ['required', 'string', 'confirmed']]);
            $validator = Validator::make([], []);
            PasswordPolicy::validate($validator, 'password', $data['password'], 12, null, $invitation->email, $data['name']);
            if ($validator->errors()->isNotEmpty()) {
                throw new ValidationException($validator);
            }
        }

        $this->invitations->accept($invitation, $data['name'] ?? null, $data['password']);

        return response()->json(['message' => 'Listo: ya eres parte de '.$invitation->organization->name.'. Ingresa con tu correo y contraseña.']);
    }

    private function valid(string $token): Invitation
    {
        $invitation = strlen($token) === 48 ? $this->invitations->findByToken($token) : null;

        if (! $invitation || ! $invitation->isPending()) {
            abort(response()->json(['message' => 'La invitación no existe, ya se usó o venció. Pide que te inviten de nuevo.'], 404));
        }

        return $invitation;
    }
}
