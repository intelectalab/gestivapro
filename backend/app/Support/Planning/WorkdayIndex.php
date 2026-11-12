<?php

namespace App\Support\Planning;

use Carbon\CarbonImmutable;

/**
 * S32 (RN-131): convierte fechas en índices de días hábiles y al revés, a partir de un día de origen.
 * El índice 0 es el primer día hábil desde el origen. Una fecha no hábil, como inicio, cuenta como el siguiente día
 * hábil; como fin, como el día hábil anterior. Se extiende sola si se pide una fecha fuera del rango cargado.
 */
class WorkdayIndex
{
    /** @var list<string> índice => fecha */
    private array $dates = [];

    /** @var array<string, int> fecha hábil => índice */
    private array $index = [];

    private CarbonImmutable $origin;

    private CarbonImmutable $loadedTo;

    public function __construct(private readonly WorkCalendar $calendar, CarbonImmutable $origin, ?CarbonImmutable $to = null)
    {
        $this->origin = $calendar->nextWorkday($origin->startOfDay());
        $this->loadedTo = $this->origin->subDay();
        $this->extendTo($to ?? $this->origin->addDays(60));
    }

    private function extendTo(CarbonImmutable $to): void
    {
        for ($d = $this->loadedTo->addDay(); $d->lte($to); $d = $d->addDay()) {
            if ($this->calendar->isWorkday($d)) {
                $key = $d->toDateString();
                $this->index[$key] = count($this->dates);
                $this->dates[] = $key;
            }
        }
        if ($to->gt($this->loadedTo)) {
            $this->loadedTo = $to;
        }
    }

    /** Índice del día hábil en que empieza algo que empieza en $date (el mismo día o el siguiente hábil). */
    public function start(CarbonImmutable|string $date): int
    {
        $d = $date instanceof CarbonImmutable ? $date->startOfDay() : CarbonImmutable::parse($date);
        if ($d->lt($this->origin)) {
            // Antes del origen: índices negativos, contando días hábiles hacia atrás.
            return -$this->calendar->workdaysBetween($d, $this->origin->subDay());
        }
        $this->extendTo($d->addDays(10));
        for ($i = 0; $i < 400; $i++, $d = $d->addDay()) {
            if (isset($this->index[$d->toDateString()])) {
                return $this->index[$d->toDateString()];
            }
            $this->extendTo($d->addDays(30));
        }

        return count($this->dates);
    }

    /** Índice (exclusivo) del fin de algo que termina en $date: el último día hábil hasta $date, más uno. */
    public function endExclusive(CarbonImmutable|string $date): int
    {
        $d = $date instanceof CarbonImmutable ? $date->startOfDay() : CarbonImmutable::parse($date);
        if ($d->lt($this->origin)) {
            return -$this->calendar->workdaysBetween($d->addDay(), $this->origin->subDay());
        }
        $this->extendTo($d);

        return $this->calendar->workdaysBetween($this->origin, $d);
    }

    /** Fecha del índice $i (puede ser negativo o pasar del rango cargado). */
    public function date(int $i): CarbonImmutable
    {
        if ($i < 0) {
            return $this->calendar->addWorkdays($this->origin, $i);
        }
        while ($i >= count($this->dates)) {
            $this->extendTo($this->loadedTo->addDays(90));
        }

        return CarbonImmutable::parse($this->dates[$i]);
    }

    /** Fecha mostrada como fin de una tarea [inicio, inicio + duración): el último día ocupado (un hito: su día). */
    public function endDate(int $start, int $duration): CarbonImmutable
    {
        return $this->date($duration > 0 ? $start + $duration - 1 : $start);
    }
}
