<?php

namespace App\Support\Reports;

use App\Support\Organizations\Appearance;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Exporta un reporte a CSV (para Excel, separador «;»), Excel (.xlsx) o PDF (S8-1).
 * Todo texto se escapa; en CSV y Excel, lo que empieza con = + - @ se antepone con «'» para que
 * la planilla no lo ejecute como fórmula. El PDF no carga nada de fuera (sin red, sin scripts).
 */
class Exporter
{
    public function __construct(private readonly Appearance $appearance) {}

    public function csv(array $report): string
    {
        $out = "\u{FEFF}";
        foreach ([$report['columns'], ...$report['rows']] as $row) {
            $out .= implode(';', array_map(function ($v) {
                $s = $this->safe($v);

                return preg_match('/[";\n]/', $s) ? '"'.str_replace('"', '""', $s).'"' : $s;
            }, $row))."\r\n";
        }

        return $out;
    }

    public function xlsx(array $report): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', $report['title']), 0, 31) ?: 'Reporte');
        $sheet->fromArray([$report['columns']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $r = 2;
        foreach ($report['rows'] as $row) {
            $c = 1;
            foreach ($row as $v) {
                $cell = $sheet->getCell([$c++, $r]);
                is_int($v) || is_float($v) ? $cell->setValue($v) : $cell->setValueExplicit($this->safe($v), DataType::TYPE_STRING);
            }
            $r++;
        }
        foreach (range(1, count($report['columns'])) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tfx');
        (new Xlsx($book))->save($tmp);
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $data;
    }

    public function pdf(array $report, int $maxRows = 300): string
    {
        $look = $this->appearance->current();
        $html = view('reports.pdf', [
            'report' => $report,
            'rows' => array_slice($report['rows'], 0, $maxRows),
            'widths' => self::widths($report, $maxRows),
            'cut' => max(0, count($report['rows']) - $maxRows),
            'brand' => $look['display_name'] ?? 'GestivaPro',
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $look['primary'] ?? '') ? $look['primary'] : '#1D4F91',
            'generated' => now()->format('d/m/Y H:i'),
        ])->render();
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot([resource_path('views/reports')]);
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', count($report['columns']) > 6 ? 'landscape' : 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }

    /**
     * Ancho de cada columna según lo que lleva, para que ningún texto largo empuje las demás fuera de la hoja.
     *
     * @param  array{columns: list<string>, rows: list<array<int, mixed>>}  $report
     * @return list<float> porcentajes que suman 100
     */
    private static function widths(array $report, int $maxRows): array
    {
        $rows = array_map('array_values', array_slice($report['rows'], 0, $maxRows));
        // Letras que entran en una línea de la hoja (vertical u horizontal, como en pdf()).
        $page = count($report['columns']) > 6 ? 175 : 118;
        $min = [];
        $want = [];
        foreach (array_values($report['columns']) as $i => $name) {
            $cells = array_map(fn (array $row): string => (string) ($row[$i] ?? ''), $rows);
            $word = fn (string $text): int => max(array_map('mb_strlen', explode(' ', $text)));
            // Lo mínimo para no partir fechas, claves ni palabras normales; los títulos van en mayúsculas (más anchas).
            $min[] = max($word((string) $name) * 1.35, min(max([0, ...array_map($word, $cells)]), 16)) + 3;
            $want[] = $cells === [] ? 0 : min(array_sum(array_map('mb_strlen', $cells)) / count($cells) + 3, 60);
        }
        // Lo que sobra de la hoja va a las columnas con más texto.
        $extra = array_map(fn (float|int $w, float|int $m): float => max(0.0, (float) ($w - $m)), $want, $min);
        $free = max(0, $page - array_sum($min));
        $widths = array_map(fn (float|int $m, float $e): float => $m + (array_sum($extra) > 0 ? $free * $e / array_sum($extra) : $free / count($min)), $min, $extra);
        $total = array_sum($widths) ?: 1;

        return array_map(fn (float $w): float => round($w * 100 / $total, 2), $widths);
    }

    private function safe(mixed $v): string
    {
        $s = $v === null ? '' : (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }
}
