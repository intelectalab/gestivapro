<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Avance del kit · {{ $project->key }}</title>
<style>
    @page { margin: 28px 30px 44px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2937; }
    .head { border-bottom: 3px solid {{ $color }}; padding-bottom: 8px; margin-bottom: 10px; }
    .brand { color: {{ $color }}; font-weight: bold; font-size: 12px; }
    h1 { font-size: 18px; margin: 4px 0 2px; }
    h2 { font-size: 12px; margin: 14px 0 6px; color: {{ $color }}; }
    .sub { color: #6b7280; }
    table { width: 100%; border-collapse: collapse; }
    .info { table-layout: fixed; }
    .info td { padding: 2px 6px 2px 0; vertical-align: top; }
    .info td:first-child { color: #6b7280; width: 32%; }
    table.data th { background: #f3f4f6; text-align: left; padding: 4px 5px; border-bottom: 1px solid #d1d5db; font-size: 8.5px; }
    table.data td { padding: 3px 5px; border-bottom: 1px solid #eef0f2; vertical-align: top; }
    table.data { table-layout: fixed; }
    table.data td, table.data th, .info td { word-wrap: break-word; }
    table.data tr { page-break-inside: avoid; }
    /* El título y el encabezado no se quedan solos al pie de la hoja. */
    h2, h3, thead tr { page-break-after: avoid; }
    .warn { background: #fef3c7; border: 1px solid #f59e0b; padding: 6px 8px; margin: 8px 0; }
    .ok { color: #166534; } .bad { color: #b42318; }
    .foot { position: fixed; bottom: -30px; left: 0; right: 0; color: #9ca3af; font-size: 7.5px; }
</style>
</head>
<body>
<div class="foot">{{ $brand }} · Avance del kit de {{ $project->key }} · generado el {{ $generated }} por {{ $by }} · Huella del contenido (SHA-256): {{ $contentSha }} · La IA no decide: el estado de cada historia lo cambia una persona (RN-232).</div>
<div class="head">
    <div class="brand">{{ $brand }}</div>
    <h1>Avance del kit · {{ $project->name }} ({{ $project->key }})</h1>
    <div class="sub">Análisis n.º {{ $run->id }} terminado el {{ $run->finished_at?->format('d/m/Y H:i') }}{{ $run->commit_sha ? ' · commit '.substr($run->commit_sha, 0, 7) : '' }}</div>
</div>
@if (! ($run->scope['independent'] ?? true))
    <div class="warn"><b>Revisión no independiente:</b> no había ninguna IA de un proveedor distinto al del programador (RN-233). Conviene que una persona revise el resultado.</div>
@endif
<table class="info">
    @foreach ($header as [$label, $value])
        <tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>
    @endforeach
</table>

<h2>Resumen por versión</h2>
<table class="data">
    <thead><tr><th style="width: 24%">Versión</th><th>Historias</th><th>Hecho</th><th>Parcial</th><th>Pendiente</th><th>Sin evidencia</th><th>No se pudo revisar</th><th>% hecho</th></tr></thead>
    <tbody>
    @foreach ($summary['by_version'] as $r)
        <tr><td>{{ $r['name'] }}</td><td>{{ $r['stories'] }}</td><td>{{ $r['cumple'] }}</td><td>{{ $r['parcial'] }}</td><td>{{ $r['no_visto'] }}</td><td>{{ $r['sin_evidencia'] }}</td><td>{{ $r['error'] }}</td><td>{{ $r['pct'] }} %</td></tr>
    @endforeach
    @php($t = $summary['total'])
    <tr><td><b>Total</b></td><td><b>{{ $t['stories'] }}</b></td><td><b>{{ $t['cumple'] }}</b></td><td><b>{{ $t['parcial'] }}</b></td><td><b>{{ $t['no_visto'] }}</b></td><td><b>{{ $t['sin_evidencia'] }}</b></td><td><b>{{ $t['error'] }}</b></td><td><b>{{ $t['pct'] }} %</b></td></tr>
    </tbody>
</table>

<h2>Comparación con el avance anterior</h2>
@if (! $summary['comparison']['previous'])
    <p class="sub">Es el primer avance del kit que termina en este proyecto.</p>
@else
    <p class="sub">Contra el análisis n.º {{ $summary['comparison']['previous']['id'] }}. Subieron {{ count($summary['comparison']['up']) }} y bajaron {{ count($summary['comparison']['down']) }}.</p>
    @foreach ($summary['comparison']['up'] as $c)<span class="ok">▲ {{ $c['code'] }}: {{ $c['from'] }} → {{ $c['to'] }}</span>&nbsp;&nbsp; @endforeach
    @foreach ($summary['comparison']['down'] as $c)<span class="bad">▼ {{ $c['code'] }}: {{ $c['from'] }} → {{ $c['to'] }}</span>&nbsp;&nbsp; @endforeach
@endif

<h2>Historias</h2>
<table class="data">
    <thead><tr><th style="width: 8%">Código</th><th style="width: 9%">Según la IA</th><th style="width: 14%">Según la persona</th><th style="width: 7%">Versión</th><th style="width: 19%">Título</th><th style="width: 23%">Qué falta</th><th style="width: 20%">Evidencia</th></tr></thead>
    <tbody>
    @foreach ($items as $it)
        @php($i = $info[$it->issue_id] ?? [])
        <tr>
            <td>{{ $i['code'] ?? '' }}</td>
            <td>{{ $verdicts[$it->verdict] ?? $it->verdict }}</td>
            <td>{{ $it->agreement ? $agreement[$it->agreement] : 'Sin revisar' }}{{ $it->agreement_note ? ': '.$it->agreement_note : '' }}</td>
            <td>{{ $i['version'] ?? '' }}</td>
            <td>{{ $it->issue?->title }}</td>
            <td>{{ $it->missing }}</td>
            <td>{{ collect($it->evidence_files ?? [])->pluck('path')->take(4)->implode(', ') }}{{ count($it->evidence_files ?? []) > 4 ? ' y '.(count($it->evidence_files) - 4).' más' : '' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
</body>
</html>
