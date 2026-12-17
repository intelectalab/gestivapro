<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Auth\Access;
use App\Support\Organizations\OrgSettings;
use App\Support\Portfolio\PortfolioBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * S48 (CAR-01) · Cartera: todos los proyectos que la persona puede ver, en una fila cada uno, ordenados por riesgo (Estándar
 * en rojo, más hallazgos críticos, más días sin commits). Junta el semáforo de entregas, el avance del kit, los hallazgos,
 * las entregas esperando aprobación, el consumo de IA del mes y la actividad del repositorio. Cada dato se muestra solo si
 * la persona tiene el permiso que lo ve en su pantalla, y cada cifra lleva a esa pantalla (RN-236). El cálculo vive en
 * PortfolioBoard para que la ayuda (AYU-02) y los avisos (CAR-02) digan lo mismo.
 */
class PortfolioBoardController extends Controller
{
    public function __construct(private readonly PortfolioBoard $board, private readonly OrgSettings $settings, private readonly Access $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
        ['rows' => $rows, 'portfolios' => $portfolios] = $this->board->build($request->user());

        return response()->json(['data' => [
            'rows' => isset($data['limit']) ? $rows->take((int) $data['limit'])->values() : $rows,
            'total' => $rows->count(),
            'portfolios' => $portfolios,
            // S49 (CAR-02): días sin commits para el aviso de inactividad; los cambia el Administrador.
            'alerts' => ['inactive_days' => (int) $this->settings->get('portfolio')['inactive_days'], 'can_edit' => $this->access->can($request->user(), 'settings_manage')],
        ]]);
    }

    /** S49 (CAR-02, inactividad_dias) · Días sin commits para avisar que un proyecto activo se detuvo. */
    public function updateAlerts(Request $request): JsonResponse
    {
        if (! $this->access->can($request->user(), 'settings_manage')) {
            return response()->json(['message' => 'Los avisos de la cartera los ajusta el Administrador.'], 403);
        }
        $data = $request->validate(['inactive_days' => ['required', 'integer', 'min:1', 'max:90']], ['inactive_days.max' => 'Elige entre 1 y 90 días.', 'inactive_days.min' => 'Elige entre 1 y 90 días.']);
        $this->settings->put('portfolio', ['inactive_days' => (int) $data['inactive_days']], "Aviso de la cartera: {$data['inactive_days']} días sin commits");

        return response()->json(['data' => ['inactive_days' => (int) $data['inactive_days']], 'message' => 'Guardado.']);
    }
}
