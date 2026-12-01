<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncRepository;
use App\Models\Repository;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aviso entrante de GitHub (webhook del repositorio). La dirección lleva una parte aleatoria por
 * repositorio y cada aviso debe venir firmado con su secreto (X-Hub-Signature-256); si no, se
 * responde «no encontrado». Al llegar un aviso válido se sincroniza ese repositorio en la cola (D-38-2): GitHub
 * recibe la respuesta al instante y, si GitHub mismo falla al leer, se reintenta.
 * Necesita una dirección pública: se activa con D-01.
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, OrgContext $context): JsonResponse
    {
        $repo = strlen($token) === 48 ? $context->runAsSystem(fn () => Repository::where('hook_token', $token)->first()) : null;
        $secret = $repo ? $context->runForOrg($repo->org_id, fn () => $repo->hook_secret_encrypted) : null;
        $expected = $secret ? 'sha256='.hash_hmac('sha256', $request->getContent(), (string) $secret) : null;

        if (! $expected || ! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'No encontrado.'], 404);
        }

        return $context->runForOrg($repo->org_id, function () use ($repo, $request): JsonResponse {
            $repo->forceFill(['last_hook_at' => now()])->save();
            if ($request->header('X-GitHub-Event') === 'ping' || ! $repo->sync_enabled || ! $repo->hasToken()) {
                return response()->json(['message' => 'Recibido.']);
            }
            SyncRepository::dispatch($repo->org_id, $repo->id);

            return response()->json(['message' => 'Recibido.'], 202);
        });
    }
}
