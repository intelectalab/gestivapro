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
            <thead><tr><th style="width: 9%">Clave</th><th style="width: 28%">Historia</th><th style="width: 14%">Según la IA</th><th style="width: 49%">Qué vio</th></tr></thead>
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
        @if ($files > 1)
            <div class="warn">Este es el PDF {{ $part }} de {{ $files }}: observaciones {{ number_format(($part - 1) * $max + 1, 0, ',', '.') }} a {{ number_format(($part - 1) * $max + count($rows), 0, ',', '.') }} de {{ number_format($total, 0, ',', '.') }}, de mayor a menor gravedad. Las demás están en los otros PDF del mismo análisis.</div>
        @endif
        @php($w = $withOthers ? [8, 16, 17, 28, 16, 8, 7] : [8, 17, 18, 31, 18, 0, 8])
        @foreach ($blocks as $block)
        <h3 class="lv-{{ $block['level'] }}">{{ $levels[$block['level']] ?? $block['level'] }}: {{ $block['from'] }} a {{ $block['to'] }} de {{ $block['count'] }}</h3>
        <table class="data">
            <thead><tr><th style="width: {{ $w[0] }}%">Gravedad</th><th style="width: {{ $w[1] }}%">Observación</th><th style="width: {{ $w[2] }}%">Dónde</th><th style="width: {{ $w[3] }}%">Evidencia</th><th style="width: {{ $w[4] }}%">Cómo comprobarlo</th>@if ($withOthers)<th style="width: {{ $w[5] }}%">Otras IA</th>@endif<th style="width: {{ $w[6] }}%">Estado al {{ $today }}</th></tr></thead>
            <tbody>
            @foreach ($block['rows'] as $r)
                @if ($r['more'])
                <tr><td class="sub">(sigue)</td><td></td><td></td><td>{{ $r['evidence'] }}</td><td>{{ $r['test'] }}</td>@if ($withOthers)<td></td>@endif<td></td></tr>
                @continue
                @endif
                <tr>
                    <td class="lv lv-{{ $r['level'] }}">{{ $levels[$r['level']] ?? $r['level'] }}{{ $r['certainty'] ? ' · certeza '.$r['certainty'] : '' }}</td>
                    <td>{{ $r['title'] }}{{ $r['ai'] ? ' (según la IA: '.$r['ai'].')' : '' }}</td>
                    <td class="where">{{ $r['where'] }}</td>
                    <td>{{ $r['evidence'] }}</td>
                    <td>{{ $r['test'] }}</td>
                    @if ($withOthers)<td>{{ $r['consensus'] ?? '—' }}</td>@endif
                    <td>{{ $r['status'] }}{{ $r['finding'] ? ' · hallazgo: '.$r['finding'] : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @endforeach
    @endif
@endif
</body>
</html>
