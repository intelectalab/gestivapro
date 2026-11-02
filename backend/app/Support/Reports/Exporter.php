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
            'cut' => max(0, count($report['rows']) - $maxRows),
            'brand' => $look['display_name'] ?? 'Sello de Software',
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

    private function safe(mixed $v): string
    {
        $s = $v === null ? '' : (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }
}
