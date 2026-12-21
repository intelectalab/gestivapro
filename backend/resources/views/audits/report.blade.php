<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Informe {{ $s['code'] }}</title>
<style>
    @page { margin: 30px 34px 46px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2937; line-height: 1.4; }
    .head { border-bottom: 3px solid {{ $color }}; padding-bottom: 8px; margin-bottom: 14px; }
    .brand { color: {{ $color }}; font-weight: bold; font-size: 12px; }
    h1 { font-size: 19px; margin: 4px 0 2px; }
    h2 { font-size: 13px; color: {{ $color }}; margin: 16px 0 6px; border-bottom: 1px solid #e5e7eb; padding-bottom: 3px; }
    .sub { color: #6b7280; }
    .verdict { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
    .verdict td { vertical-align: top; }
    .box { border: 1px solid #d1d5db; border-radius: 6px; padding: 10px 12px; }
    .big { font-size: 22px; font-weight: bold; }
    .aprobado { color: #15803d; } .observaciones { color: #b45309; } .no_aprobado { color: #b91c1c; }
    table.data { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.data td, table.data th { word-wrap: break-word; }
    table.data tr { page-break-inside: avoid; }
    /* El título y el encabezado no se quedan solos al pie de la hoja. */
    h2, h3, thead tr { page-break-after: avoid; }
    table.data th { background: #f3f4f6; text-align: left; padding: 5px 6px; border-bottom: 1px solid #d1d5db; font-size: 9px; text-transform: uppercase; }
    table.data td { padding: 4px 6px; border-bottom: 1px solid #eef0f2; vertical-align: top; }
    .muted { color: #6b7280; }
    .sign { width: 100%; border-collapse: separate; border-spacing: 10px 0; margin: 0 -10px; }
    .sign td { border: 1px solid #d1d5db; border-radius: 6px; padding: 8px 10px; width: 50%; }
    .foot { position: fixed; bottom: -30px; left: 0; right: 0; color: #9ca3af; font-size: 8px; }
    .pre { white-space: pre-line; }
</style>
</head>
<body>
<div class="foot">{{ $s['issuer'] }} · Informe {{ $s['code'] }} · versión {{ $s['version'] }} · Verifique este documento en {{ $url }}</div>

<div class="head">
    <div class="brand">{{ $brand }}</div>
    <h1>Informe de auditoría · {{ $s['title'] }}</h1>
    <div class="sub">{{ $s['code'] }} · Cliente {{ $s['client'] }}@if ($s['provider']) · proveedor evaluado {{ $s['provider'] }}@endif</div>
</div>

<table class="verdict"><tr>
    <td class="box" style="width: 72%">
        <div class="muted">DICTAMEN</div>
        <div class="big {{ $s['verdict'] }}">{{ $verdicts[$s['verdict']] ?? $s['verdict'] }}</div>
        <div>Puntaje {{ rtrim(rtrim(number_format((float) $s['score'], 1, ',', ''), '0'), ',') }} / 100 · {{ $s['standards'] }}</div>
        <div>Emitido el {{ \Illuminate\Support\Carbon::parse($s['issued_at'])->format('d/m/Y') }} · vigente hasta {{ \Illuminate\Support\Carbon::parse($s['valid_until'])->format('d/m/Y') }}</div>
        @if ($score['capped'])
            <div class="muted">No puede ser «Aprobado» mientras haya un hallazgo crítico abierto incluido en el informe.</div>
        @endif
    </td>
    <td style="width: 28%; text-align: center">
        <img src="{{ $qr }}" style="width: 120px; height: 120px" alt="QR de verificación"><br>
        <span class="muted">Escanee para verificar</span>
    </td>
</tr></table>

<h2>1. Resumen ejecutivo</h2>
<div class="pre">{{ $audit->summary ?: 'Sin resumen escrito por el auditor.' }}</div>

<h2>2. Alcance y limitaciones</h2>
<div class="pre"><b>Alcance:</b> {{ $audit->scope ?: '—' }}</div>
@if ($audit->version)<div><b>Versión evaluada:</b> {{ $audit->version->name }}</div>@endif
<div class="pre"><b>Fuera de alcance y limitaciones:</b> {{ $audit->out_of_scope ?: '—' }}</div>

<h2>3. Cumplimiento por norma</h2>
<table class="data">
    <thead><tr><th style="width: 35%">Norma</th><th>Cumple</th><th>Parcial</th><th>No cumple</th><th>No aplica</th><th>Puntaje</th></tr></thead>
    <tbody>
    @foreach ($score['by_standard'] as $row)
        <tr><td>{{ \App\Support\Audits\ReportBuilder::withVersion($row['name'], $row['version']) }}</td><td>{{ $row['cumple'] }}</td><td>{{ $row['parcial'] }}</td><td>{{ $row['no_cumple'] }}</td><td>{{ $row['no_aplica'] }}</td><td>{{ $row['score'] ?? '—' }}</td></tr>
    @endforeach
    </tbody>
</table>
<br>
<table class="data">
    <thead><tr>@foreach ($dimensions as $label)<th>{{ $label }}</th>@endforeach<th>Total</th></tr></thead>
    <tbody><tr>@foreach (array_keys($dimensions) as $key)<td>{{ $score['dimensions'][$key] ?? '—' }}</td>@endforeach<td><b>{{ $score['total'] ?? '—' }}</b></td></tr></tbody>
</table>

@if ($failed->isNotEmpty())
<h2>4. Controles que no cumplen o cumplen en parte</h2>
<table class="data">
    <thead><tr><th style="width: 40%">Control</th><th style="width: 15%">Resultado</th><th style="width: 45%">Evidencia</th></tr></thead>
    <tbody>
    @foreach ($failed as $r)
        <tr><td><b>{{ $r->control->code }}</b> {{ \Illuminate\Support\Str::limit($r->control->title, 600) }}</td><td>{{ $results[$r->result] }}</td><td>{{ \Illuminate\Support\Str::limit((string) $r->evidence, 2000) }}</td></tr>
    @endforeach
    </tbody>
</table>
@endif

<h2>{{ $failed->isNotEmpty() ? '5' : '4' }}. Hallazgos con prioridad y plazo</h2>
<table class="data">
    <thead><tr><th style="width: 42%">Hallazgo</th><th style="width: 14%">Origen</th><th style="width: 13%">Prioridad</th><th style="width: 13%">Plazo</th><th style="width: 18%">Estado</th></tr></thead>
    <tbody>
    @forelse ($findings as $f)
        <tr><td>{{ $f->title }}</td><td>{{ $f->pentest ? 'Pentest' : ucfirst($f->engine) }}</td><td>{{ $levels[$f->priority] ?? $f->priority }}</td><td>{{ $f->due_on?->format('d/m/Y') ?? '—' }}</td><td>{{ $statuses[$f->status] ?? $f->status }}@if ($f->pentest && $f->retest) · re-test {{ mb_strtolower(\App\Models\AuditFinding::RETESTS[$f->retest] ?? '') }}@endif</td></tr>
    @empty
        <tr><td colspan="5" class="muted">No hay hallazgos incluidos en el informe.</td></tr>
    @endforelse
    </tbody>
</table>

@if (! empty($s['technologies']))
@include('reports.partials.tecnologias', ['tech' => $s['technologies']])
@endif

<h2>Firmas</h2>
<table class="sign"><tr>
    <td><b>{{ $s['auditor'] }}</b><br><span class="muted">Auditor</span><br>Ejecutó la auditoría y evaluó los controles.</td>
    <td><b>{{ $s['reviewer'] }}</b><br><span class="muted">Revisor</span><br>Firmado electrónicamente el {{ \Illuminate\Support\Carbon::parse($s['issued_at'])->format('d/m/Y H:i') }} con su cuenta y segundo factor.</td>
</tr></table>
<p class="muted">Firma electrónica simple. Para comprobar que este PDF no fue modificado, compare su huella SHA-256 con la que muestra la página de verificación: {{ $url }}</p>
</body>
</html>
