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
    @if ($files > 1)
        <div class="warn">Este es el PDF {{ $part }} de {{ $files }}: hallazgos {{ number_format(($part - 1) * $max + 1, 0, ',', '.') }} a {{ number_format(($part - 1) * $max + count($rows), 0, ',', '.') }} de {{ number_format($total, 0, ',', '.') }}, de mayor a menor prioridad. Los demás están en los otros PDF del mismo escaneo.</div>
    @elseif ($total > count($rows))
        <p class="sub">Se muestran los primeros {{ count($rows) }} de {{ $total }}: la comparación de una rama guarda hasta 200. La lista completa está en GestivaPro.</p>
    @endif
    @foreach ($blocks as $block)
    <h3 class="lv-{{ $block['level'] }}">{{ $levels[$block['level']] ?? $block['level'] }}: {{ $block['from'] }} a {{ $block['to'] }} de {{ $block['count'] }}</h3>
    <table class="data">
        <thead><tr><th style="width: 7%">Prioridad</th><th style="width: 25%">Hallazgo</th><th style="width: 9%">Motor</th><th style="width: 22%">Dónde</th><th style="width: 9%">Estado al {{ $today }}</th><th style="width: 7%">Plazo</th><th style="width: 21%">Qué hacer</th></tr></thead>
        <tbody>
        @foreach ($block['rows'] as $r)
            @if ($r['more'])
            <tr><td class="sub">(sigue)</td><td>{{ $r['title'] }}</td><td></td><td></td><td></td><td></td><td>{{ $r['todo'] }}</td></tr>
            @continue
            @endif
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
    @endforeach
@endif

@if ($branch && $goneCount > 0)
    <h2>Ya no aparecen en la rama ({{ $goneCount }})</h2>
    <table class="data">
        <thead><tr><th style="width: 45%">Hallazgo</th><th style="width: 12%">Motor</th><th style="width: 43%">Dónde</th></tr></thead>
        <tbody>
        @foreach ($gone as $g)
            <tr><td>{{ $g['title'] }}</td><td>{{ $g['engine'] }}</td><td class="where">{{ $g['where'] }}</td></tr>
        @endforeach
        </tbody>
    </table>
@endif
</body>
</html>
