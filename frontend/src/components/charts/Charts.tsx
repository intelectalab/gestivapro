import { useEffect, useRef, useState, type ReactNode } from 'react'
import { toneColor } from './tones'
import './charts.css'

/**
 * Gráficos propios en SVG (S8-2), sin librería: barras (horizontales o verticales), línea (burndown
 * con línea ideal punteada) y anillo con leyenda. Todos tienen role="img" con su descripción, un
 * tooltip al pasar el mouse (o con el teclado) y «Ver datos» con la tabla, para no depender del color.
 */

export type Tone = 'critica' | 'alta' | 'media' | 'baja' | 'ok' | 'gris' | 'rojo' | 'ambar' | 'verde'
export type Datum = { label: string; value: number; max?: number; tone?: Tone | string }

const fmt = (n: number) => (Math.round(n * 10) / 10).toLocaleString('es-PE')

/** Ancho del contenedor para dibujar con medidas reales (los textos no se deforman). */
function useWidth(min = 260): [React.RefObject<HTMLDivElement | null>, number] {
  const ref = useRef<HTMLDivElement | null>(null)
  const [w, setW] = useState(min)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    const ro = new ResizeObserver(([e]) => setW(Math.max(min, Math.floor(e.contentRect.width))))
    ro.observe(el)
    return () => ro.disconnect()
  }, [min])
  return [ref, w]
}

function Tip({ tip }: { tip: { x: number; y: number; text: string } | null }) {
  return tip ? <div className="viz-tip" style={{ left: tip.x, top: tip.y }}>{tip.text}</div> : null
}

export function DataTable({ head, rows }: { head: string[]; rows: (string | number)[][] }) {
  return (
    <details className="viz-data">
      <summary>Ver datos</summary>
      <table>
        <thead><tr>{head.map((h) => <th key={h}>{h}</th>)}</tr></thead>
        <tbody>{rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j}>{c}</td>)}</tr>)}</tbody>
      </table>
    </details>
  )
}

function Empty({ children = 'Sin datos todavía.' }: { children?: ReactNode }) {
  return <div className="viz-empty">{children}</div>
}

/** Barras horizontales: una fila por elemento, etiqueta a la izquierda y valor al final. */
export function HBars({ data, unit = '', max, title, tones = false }: { data: Datum[]; unit?: string; max?: number; title: string; tones?: boolean }) {
  const [ref, w] = useWidth()
  const [tip, setTip] = useState<{ x: number; y: number; text: string } | null>(null)
  if (!data.length) return <Empty />
  const labelW = Math.min(240, Math.round(w * 0.4))
  const valueW = 64
  const plotW = Math.max(40, w - labelW - valueW)
  const top = Math.max(1, max ?? Math.max(...data.map((d) => Math.max(d.value, d.max ?? 0))))
  const row = 26
  const h = data.length * row
  const short = (s: string) => (s.length * 7.2 > labelW - 8 ? s.slice(0, Math.max(4, Math.floor((labelW - 8) / 7.2) - 1)) + '…' : s)
  return (
    <div className="viz" ref={ref}>
      <svg viewBox={`0 0 ${w} ${h}`} role="img" aria-label={`${title}: ${data.map((d) => `${d.label} ${fmt(d.value)}${unit ? ' ' + unit : ''}`).join(', ')}`}>
        {data.map((d, i) => {
          const y = i * row + 5
          const bw = Math.max(d.value > 0 ? 3 : 0, (d.value / top) * plotW)
          const cap = d.max ? (d.max / top) * plotW : null
          const over = d.max !== undefined && d.value > d.max
          return (
            <g key={d.label + i}>
              <text x={0} y={y + 11} className="viz-label"><title>{d.label}</title>{short(d.label)}</text>
              <rect x={labelW} y={y + 1} width={plotW} height={14} rx={4} fill="var(--viz-grid)" />
              <rect className="viz-bar" tabIndex={0} x={labelW} y={y + 1} width={bw} height={14} rx={4} fill={over ? 'var(--viz-crit)' : tones ? toneColor(d.tone) : 'var(--viz-1)'}
                onMouseMove={(e) => setTip({ x: e.nativeEvent.offsetX, y: e.nativeEvent.offsetY, text: `${d.label}: ${fmt(d.value)}${unit ? ' ' + unit : ''}${d.max ? ` de ${fmt(d.max)}` : ''}` })}
                onFocus={() => setTip({ x: labelW + bw, y, text: `${d.label}: ${fmt(d.value)}${unit ? ' ' + unit : ''}` })} onMouseLeave={() => setTip(null)} onBlur={() => setTip(null)} />
              {cap !== null && <line x1={labelW + cap} x2={labelW + cap} y1={y - 1} y2={y + 17} stroke="var(--text-muted)" strokeWidth={2} strokeDasharray="3 2" />}
              <text x={labelW + plotW + 8} y={y + 12} className="viz-value">{fmt(d.value)}{unit === '%' ? '%' : ''}{d.max ? ` / ${fmt(d.max)}` : ''}</text>
            </g>
          )
        })}
      </svg>
      <Tip tip={tip} />
      <DataTable head={['Elemento', `Valor${unit ? ` (${unit})` : ''}`, ...(data.some((d) => d.max) ? ['Capacidad'] : [])]} rows={data.map((d) => [d.label, fmt(d.value), ...(data.some((x) => x.max) ? [d.max !== undefined ? fmt(d.max) : '—'] : [])])} />
    </div>
  )
}

