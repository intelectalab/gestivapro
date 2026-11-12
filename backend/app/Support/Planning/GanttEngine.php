<?php

namespace App\Support\Planning;

use RuntimeException;

/**
 * S33 (GAN-04, GAN-05): cálculos del cronograma con índices de días hábiles (sin fechas), para que sean exactos y rápidos.
 * Una tarea ocupa [inicio, inicio + duración); un hito dura 0.
 *
 * Restricciones de una dependencia (predecesora P, sucesora S, desfase L):
 *  FS: inicio(S) ≥ fin(P) + L · SS: inicio(S) ≥ inicio(P) + L · FF: fin(S) ≥ fin(P) + L · SF: fin(S) ≥ inicio(P) + L
 *
 * Tareas: [id => ['start' => int, 'dur' => int, 'fixed' => bool]]; dependencias: [['from', 'to', 'type', 'lag']].
 */
class GanttEngine
{
    public static function minStart(string $type, int $lag, int $pStart, int $pDur, int $sDur): int
    {
        return match ($type) {
            'SS' => $pStart + $lag,
            'FF' => $pStart + $pDur + $lag - $sDur,
            'SF' => $pStart + $lag - $sDur,
            default => $pStart + $pDur + $lag, // FS
        };
    }

    /**
     * Orden topológico (Kahn). Si hay un ciclo, lanza el error con el camino.
     *
     * @return list<int>
     */
    public static function order(array $tasks, array $deps): array
    {
        $in = array_fill_keys(array_keys($tasks), 0);
        $out = [];
        foreach ($deps as $d) {
            if (isset($in[$d['from']], $in[$d['to']])) {
                $in[$d['to']]++;
                $out[$d['from']][] = $d['to'];
            }
        }
        $queue = array_keys(array_filter($in, fn ($n) => $n === 0));
        $order = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            $order[] = $id;
            foreach ($out[$id] ?? [] as $next) {
                if (--$in[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }
        if (count($order) !== count($tasks)) {
            throw new RuntimeException('Hay un ciclo en las dependencias.');
        }

        return $order;
    }

    /**
     * Camino de un ciclo si se agregara la dependencia from → to (o null si no hay ciclo).
     *
     * @return list<int>|null
     */
    public static function cyclePath(array $deps, int $from, int $to): ?array
    {
        $out = [];
        foreach ($deps as $d) {
            $out[$d['from']][] = $d['to'];
        }
        // Desde la sucesora, ¿se llega a la predecesora?
        $stack = [[$to, [$to]]];
        $seen = [];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            if ($node === $from) {
                return [$from, ...$path];
            }
            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;
            foreach ($out[$node] ?? [] as $next) {
                $stack[] = [$next, [...$path, $next]];
            }
        }

        return null;
    }

    /**
     * RN-133: reprograma las sucesoras (directas e indirectas) de las tareas movidas. Nunca adelanta una tarea; no mueve
     * las terminadas ni las de fecha fijada (las informa como conflicto).
     *
     * @param  list<int>  $moved
     * @return array{starts: array<int, int>, conflicts: list<int>}
     */
    public static function reschedule(array $tasks, array $deps, array $moved): array
    {
        $order = self::order($tasks, $deps);
        $preds = [];
        $succ = [];
        foreach ($deps as $d) {
            if (isset($tasks[$d['from']], $tasks[$d['to']])) {
                $preds[$d['to']][] = $d;
                $succ[$d['from']][] = $d['to'];
            }
        }
        // Afectadas: sucesoras alcanzables desde las movidas.
        $affected = [];
        $stack = $moved;
        while ($stack !== []) {
            foreach ($succ[array_pop($stack)] ?? [] as $s) {
                if (! isset($affected[$s])) {
                    $affected[$s] = true;
                    $stack[] = $s;
                }
            }
        }
        $starts = [];
        $conflicts = [];
        foreach ($order as $id) {
            if (! isset($affected[$id]) || in_array($id, $moved, true)) {
                continue;
            }
            $min = PHP_INT_MIN;
            foreach ($preds[$id] ?? [] as $d) {
                $p = $tasks[$d['from']];
                $pStart = $starts[$d['from']] ?? $p['start'];
                $min = max($min, self::minStart($d['type'], $d['lag'], $pStart, $p['dur'], $tasks[$id]['dur']));
            }
            if ($min > $tasks[$id]['start']) {
                if ($tasks[$id]['fixed']) {
                    $conflicts[] = $id;
                } else {
                    $starts[$id] = $min;
                    $tasks[$id]['start'] = $min;
                }
            }
        }

        return ['starts' => $starts, 'conflicts' => $conflicts];
    }

    /**
     * RN-137: ruta crítica. Pasada hacia adelante (inicio y fin tempranos), fin del proyecto (el dado o el mayor fin) y
     * pasada hacia atrás (fin tardío). Holgura = fin tardío − fin temprano; crítica si es ≤ 0 (puede ser negativa).
     *
     * @return array<int, array{es: int, ef: int, lf: int, slack: int, critical: bool}>
     */
    public static function critical(array $tasks, array $deps, ?int $projectEnd = null, int $projectStart = 0): array
    {
        $order = self::order($tasks, $deps);
        $preds = [];
        $succs = [];
        foreach ($deps as $d) {
            if (isset($tasks[$d['from']], $tasks[$d['to']])) {
                $preds[$d['to']][] = $d;
                $succs[$d['from']][] = $d;
            }
        }
        $es = [];
        $ef = [];
        foreach ($order as $id) {
            $start = $preds[$id] ?? [] ? PHP_INT_MIN : min($projectStart, $tasks[$id]['start']);
            foreach ($preds[$id] ?? [] as $d) {
                $start = max($start, self::minStart($d['type'], $d['lag'], $es[$d['from']], $tasks[$d['from']]['dur'], $tasks[$id]['dur']));
            }
            // Una tarea que ya empezó más tarde de lo posible conserva su inicio real.
            $es[$id] = max($start, $tasks[$id]['start']);
            $ef[$id] = $es[$id] + $tasks[$id]['dur'];
        }
        $end = $projectEnd ?? ($ef === [] ? 0 : max($ef));
        $lf = [];
        foreach (array_reverse($order) as $id) {
            $late = $end;
            foreach ($succs[$id] ?? [] as $d) {
                $s = $d['to'];
                $lsS = $lf[$s] - $tasks[$s]['dur'];
                $pDur = $tasks[$id]['dur'];
                $late = min($late, match ($d['type']) {
                    'SS' => $lsS - $d['lag'] + $pDur,
                    'FF' => $lf[$s] - $d['lag'],
                    'SF' => $lf[$s] - $d['lag'] + $pDur,
                    default => $lsS - $d['lag'],
                });
            }
            $lf[$id] = $late;
        }
        $out = [];
        foreach ($order as $id) {
            $slack = $lf[$id] - $ef[$id];
            $out[$id] = ['es' => $es[$id], 'ef' => $ef[$id], 'lf' => $lf[$id], 'slack' => $slack, 'critical' => $slack <= 0];
        }

        return $out;
    }
}
