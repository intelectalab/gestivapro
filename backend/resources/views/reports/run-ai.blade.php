<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $title }} · {{ $project->key }}</title>
@include('reports.partials.run-style')
</head>
<body>
<div class="foot">{{ $brand }} · {{ $title }} de {{ $project->key }} · generado el {{ $generated }} por {{ $by }} · Huella del contenido (SHA-256): {{ $contentSha }} · La IA no decide: cada observación la confirma o descarta una persona.</div>
<div class="head">
    <div class="brand">{{ $brand }}</div>
    <h1>{{ $title }} · {{ $project->name }} ({{ $project->key }})</h1>
    <div class="sub">{{ $name }}. Estado de cada observación al {{ $today }}.</div>
</div>

@foreach ($warnings as $w)
    <div class="warn">{{ $w }}</div>
@endforeach

<table class="info">
    @foreach ($info as [$label, $value])
        <tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>
    @endforeach
</table>

@if ($run->kind === 'avance')
    <h2>Historias revisadas ({{ $itemsTotal }})</h2>
    @if ($itemsTotal > count($items))
        <p class="sub">Se muestran las primeras {{ count($items) }} de {{ $itemsTotal }}.</p>
    @endif
    @if (count($items) === 0)
        <p class="sub">No hubo historias para revisar.</p>
    @else
        <table class="data">
            <thead><tr><th>Clave</th><th>Historia</th><th>Según la IA</th><th>Qué vio</th></tr></thead>
            <tbody>
            @foreach ($items as $i)
                <tr><td>{{ $i['key'] }}</td><td>{{ $i['title'] }}</td><td>{{ $i['verdict'] }}</td><td>{{ $i['note'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
@endif

@if ($run->kind !== 'avance' || $total > 0)
    <h2>Observaciones por gravedad</h2>
    <table class="counts">
        <tr>
            @foreach ($levels as $key => $label)
                <td><b class="lv-{{ $key }}">{{ $byLevel[$key] ?? 0 }}</b>{{ $label }}</td>
            @endforeach
            <td><b>{{ $total }}</b>Total</td>
        </tr>
    </table>

    @if ($total === 0)
        <p class="sub">La IA no dejó observaciones en este análisis.</p>
    @else
        <h2>Detalle</h2>
        @if ($total > count($rows))
            <p class="sub">Se muestran las primeras {{ count($rows) }} de {{ $total }}, de mayor a menor gravedad. La lista completa está en Análisis con IA.</p>
        @endif
        <table class="data">
            <thead><tr><th>Gravedad</th><th>Observación</th><th>Dónde</th><th>Evidencia</th><th>Cómo comprobarlo</th><th>Otras IA</th><th>Estado al {{ $today }}</th></tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr>
                    <td class="lv lv-{{ $r['level'] }}">{{ $levels[$r['level']] ?? $r['level'] }}{{ $r['certainty'] ? ' · certeza '.$r['certainty'] : '' }}</td>
                    <td>{{ $r['title'] }}{{ $r['ai'] ? ' (según la IA: '.$r['ai'].')' : '' }}</td>
                    <td class="where">{{ $r['where'] }}</td>
                    <td>{{ $r['evidence'] }}</td>
                    <td>{{ $r['test'] }}</td>
                    <td>{{ $r['consensus'] ?? '—' }}</td>
                    <td>{{ $r['status'] }}{{ $r['finding'] ? ' · hallazgo: '.$r['finding'] : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
@endif
</body>
</html>