/** Barras verticales (por ejemplo, velocidad por sprint). */
export function VBars({ data, unit = '', title }: { data: Datum[]; unit?: string; title: string }) {
  const [ref, w] = useWidth()
  const [tip, setTip] = useState<{ x: number; y: number; text: string } | null>(null)
  if (!data.length) return <Empty />
  const h = 190
  const pad = { l: 34, r: 8, t: 18, b: 34 }
  const plotW = w - pad.l - pad.r
  const plotH = h - pad.t - pad.b
  const top = Math.max(1, ...data.map((d) => d.value))
  const step = plotW / data.length
  const bw = Math.min(44, step * 0.6)
  const ticks = [0, Math.round(top / 2), top]
  return (
    <div className="viz" ref={ref}>
      <svg viewBox={`0 0 ${w} ${h}`} role="img" aria-label={`${title}: ${data.map((d) => `${d.label} ${fmt(d.value)} ${unit}`).join(', ')}`}>
        {ticks.map((t) => {
          const y = pad.t + plotH - (t / top) * plotH
          return <g key={t}><line x1={pad.l} x2={w - pad.r} y1={y} y2={y} stroke="var(--viz-grid)" /><text x={pad.l - 6} y={y + 4} textAnchor="end">{t}</text></g>
        })}
        {data.map((d, i) => {
          const bh = (d.value / top) * plotH
          const x = pad.l + i * step + (step - bw) / 2
          const y = pad.t + plotH - bh
          return (
            <g key={d.label + i}>
              <path className="viz-bar" tabIndex={0} d={`M${x},${pad.t + plotH} V${y + Math.min(4, bh)} Q${x},${y} ${x + Math.min(4, bw / 2)},${y} H${x + bw - Math.min(4, bw / 2)} Q${x + bw},${y} ${x + bw},${y + Math.min(4, bh)} V${pad.t + plotH} Z`} fill={toneColor(d.tone)}
                onMouseMove={(e) => setTip({ x: e.nativeEvent.offsetX, y: e.nativeEvent.offsetY, text: `${d.label}: ${fmt(d.value)} ${unit}` })} onFocus={() => setTip({ x: x + bw / 2, y, text: `${d.label}: ${fmt(d.value)} ${unit}` })} onMouseLeave={() => setTip(null)} onBlur={() => setTip(null)} />
              <text x={x + bw / 2} y={y - 5} textAnchor="middle" className="viz-value">{fmt(d.value)}</text>
              <text x={pad.l + i * step + step / 2} y={h - 14} textAnchor="middle" className="viz-label">{d.label.length > Math.floor(step / 6.5) ? d.label.slice(0, Math.max(3, Math.floor(step / 6.5) - 1)) + '…' : d.label}</text>
            </g>
          )
        })}
      </svg>
      <Tip tip={tip} />
      <DataTable head={['Elemento', `Valor (${unit || 'n'})`]} rows={data.map((d) => [d.label, fmt(d.value)])} />
    </div>
  )
}

export type BurnPoint = { day: string; remaining: number; ideal: number }

