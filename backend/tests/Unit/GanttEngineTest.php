<?php

namespace Tests\Unit;

use App\Support\Planning\GanttEngine;
use App\Support\Planning\WorkCalendar;
use App\Support\Planning\WorkdayIndex;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** S32 y S33: pruebas obligatorias del cálculo del cronograma (18-gantt.md §3.5). */
class GanttEngineTest extends TestCase
{
    private function t(int $start, int $dur, bool $fixed = false): array
    {
        return ['start' => $start, 'dur' => $dur, 'fixed' => $fixed];
    }

    public function test_simple_fs_chain_is_all_critical_and_reschedules_successors(): void
    {
        $tasks = [1 => $this->t(0, 3), 2 => $this->t(3, 2), 3 => $this->t(5, 4)];
        $deps = [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0], ['from' => 2, 'to' => 3, 'type' => 'FS', 'lag' => 0]];
        $c = GanttEngine::critical($tasks, $deps);
        $this->assertTrue($c[1]['critical'] && $c[2]['critical'] && $c[3]['critical']);
        $this->assertSame(9, $c[3]['ef']);

        // Se atrasa la primera 2 días: las dos siguientes se corren 2.
        $tasks[1]['start'] = 2;
        $r = GanttEngine::reschedule($tasks, $deps, [1]);
        $this->assertSame([2 => 5, 3 => 7], $r['starts']);
        $this->assertSame([], $r['conflicts']);
    }

    public function test_ss_and_ff_with_lag(): void
    {
        $this->assertSame(12, GanttEngine::minStart('SS', 2, 10, 5, 3));      // inicio(P) + L
        $this->assertSame(14, GanttEngine::minStart('FF', 2, 10, 5, 3));      // fin(P) + L − dur(S) = 15 + 2 − 3
        $tasks = [1 => $this->t(0, 5), 2 => $this->t(0, 3)];
        $r = GanttEngine::reschedule($tasks, [['from' => 1, 'to' => 2, 'type' => 'SS', 'lag' => 2]], [1]);
        $this->assertSame([2 => 2], $r['starts']);
    }

    public function test_sf_and_negative_lag(): void
    {
        $this->assertSame(7, GanttEngine::minStart('SF', 0, 10, 5, 3));       // inicio(P) + L − dur(S)
        $this->assertSame(13, GanttEngine::minStart('FS', -2, 10, 5, 3));     // empieza 2 días antes del fin
        $tasks = [1 => $this->t(0, 5), 2 => $this->t(0, 2)];
        $r = GanttEngine::reschedule($tasks, [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => -2]], [1]);
        $this->assertSame([2 => 3], $r['starts']);
    }

    public function test_milestone_has_zero_duration(): void
    {
        $tasks = [1 => $this->t(0, 4), 2 => $this->t(4, 0)];
        $c = GanttEngine::critical($tasks, [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0]]);
        $this->assertSame(4, $c[2]['es']);
        $this->assertSame(4, $c[2]['ef']);
        $this->assertTrue($c[2]['critical']);
    }

    public function test_holiday_in_the_middle_is_skipped(): void
    {
        // Martes 28/07/2026 y miércoles 29/07 son Fiestas Patrias: una tarea del lunes 27 al jueves 30 dura 2 días hábiles.
        $cal = new WorkCalendar;
        $idx = new WorkdayIndex($cal, CarbonImmutable::parse('2026-07-27'));
        $this->assertSame(2, $idx->endExclusive('2026-07-30') - $idx->start('2026-07-27'));
        $this->assertSame('2026-07-30', $idx->date(1)->toDateString());
        $this->assertFalse($cal->isWorkday(CarbonImmutable::parse('2026-04-03'))); // Viernes Santo 2026
        // Un inicio en sábado cuenta desde el lunes siguiente; un fin en domingo, hasta el viernes anterior.
        $this->assertSame($idx->start('2026-08-03'), $idx->start('2026-08-01'));
        $this->assertSame($idx->endExclusive('2026-07-31'), $idx->endExclusive('2026-08-02'));
    }

    public function test_cycle_is_rejected_with_its_path(): void
    {
        $deps = [['from' => 1, 'to' => 2], ['from' => 2, 'to' => 3]];
        $this->assertSame([3, 1, 2, 3], GanttEngine::cyclePath($deps, 3, 1));
        $this->assertNull(GanttEngine::cyclePath($deps, 1, 3));
        $this->expectException(RuntimeException::class);
        GanttEngine::order([1 => $this->t(0, 1), 2 => $this->t(1, 1)], [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0], ['from' => 2, 'to' => 1, 'type' => 'FS', 'lag' => 0]]);
    }

    public function test_release_before_the_end_gives_negative_slack(): void
    {
        $tasks = [1 => $this->t(0, 5), 2 => $this->t(5, 5), 3 => $this->t(0, 2)];
        $deps = [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0]];
        $c = GanttEngine::critical($tasks, $deps, 8);
        $this->assertSame(-2, $c[2]['slack']);
        $this->assertSame(-2, $c[1]['slack']);
        $this->assertTrue($c[1]['critical']);
        $this->assertSame(6, $c[3]['slack']);
        $this->assertFalse($c[3]['critical']);
    }

    public function test_done_or_locked_successors_are_not_moved(): void
    {
        $tasks = [1 => $this->t(2, 3), 2 => $this->t(3, 2, true), 3 => $this->t(5, 1)];
        $deps = [['from' => 1, 'to' => 2, 'type' => 'FS', 'lag' => 0], ['from' => 2, 'to' => 3, 'type' => 'FS', 'lag' => 0]];
        $r = GanttEngine::reschedule($tasks, $deps, [1]);
        $this->assertSame([2], $r['conflicts']);
        $this->assertSame([], $r['starts']);
    }

    public function test_two_thousand_tasks_under_200_ms(): void
    {
        $tasks = [];
        $deps = [];
        for ($i = 1; $i <= 2000; $i++) {
            $tasks[$i] = $this->t($i, 3);
            if ($i > 1) {
                $deps[] = ['from' => $i - 1, 'to' => $i, 'type' => 'FS', 'lag' => 0];
            }
            if ($i > 3 && $i % 2 === 0) {
                $deps[] = ['from' => $i - 3, 'to' => $i, 'type' => 'SS', 'lag' => 1];
            }
        }
        $t0 = hrtime(true);
        $c = GanttEngine::critical($tasks, $deps);
        GanttEngine::reschedule($tasks, $deps, [1]);
        $ms = (hrtime(true) - $t0) / 1e6;
        $this->assertCount(2000, $c);
        $this->assertLessThan(200, $ms, "Tardó {$ms} ms");
    }
}
