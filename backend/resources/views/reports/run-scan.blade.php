<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $title }} · {{ $project->key }}</title>
@include('reports.partials.run-style')
</head>
<body>
<div class="foot">{{ $brand }} · {{ $title }} de {{ $project->key }} · generado el {{ $generated }} por {{ $by }} · Huella del contenido (SHA-256): {{ $contentSha }} · Sin fragmentos de código: el detalle está en GestivaPro.</div>
<div class="head">
    <div class="brand">{{ $brand }}</div>
    <h1>{{ $title }} · {{ $project->name }} ({{ $project->key }})</h1>
    <div class="sub">Resultado del escaneo de seguridad. Estado de cada hallazgo al {{ $today }}.</div>
</div>

<table class="info">
    @foreach ($info as [$label, $value])
        <tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>
    @endforeach
</table>

<h2>{{ $branch ? 'Lo que trae la rama, por prioridad' : 'Hallazgos de este escaneo, por prioridad' }}</h2>
<table class="counts">
    <tr>
        @foreach ($levels as $key => $label)
            <td><b class="lv-{{ $key }}">{{ $byLevel[$key] ?? 0 }}</b>{{ $label }}</td>
        @endforeach
        <td><b>{{ $total }}</b>Total</td>
    </tr>
</table>

@if ($total === 0)
    <p class="sub">{{ $branch ? 'La rama no agrega problemas frente a la rama principal.' : 'Este escaneo no encontró hallazgos.' }}</p>
@else
    <h2>Detalle</h2>
    @if ($total > count($rows))
        <p class="sub">Se muestran los primeros {{ count($rows) }} de {{ $total }}, de mayor a menor prioridad. La lista completa está en Seguridad › Hallazgos.</p>
    @endif
    <table class="data">
        <thead><tr><th>Prioridad</th><th>Hallazgo</th><th>Motor</th><th>Dónde</th><th>Estado al {{ $today }}</th><th>Plazo</th><th>Qué hacer</th></tr></thead>
        <tbody>
        @foreach ($rows as $r)
            <tr>
                <td class="lv lv-{{ $r['level'] }}">{{ $levels[$r['level']] ?? $r['level'] }}</td>
                <td>{{ $r['title'] }}</td>
                <td>{{ $r['engine'] }}</td>
                <td class="where">{{ $r['where'] }}</td>
                <td>{{ $r['status'] }}</td>
                <td>{{ $r['due'] ?? '' }}</td>
                <td>{{ $r['todo'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif

@if ($branch && $goneCount > 0)
    <h2>Ya no aparecen en la rama ({{ $goneCount }})</h2>
    <table class="data">
        <thead><tr><th>Hallazgo</th><th>Motor</th><th>Dónde</th></tr></thead>
        <tbody>
        @foreach ($gone as $g)
            <tr><td>{{ $g['title'] }}</td><td>{{ $g['engine'] }}</td><td class="where">{{ $g['where'] }}</td></tr>
        @endforeach
        </tbody>
    </table>
@endif
</body>
</html>
