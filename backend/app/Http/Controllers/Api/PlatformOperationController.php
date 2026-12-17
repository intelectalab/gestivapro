<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Ops\Operation;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * S51 (OPI-02) · Plataforma › Operación: estado de las colas (en cola, en curso, atrasados y fallidos del día) y cuántas
 * tareas de IA corren a la vez. Solo el superadministrador (middleware «platform»).
 */
class PlatformOperationController extends Controller
{
    public function __construct(private readonly Operation $operation, private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'queues' => $this->operation->queues(),
            'workers' => Operation::workers(), 'max_workers' => Operation::MAX_WORKERS, 'late_minutes' => Operation::LATE_MINUTES,
        ]]);
    }

    public function update(Request $request, OrgContext $context): JsonResponse
    {
        $data = $request->validate(['workers' => ['required', 'integer', 'min:1', 'max:'.Operation::MAX_WORKERS]], ['workers.max' => 'Como máximo '.Operation::MAX_WORKERS.' tareas a la vez.']);
        $before = Operation::workers();
        $workers = Operation::setWorkers((int) $data['workers'], $request->user()->id);
        $context->runAsSystem(fn () => $this->audit->record('platform.operation', "Cambió las tareas de IA a la vez de {$before} a {$workers}", null, ['workers' => $before], ['workers' => $workers]));

        return response()->json(['data' => ['workers' => $workers], 'message' => "Listo: {$workers} tareas de IA a la vez. Vale desde el próximo minuto."]);
    }
}
