{{-- S40 · Tecnologías y versiones del proyecto. Recibe $tech = ['rows' => [...], 'unsupported' => n, 'expiring' => n, 'outdated' => n] y opcionalmente $title. --}}
@php
  $labels = \App\Support\Sbom\Technologies::STATUS;
  $colors = ['sin_soporte' => '#b91c1c', 'por_vencer' => '#b45309', 'desactualizada' => '#b45309', 'al_dia' => '#047857', 'sin_informacion' => '#6b7280'];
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
    <thead><tr><th>Tecnología</th><th>Versión usada</th><th>Última versión</th><th>Fin de soporte</th><th>Estado</th></tr></thead>
    <tbody>
    @foreach($tech['rows'] as $t)
      <tr>
        <td>{{ $t['name'] }} <span class="muted">({{ $t['kind'] }})</span></td>
        <td>{{ $t['version'] }}<br><span class="muted" style="font-size: 8.5px">{{ $t['source'] }}</span></td>
        <td>{{ $t['latest'] ?? '—' }}</td>
        <td>{{ !empty($t['eol']) && $t['eol'] !== 'vencido' ? \Illuminate\Support\Carbon::parse($t['eol'])->format('d/m/Y') : ($t['eol'] ?? '—') }}</td>
        <td><b style="color: {{ $colors[$t['status']] ?? '#374151' }}">{{ $labels[$t['status']] ?? $t['status'] }}</b><br><span class="muted" style="font-size: 8.5px">{{ $t['note'] }}</span></td>
      </tr>
    @endforeach
    </tbody>
  </table>
  <p class="muted" style="font-size: 8.5px">Fin de soporte según endoflife.date, consultado el {{ \Illuminate\Support\Carbon::parse($tech['checked_at'] ?? now())->format('d/m/Y') }}. Las vulnerabilidades conocidas de cada componente están en los hallazgos.</p>
@endif
