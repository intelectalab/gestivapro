<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $report['title'] }}</title>
<style>
    @page { margin: 28px 30px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2937; }
    .head { border-bottom: 3px solid {{ $color }}; padding-bottom: 8px; margin-bottom: 12px; }
    .brand { color: {{ $color }}; font-weight: bold; font-size: 12px; }
    h1 { font-size: 18px; margin: 4px 0 2px; }
    .sub { color: #6b7280; }
    .filters { margin: 8px 0 10px; color: #374151; }
    .filters span { display: inline-block; margin-right: 14px; }
    .kpis { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 12px; }
    .kpis td { border: 1px solid #e5e7eb; border-radius: 6px; padding: 6px 8px; }
    .kpis b { display: block; font-size: 15px; }
    table.data { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.data td, table.data th { word-wrap: break-word; }
    table.data tr { page-break-inside: avoid; }
    /* El título y el encabezado no se quedan solos al pie de la hoja. */
    h2, h3, thead tr { page-break-after: avoid; }
    table.data th { background: #f3f4f6; text-align: left; padding: 5px 6px; border-bottom: 1px solid #d1d5db; font-size: 9px; text-transform: uppercase; }
    table.data td { padding: 4px 6px; border-bottom: 1px solid #eef0f2; vertical-align: top; }
    .bar { background: #e5e7eb; height: 7px; width: 120px; display: inline-block; }
    .bar i { background: {{ $color }}; height: 7px; display: block; }
    .chart td { padding: 2px 6px; }
    .note { color: #6b7280; margin-top: 8px; }
    .foot { position: fixed; bottom: -24px; left: 0; right: 0; color: #9ca3af; font-size: 8px; }
</style>
</head>
<body>
<div class="foot">{{ $brand }} · Generado el {{ $generated }} · Solo incluye lo que la persona que lo generó puede ver.</div>
<div class="head">
    <div class="brand">{{ $brand }}</div>
    <h1>{{ $report['title'] }}</h1>
    <div class="sub">{{ $report['subtitle'] }}</div>
</div>
<div class="filters">
    @foreach ($report['filters'] as $label => $value)
        <span><b>{{ $label }}:</b> {{ $value }}</span>
    @endforeach
</div>
@if (! empty($report['summary']))
<table class="kpis"><tr>
    @foreach ($report['summary'] as $k)
        <td><b>{{ $k['value'] }}</b>{{ $k['label'] }}</td>
    @endforeach
</tr></table>
@endif
@if (! empty($report['chart']['series']) && ($report['chart']['kind'] ?? '') === 'bar')
    @php($max = max(1, $report['chart']['max'] ?? max(array_column($report['chart']['series'], 'value'))))
    <table class="chart">
        @foreach (array_slice($report['chart']['series'], 0, 15) as $s)
            <tr><td>{{ $s['label'] }}</td><td><span class="bar"><i style="width: {{ (int) round(120 * $s['value'] / $max) }}px"></i></span></td><td>{{ $s['value'] }} {{ $report['chart']['unit'] ?? '' }}</td></tr>
        @endforeach
    </table>
    <br>
@endif
<table class="data">
    <thead><tr>@foreach ($report['columns'] as $i => $c)<th style="width: {{ $widths[$i] ?? 10 }}%">{{ $c }}</th>@endforeach</tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr>@foreach ($row as $v)<td>{{ $v }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ count($report['columns']) }}">Sin datos con estos filtros.</td></tr>
    @endforelse
    </tbody>
</table>
@if ($cut > 0)
    <p class="note">El PDF muestra las primeras {{ count($rows) }} filas; faltan {{ $cut }}. Descarga el Excel o el CSV para verlas todas.</p>
@endif
</body>
</html>
