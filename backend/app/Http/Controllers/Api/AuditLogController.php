<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Configuración · Auditoría: la bitácora de la organización, de la más nueva a la más antigua. */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $page = AuditLog::query()
            ->when($q !== '', fn ($w) => $w->where('summary', 'ilike', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(25);

        $names = User::whereIn('id', $page->pluck('user_id')->filter())->get(['id', 'name'])->pluck('name', 'id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (AuditLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'user' => $names[$l->user_id] ?? 'Sistema',
                'action' => $l->action,
                'summary' => $l->summary,
                'before' => $l->before,
                'after' => $l->after,
                'ip' => $l->ip,
            ]),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