/** Burndown: puntos que faltan cada día (línea) frente a la línea ideal (punteada). Un solo eje. */
export function Burndown({ days, total, title = 'Burndown' }: { days: BurnPoint[]; total: number; title?: string }) {
  const [ref, w] = useWidth()
  const [hover, setHover] = useState<number | null>(null)
  if (!days.length) return <Empty>El sprint todavía no empieza.</Empty>
  const h = 210
  const pad = { l: 34, r: 12, t: 14, b: 30 }
  const plotW = w - pad.l - pad.r
  const plotH = h - pad.t - pad.b
  const top = Math.max(1, total, ...days.map((d) => d.remaining))
  const n = Math.max(1, days.length - 1)
  const x = (i: number) => pad.l + (i / n) * plotW
  const y = (v: number) => pad.t + plotH - (v / top) * plotH
  const line = (key: 'remaining' | 'ideal') => days.map((d, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(d[key]).toFixed(1)}`).join(' ')
  const ddmm = (s: string) => `${s.slice(8, 10)}/${s.slice(5, 7)}`
  const labelEvery = Math.max(1, Math.ceil(days.length / Math.max(2, Math.floor(plotW / 56))))
  const last = days[days.length - 1]
  return (
    <div className="viz" ref={ref}>
      <svg viewBox={`0 0 ${w} ${h}`} role="img" aria-label={`${title}: empieza con ${total} puntos; al ${ddmm(last.day)} faltan ${last.remaining}`}
        onMouseMove={(e) => setHover(Math.max(0, Math.min(days.length - 1, Math.round(((e.nativeEvent.offsetX - pad.l) / plotW) * n))))} onMouseLeave={() => setHover(null)}>
        {[0, Math.round(top / 2), top].map((t) => <g key={t}><line x1={pad.l} x2={w - pad.r} y1={y(t)} y2={y(t)} stroke="var(--viz-grid)" /><text x={pad.l - 6} y={y(t) + 4} textAnchor="end">{t}</text></g>)}
        {days.map((d, i) => (i % labelEvery === 0 || i === days.length - 1 ? <text key={d.day} x={x(i)} y={h - 10} textAnchor="middle">{ddmm(d.day)}</text> : null))}
        <path d={line('ideal')} fill="none" stroke="var(--viz-ideal)" strokeWidth={2} strokeDasharray="5 4" />
        <path d={line('remaining')} fill="none" stroke="var(--viz-1)" strokeWidth={2} strokeLinejoin="round" />
        <circle cx={x(days.length - 1)} cy={y(last.remaining)} r={4} fill="var(--viz-1)" stroke="var(--surface)" strokeWidth={2} />
        {hover !== null && (
          <g>
            <line x1={x(hover)} x2={x(hover)} y1={pad.t} y2={pad.t + plotH} stroke="var(--border-strong)" />
            <circle cx={x(hover)} cy={y(days[hover].remaining)} r={4} fill="var(--viz-1)" stroke="var(--surface)" strokeWidth={2} />
          </g>
        )}
      </svg>
      {hover !== null && <div className="viz-tip" style={{ left: x(hover), top: y(days[hover].remaining) }}>{ddmm(days[hover].day)} · faltan {days[hover].remaining} pts (ideal {fmt(days[hover].ideal)})</div>}
      <div className="viz-legend"><span><i style={{ background: 'var(--viz-1)' }} />Puntos que faltan</span><span><i style={{ background: 'var(--viz-ideal)' }} />Ideal</span></div>
      <DataTable head={['Día', 'Faltan', 'Ideal']} rows={days.map((d) => [ddmm(d.day), d.remaining, fmt(d.ideal)])} />
    </div>
  )
}

/** Anillo con leyenda (prioridades, semáforo, plazos). Separación de 2 px entre segmentos. */
export function Donut({ data, title, center }: { data: Datum[]; title: string; center?: string }) {
  const [tip, setTip] = useState<{ x: number; y: number; text: string } | null>(null)
  const total = data.reduce((s, d) => s + d.value, 0)
  const size = 150
  const r = 58
  const stroke = 18
  const c = 2 * Math.PI * r
  let offset = 0
  return (
    <div className="viz" style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: 18 }}>
      <svg viewBox={`0 0 ${size} ${size}`} style={{ width: size, flex: 'none' }} role="img" aria-label={`${title}: ${data.map((d) => `${d.label} ${d.value}`).join(', ')}`}>
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="var(--viz-grid)" strokeWidth={stroke} />
        {total > 0 && data.filter((d) => d.value > 0).map((d) => {
          const len = (d.value / total) * c
          const gap = data.filter((x) => x.value > 0).length > 1 ? 2 : 0
          const seg = (
            <circle key={d.label} className="viz-bar" tabIndex={0} cx={size / 2} cy={size / 2} r={r} fill="none" stroke={toneColor(d.tone)} strokeWidth={stroke}
              strokeDasharray={`${Math.max(0, len - gap)} ${c - Math.max(0, len - gap)}`} strokeDashoffset={-offset} transform={`rotate(-90 ${size / 2} ${size / 2})`}
              onMouseMove={(e) => setTip({ x: e.nativeEvent.offsetX, y: e.nativeEvent.offsetY, text: `${d.label}: ${d.value} (${Math.round((100 * d.value) / total)} %)` })} onFocus={() => setTip({ x: size / 2, y: 20, text: `${d.label}: ${d.value}` })} onMouseLeave={() => setTip(null)} onBlur={() => setTip(null)} />
          )
          offset += len
          return seg
        })}
        <text x={size / 2} y={size / 2 + 2} textAnchor="middle" className="viz-value" style={{ fontSize: 22 }}>{center ?? total}</text>
        <text x={size / 2} y={size / 2 + 20} textAnchor="middle">total</text>
      </svg>
      <div className="viz-legend" style={{ flexDirection: 'column', margin: 0 }}>
        {data.map((d) => <span key={d.label}><i style={{ background: toneColor(d.tone) }} />{d.label}: <b>{d.value}</b></span>)}
      </div>
      <Tip tip={tip} />
    </div>
  )
}
