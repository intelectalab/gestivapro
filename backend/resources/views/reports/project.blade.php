<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $s['title'] }}</title>
<style>
  @page { margin: 28px 30px 40px; size: A4 portrait; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1f2937; }
  h1 { font-size: 18px; color: {{ $color }}; margin: 0 0 4px; }
  h2 { font-size: 13px; color: {{ $color }}; margin: 16px 0 6px; border-bottom: 1px solid #e5e7eb; padding-bottom: 3px; page-break-after: avoid; }
  .muted { color: #6b7280; }
  .verdict { font-size: 13px; font-weight: bold; margin: 10px 0; padding: 8px 10px; background: #f3f4f6; border-left: 4px solid {{ $color }}; page-break-inside: avoid; }
  .warning { margin: 8px 0; padding: 8px 10px; border: 1px solid #f59e0b; background: #fffbeb; page-break-inside: avoid; }
  table { width: 100%; border-collapse: collapse; margin-top: 4px; page-break-inside: auto; table-layout: fixed; }
  td, th { word-wrap: break-word; }
  tr { page-break-inside: avoid; page-break-after: auto; }
  thead { display: table-header-group; }
  th, td { border: 1px solid #e5e7eb; padding: 4px 6px; text-align: left; vertical-align: top; }
  th { background: #f9fafb; }
  .head { width: 100%; page-break-inside: avoid; }
  .head td { border: 0; padding: 0; }
  .qr { width: 125px; text-align: right; }
  .foot { margin-top: 18px; font-size: 9px; color: #6b7280; page-break-inside: avoid; }
</style>
</head>
<body>
<table class="head"><tr>
  <td>
    <div class="muted">{{ $s['issuer'] }}</div>
    <h1>{{ $s['title'] }}</h1>
    <div class="muted">Emitido el {{ \Illuminate\Support\Carbon::parse($s['issued_at'])->format('d/m/Y H:i') }} por {{ $s['issued_by'] }} · vigente hasta el {{ \Illuminate\Support\Carbon::parse($s['valid_until'])->format('d/m/Y') }}</div>
    @if(!empty($s['version']))<div class="muted">Versión: {{ $s['version'] }}@if(!empty($s['commit'])) · commit {{ substr($s['commit'], 0, 7) }}@endif</div>@endif
  </td>
  <td class="qr"><img src="{{ $qr }}" width="100" height="100" alt="QR de verificación"><div class="muted" style="font-size:8px">Verificar en {{ $url }}</div></td>
</tr></table>

<div class="verdict">{{ $s['verdict'] }}</div>
@if(!empty($s['warning']))<div class="warning">{{ $s['warning'] }}</div>@endif

@if($s['kind'] === 'preparacion')
  <h2>Resumen de la matriz de controles</h2>
  <table>
    <tr>@foreach($results as $k => $label)<th>{{ $label }}</th>@endforeach</tr>
    <tr>@foreach($results as $k => $label)<td>{{ $s['counts'][$k] ?? 0 }}</td>@endforeach</tr>
  </table>
  <h2>Cobertura: cómo se evaluó</h2>
  <table>
    <tr>@foreach($methods as $k => $label)<th>{{ $label }}</th>@endforeach<th>No evaluado</th></tr>
    <tr>@foreach($methods as $k => $label)<td>{{ $s['by_method'][$k] ?? 0 }}</td>@endforeach<td>{{ $s['counts']['no_evaluado'] ?? 0 }}</td></tr>
  </table>
  <h2>Bloqueantes</h2>
  @if(empty($s['blockers']['controls']) && empty($s['blockers']['findings']) && empty($s['blockers']['expired_exceptions']))
    <p>Sin bloqueantes.</p>
  @else
    @if(!empty($s['blockers']['controls']))
      <p><b>Controles que no cumplen</b></p>
      <table><tr><th style="width: 18%">Control</th><th style="width: 82%">Requisito</th></tr>@foreach($s['blockers']['controls'] as $c)<tr><td>{{ $c['code'] }}</td><td>{{ $c['title'] }}</td></tr>@endforeach</table>
      @if(($s['blockers']['controls_total'] ?? 0) > count($s['blockers']['controls']))<p class="muted">Se muestran {{ count($s['blockers']['controls']) }} de {{ $s['blockers']['controls_total'] }}. Los demás están en la matriz de controles.</p>@endif
    @endif
    @if(!empty($s['blockers']['findings']))
      <p><b>Hallazgos críticos o altos abiertos</b></p>
      <table><tr><th style="width: 84%">Hallazgo</th><th style="width: 16%">Prioridad</th></tr>@foreach($s['blockers']['findings'] as $f)<tr><td>{{ $f['title'] }}</td><td>{{ $f['priority'] }}</td></tr>@endforeach</table>
      @if(($s['blockers']['findings_total'] ?? 0) > count($s['blockers']['findings']))<p class="muted">Se muestran {{ count($s['blockers']['findings']) }} de {{ $s['blockers']['findings_total'] }}. Los demás están en Seguridad › Hallazgos.</p>@endif
    @endif
    @if(!empty($s['blockers']['expired_exceptions']))
      <p><b>Excepciones vencidas</b></p>
      <table><tr><th>Control</th><th>Venció</th></tr>@foreach($s['blockers']['expired_exceptions'] as $e)<tr><td>{{ $e['control'] }}</td><td>{{ $e['expires_on'] }}</td></tr>@endforeach</table>
    @endif
  @endif
  <h2>Excepciones vigentes</h2>
  @if(empty($s['exceptions']))<p>Ninguna.</p>@else
  <table><tr><th style="width: 20%">Control</th><th style="width: 16%">Riesgo residual</th><th style="width: 14%">Vence</th><th style="width: 50%">Motivo</th></tr>@foreach($s['exceptions'] as $e)<tr><td>{{ $e['control'] }}</td><td>{{ $e['risk'] }}</td><td>{{ $e['expires_on'] }}</td><td>{{ $e['reason'] }}</td></tr>@endforeach</table>
  @endif
@else
  <h2>Indicadores de la versión</h2>
  <table>
    <tr><th>Indicador</th><th>Esta versión</th>@if(!empty($s['previous']))<th>Versión anterior ({{ $s['previous']['version'] }})</th>@endif</tr>
    <tr><td>Cobertura de criterios</td><td>{{ $s['coverage'] }} %</td>@if(!empty($s['previous']))<td>{{ $s['previous']['coverage'] }} %</td>@endif</tr>
    <tr><td>Pruebas (fallidas / total)</td><td>{{ $s['tests']['failed'] }} / {{ $s['tests']['total'] }}</td>@if(!empty($s['previous']))<td>{{ $s['previous']['tests']['failed'] }} / {{ $s['previous']['tests']['total'] }}</td>@endif</tr>
    <tr><td>Pasaron al reintentar · inestables</td><td>{{ $s['tests']['retried'] }} · {{ $s['tests']['flaky'] }}</td>@if(!empty($s['previous']))<td>—</td>@endif</tr>
    <tr><td>Hallazgos nuevos en la versión</td><td>{{ $s['findings']['new'] }}</td>@if(!empty($s['previous']))<td>{{ $s['previous']['findings_new'] }}</td>@endif</tr>
    <tr><td>Expedientes · aprobaciones</td><td>{{ $s['deliveries'] }} · {{ $s['approvals'] }}</td>@if(!empty($s['previous']))<td>—</td>@endif</tr>
    <tr><td>Fusionados sin aprobación</td><td>{{ $s['merged_unapproved'] }}</td>@if(!empty($s['previous']))<td>{{ $s['previous']['merged_unapproved'] }}</td>@endif</tr>
  </table>
  <h2>Defectos heredados (aparte)</h2>
  <p>Hallazgos abiertos detectados antes de esta versión: <b>{{ $s['findings']['inherited'] }}</b>. Se muestran aparte para no cargarle a esta versión el código heredado. Críticos abiertos en total: {{ $s['findings']['open_critical'] }}.</p>
  <h2>Excepciones</h2>
  @if(empty($s['exceptions']))<p>Ninguna.</p>@else
  <table><tr><th>Control</th><th>Riesgo residual</th><th>Estado</th></tr>@foreach($s['exceptions'] as $e)<tr><td>{{ $e['control'] }}</td><td>{{ $e['residual_risk'] }}</td><td>{{ $e['status'] }}</td></tr>@endforeach</table>
  @endif
@endif

@if(!empty($s['technologies']))
@include('reports.partials.tecnologias', ['tech' => $s['technologies']])
@endif

<div class="foot">Este PDF tiene una huella SHA-256 registrada. Escanea el QR para comprobar que es el original y que sigue vigente.</div>
</body>
</html>
