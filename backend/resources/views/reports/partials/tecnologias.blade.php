{{-- S40 · Tecnologías y versiones del proyecto. Recibe $tech = ['rows' => [...], 'unsupported' => n, 'expiring' => n, 'outdated' => n] y opcionalmente $title.
     S43 · Columna «Qué hacer» y sección «Recomendaciones» ordenada por prioridad. Las fotos de informes anteriores a S43 no
     traen esos datos: entonces no se muestran. --}}
@php
  $labels = \App\Support\Sbom\Technologies::STATUS;
  $colors = ['sin_soporte' => '#b91c1c', 'por_vencer' => '#b45309', 'desactualizada' => '#b45309', 'al_dia' => '#047857', 'sin_informacion' => '#6b7280'];
  $priorities = \App\Support\Sbom\Technologies::PRIORITY;
  $pcolors = ['urgente' => '#b91c1c', 'antes' => '#b45309', 'planificar' => '#1d4f91', 'revisar' => '#6b7280', 'ninguna' => '#047857'];
  $withAdvice = collect($tech['rows'] ?? [])->contains(fn ($t) => isset($t['action']));
@endphp
<h2>{{ $title ?? 'Tecnologías y versiones' }}</h2>
@if(($tech['unsupported'] ?? 0) + ($tech['expiring'] ?? 0) > 0)
  <div style="margin: 6px 0; padding: 8px 10px; border: 1px solid #fca5a5; background: #fef2f2; page-break-inside: avoid;">
    <b>Atención:</b>
    @if($tech['unsupported'] ?? 0){{ $tech['unsupported'] }} {{ $tech['unsupported'] === 1 ? 'tecnología ya no tiene' : 'tecnologías ya no tienen' }} soporte de seguridad (no reciben parches).@endif
    @if($tech['expiring'] ?? 0){{ $tech['expiring'] }} {{ $tech['expiring'] === 1 ? 'tiene' : 'tienen' }} el soporte por vencer en menos de 6 meses.@endif
    Conviene planificar la actualización.
  </div>
@endif
@if(empty($tech['rows']))
  <p class="muted">No se detectaron lenguajes ni frameworks conocidos: hace falta un escaneo con inventario de componentes o conectar el repositorio.</p>
@else
  <table class="data">
    <thead><tr><th>Tecnología</th><th>Versión usada</th><th>Última versión</th><th>Fin de soporte</th><th>Estado</th>@if($withAdvice)<th>Qué hacer</th>@endif</tr></thead>
    <tbody>
    @foreach($tech['rows'] as $t)
      <tr>
        <td>{{ $t['name'] }} <span class="muted">({{ $t['kind'] }})</span></td>
        <td>{{ $t['version'] }}<br><span class="muted" style="font-size: 8.5px">{{ $t['source'] }}</span></td>
        <td>{{ $t['latest'] ?? '—' }}</td>
        <td>{{ !empty($t['eol']) && $t['eol'] !== 'vencido' ? \Illuminate\Support\Carbon::parse($t['eol'])->format('d/m/Y') : ($t['eol'] ?? '—') }}</td>
        <td><b style="color: {{ $colors[$t['status']] ?? '#374151' }}">{{ $labels[$t['status']] ?? $t['status'] }}</b><br><span class="muted" style="font-size: 8.5px">{{ $t['note'] }}</span></td>
        @if($withAdvice)<td style="font-size: 8.5px"><b style="color: {{ $pcolors[$t['priority'] ?? ''] ?? '#374151' }}">{{ $priorities[$t['priority'] ?? ''] ?? '' }}</b><br>{{ $t['action'] ?? '' }}</td>@endif
      </tr>
    @endforeach
    </tbody>
  </table>
  @if(! empty($tech['recommendations']))
    <h3 style="margin-top: 10px">Recomendaciones</h3>
    <ol style="margin: 4px 0 6px 18px; padding: 0">
    @foreach($tech['recommendations'] as $t)
      <li style="margin-bottom: 3px; page-break-inside: avoid"><b style="color: {{ $pcolors[$t['priority']] ?? '#374151' }}">{{ $priorities[$t['priority']] ?? $t['priority'] }}</b>
        @if(! empty($t['deadline'])) · plazo {{ \Illuminate\Support\Carbon::parse($t['deadline'])->format('d/m/Y') }}@endif
        — <b>{{ $t['name'] }} {{ $t['version'] }}</b>: {{ $t['action'] }}</li>
    @endforeach
    </ol>
  @endif
  <p class="muted" style="font-size: 8.5px">Fin de soporte según endoflife.date, consultado el {{ \Illuminate\Support\Carbon::parse($tech['checked_at'] ?? now())->format('d/m/Y') }}. Las vulnerabilidades conocidas de cada componente están en los hallazgos.</p>
@endif
