<?php

namespace App\Support\Planning;

use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * S32 (GAN-01, RN-131): calendario laboral. Días hábiles de la semana y feriados del país (Perú de fábrica, con Jueves y
 * Viernes Santo calculados cada año), más los feriados propios de la organización o del proyecto (S33, `calendar_manage`).
 * Todo cálculo del cronograma se hace con índices de días hábiles (0, 1, 2…) y al final se vuelve a fechas.
 */
class WorkCalendar
{
    /** @var array<int, true> días de la semana hábiles (1 = lunes) */
    private array $workdays;

    /** @var array<string, string> fecha => nombre del feriado */
    private array $holidays = [];

    /** @var array<string, true> fechas que se trabajan aunque sean feriado */
    private array $working;

    private string $country;

    /** @param  list<int>  $workdays */
    public function __construct(array $workdays = [1, 2, 3, 4, 5], string $country = 'PE', array $extra = [], array $working = [])
    {
        $this->workdays = array_fill_keys(array_map('intval', $workdays ?: [1, 2, 3, 4, 5]), true);
        $this->country = $country;
        foreach ($extra as $h) {
            if (! empty($h['date'])) {
                $this->holidays[(string) $h['date']] = (string) ($h['name'] ?? 'Feriado');
            }
        }
        $this->working = array_fill_keys(array_map('strval', $working), true);
    }

    /** El calendario del proyecto: el suyo si tiene, si no el de la organización, si no el de fábrica. */
    public static function forProject(Project $project): self
    {
        $rows = DB::table('work_calendars')->where('org_id', $project->org_id)->where(fn ($q) => $q->where('project_id', $project->id)->orWhereNull('project_id'))->get();
        $row = $rows->firstWhere('project_id', $project->id) ?? $rows->firstWhere('project_id', null);
        if (! $row) {
            return new self;
        }
        $org = $rows->firstWhere('project_id', null);
        $extra = array_merge(json_decode((string) ($org->extra_holidays ?? '[]'), true) ?: [], $row !== $org ? (json_decode((string) ($row->extra_holidays ?? '[]'), true) ?: []) : []);

        return new self(json_decode((string) $row->workdays, true) ?: [1, 2, 3, 4, 5], (string) $row->country, $extra, json_decode((string) ($row->working_days ?? '[]'), true) ?: []);
    }

    public function isWorkday(CarbonImmutable|string $date): bool
    {
        $d = $date instanceof CarbonImmutable ? $date : CarbonImmutable::parse($date);
        $key = $d->toDateString();
        if (isset($this->working[$key])) {
            return true;
        }

        return isset($this->workdays[$d->dayOfWeekIso]) && $this->holidayName($d) === null;
    }

    public function holidayName(CarbonImmutable $d): ?string
    {
        $key = $d->toDateString();

        return $this->holidays[$key] ?? (self::countryHolidays($this->country, $d->year)[$key] ?? null);
    }

    /** El siguiente día hábil desde $date (incluido). */
    public function nextWorkday(CarbonImmutable $date): CarbonImmutable
    {
        $d = $date;
        for ($i = 0; $i < 400 && ! $this->isWorkday($d); $i++) {
            $d = $d->addDay();
        }

        return $d;
    }

    /** Suma $n días hábiles (puede ser negativo). Parte de un día hábil. */
    public function addWorkdays(CarbonImmutable $date, int $n): CarbonImmutable
    {
        $d = $this->nextWorkday($date);
        $step = $n >= 0 ? 1 : -1;
        for ($left = abs($n); $left > 0;) {
            $d = $d->addDays($step);
            if ($this->isWorkday($d)) {
                $left--;
            }
        }

        return $d;
    }

    /** Días hábiles entre dos fechas, incluidas ambas (la duración de una tarea de $start a $end). */
    public function workdaysBetween(CarbonImmutable $start, CarbonImmutable $end): int
    {
        if ($end->lt($start)) {
            return 0;
        }
        $n = 0;
        for ($d = $start; $d->lte($end) && $n < 5000; $d = $d->addDay()) {
            if ($this->isWorkday($d)) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<string, string> feriados de un rango, para sombrearlos en la línea de tiempo */
    public function holidaysBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($d = $from; $d->lte($to) && count($out) < 400; $d = $d->addDay()) {
            if (! isset($this->working[$d->toDateString()]) && ($name = $this->holidayName($d)) !== null) {
                $out[$d->toDateString()] = $name;
            }
        }

        return $out;
    }

    /** @return list<int> */
    public function workdays(): array
    {
        return array_keys($this->workdays);
    }

    /**
     * Feriados nacionales del país en un año. Perú (Ley 27150 y modificatorias), con Jueves y Viernes Santo.
     *
     * @return array<string, string>
     */
    public static function countryHolidays(string $country, int $year): array
    {
        static $cache = [];
        if (isset($cache[$country][$year])) {
            return $cache[$country][$year];
        }
        $list = [];
        if ($country === 'PE') {
            $easter = self::easter($year);
            $list = [
                "{$year}-01-01" => 'Año Nuevo',
                $easter->subDays(3)->toDateString() => 'Jueves Santo',
                $easter->subDays(2)->toDateString() => 'Viernes Santo',
                "{$year}-05-01" => 'Día del Trabajo',
                "{$year}-06-07" => 'Batalla de Arica y Día de la Bandera',
                "{$year}-06-29" => 'San Pedro y San Pablo',
                "{$year}-07-23" => 'Día de la Fuerza Aérea del Perú',
                "{$year}-07-28" => 'Fiestas Patrias',
                "{$year}-07-29" => 'Fiestas Patrias',
                "{$year}-08-06" => 'Batalla de Junín',
                "{$year}-08-30" => 'Santa Rosa de Lima',
                "{$year}-10-08" => 'Combate de Angamos',
                "{$year}-11-01" => 'Todos los Santos',
                "{$year}-12-08" => 'Inmaculada Concepción',
                "{$year}-12-09" => 'Batalla de Ayacucho',
                "{$year}-12-25" => 'Navidad',
            ];
        }

        return $cache[$country][$year] = $list;
    }

    /** Domingo de Pascua (algoritmo gregoriano anónimo), sin depender de la extensión «calendar» de PHP. */
    public static function easter(int $y): CarbonImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($y, $month, $day);
    }
}
