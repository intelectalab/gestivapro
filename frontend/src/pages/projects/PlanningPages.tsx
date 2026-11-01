import { useEffect, useMemo, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react'
import { Link } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { IssuePicker } from './IssuePlanning'
import { notifyIssuesChanged } from './projectHooks'
import { ProjectShell } from './ProjectRoute'
import './planning.css'

// ---------- Fechas (días enteros, sin zona horaria) ----------

const DAY = 86_400_000
const toDay = (iso: string) => Math.round(Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10)) / DAY)
const toIso = (day: number) => new Date(day * DAY).toISOString().slice(0, 10)
const todayIso = () => new Date().toLocaleDateString('en-CA')
const fmt = (iso: string, opts: Intl.DateTimeFormatOptions = { day: '2-digit', month: '2-digit' }) => new Date(iso + 'T12:00:00').toLocaleDateString('es-PE', opts)
const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']

// ---------- Gantt ----------

type GanttIssue = { id: number; number: number; key: string; title: string; start_on: string | null; due_on: string | null; done: boolean; status: string | null; assignee: string | null; sprint_id: number | null; version_id: number | null; type: { key: string; name: string; color: string } | null }
type GanttData = {
  sprints: { id: number; name: string; start_on: string | null; end_on: string | null; status: string }[]
  versions: { id: number; name: string; release_on: string | null; status: string }[]
  issues: GanttIssue[]
  undated: GanttIssue[]
  dependencies: { id: number; from: number; to: number; conflict: boolean }[]
  can_edit: boolean
}
type Drag = { id: number; mode: 'move' | 'start' | 'end'; x0: number; delta: number }
const ROW = 34

/** Proyecto · Gantt: sprints, entregas e incidencias con fechas; se arrastra para mover o alargar (S6-1). */
export function GanttPage() {
  const { project } = useProject()
  const { data, reload } = useApi<GanttData>(`/proyectos/${project.key}/gantt`)
  const [zoom, setZoom] = useState<'semana' | 'mes'>('semana')
  const [drag, setDrag] = useState<Drag | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [dating, setDating] = useState<GanttIssue | null>(null)
  const dragRef = useRef<Drag | null>(null)
  const scrollRef = useRef<HTMLDivElement | null>(null)
  const px = zoom === 'semana' ? 26 : 9

  const layout = useMemo(() => {
    if (!data) return null
    const days: number[] = [toDay(todayIso())]
    data.sprints.forEach((s) => { if (s.start_on) days.push(toDay(s.start_on)); if (s.end_on) days.push(toDay(s.end_on)) })
    data.versions.forEach((v) => v.release_on && v.status !== 'liberada' && days.push(toDay(v.release_on)))
    data.issues.forEach((i) => { days.push(toDay(i.start_on!)); days.push(toDay(i.due_on!)) })
    let start = Math.min(...days) - 3
    start -= (new Date(start * DAY).getUTCDay() + 6) % 7 // lunes
    const end = Math.max(...days) + 10
    return { start, end, width: (end - start + 1) * px }
  }, [data, px])

  // Al abrir (o cambiar la escala), el cronograma se ubica en la semana actual.
  useEffect(() => {
    if (layout && scrollRef.current) scrollRef.current.scrollLeft = Math.max(0, (toDay(todayIso()) - layout.start - 7) * px)
  }, [layout, px])

  if (!data || !layout) return <ProjectShell title="Gantt"><p className="muted">Cargando…</p></ProjectShell>

  const x = (iso: string) => (toDay(iso) - layout.start) * px
  const rows: { kind: 'sprint' | 'version' | 'issue' | 'head'; label: string; key: string; item?: GanttIssue; s?: GanttData['sprints'][number]; v?: GanttData['versions'][number] }[] = []
  const sprints = data.sprints.filter((s) => s.start_on && s.end_on)
  const versions = data.versions.filter((v) => v.release_on && toDay(v.release_on) >= layout.start)
  if (sprints.length || versions.length) rows.push({ kind: 'head', label: 'Sprints y entregas', key: 'h1' })
  sprints.forEach((s) => rows.push({ kind: 'sprint', label: s.name, key: `s${s.id}`, s }))
  versions.forEach((v) => rows.push({ kind: 'version', label: `Entrega ${v.name}`, key: `v${v.id}`, v }))
  rows.push({ kind: 'head', label: 'Incidencias', key: 'h2' })
  data.issues.forEach((i) => rows.push({ kind: 'issue', label: `${i.key} ${i.title}`, key: `i${i.id}`, item: i }))
  const rowIndex = new Map(rows.map((r, n) => [r.key, n]))

  // Fechas de una incidencia mientras se arrastra.
  const shown = (i: GanttIssue) => {
    let s = toDay(i.start_on!)
    let e = toDay(i.due_on!)
    if (drag?.id === i.id) {
      if (drag.mode === 'move') { s += drag.delta; e += drag.delta }
      if (drag.mode === 'start') s = Math.min(e, s + drag.delta)
      if (drag.mode === 'end') e = Math.max(s, e + drag.delta)
    }
    return { s, e }
  }

  const begin = (ev: ReactPointerEvent, i: GanttIssue, mode: Drag['mode']) => {
    if (!data.can_edit) return
    ev.preventDefault()
    ev.stopPropagation()
    ;(ev.target as Element).setPointerCapture?.(ev.pointerId)
    const d = { id: i.id, mode, x0: ev.clientX, delta: 0 }
    dragRef.current = d
    setDrag(d)
  }
  const moveDrag = (ev: ReactPointerEvent) => {
    const d = dragRef.current
    if (!d) return
    const delta = Math.round((ev.clientX - d.x0) / px)
    if (delta !== d.delta) { dragRef.current = { ...d, delta }; setDrag(dragRef.current) }
  }
  const endDrag = async () => {
    const d = dragRef.current
    dragRef.current = null
    if (!d) return
    const issue = data.issues.find((i) => i.id === d.id)
    if (!issue || d.delta === 0) { setDrag(null); return }
    const { s, e } = shown(issue)
    try {
      await api.patch(`/proyectos/${project.key}/incidencias/${issue.number}`, { start_on: toIso(s), due_on: toIso(e) })
      await reload()
      notifyIssuesChanged()
      setToast(`${issue.key}: del ${fmt(toIso(s))} al ${fmt(toIso(e))}.`)
    } catch (err) {
      setToast(readError(err).message)
    }
    setDrag(null)
  }

  // Encabezado: meses y semanas (o días con zoom semana).
  const ticks: { left: number; label: string; month?: boolean }[] = []
  for (let d = layout.start; d <= layout.end; d++) {
    const date = new Date(d * DAY)
    if (date.getUTCDate() === 1 || d === layout.start) ticks.push({ left: (d - layout.start) * px, label: `${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}`, month: true })
    if (date.getUTCDay() === 1) ticks.push({ left: (d - layout.start) * px, label: zoom === 'semana' ? `${date.getUTCDate()}` : `${date.getUTCDate()}/${date.getUTCMonth() + 1}` })
  }
  const todayX = x(todayIso())
  const barY = (key: string) => (rowIndex.get(key) ?? 0) * ROW + ROW / 2

  return (
    <ProjectShell title="Gantt">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Cronograma con dependencias. La entrega queda bloqueada si el Estándar mínimo no está completo (<Link to={`/proyectos/${project.key}/entrega`}>ver Entrega</Link>).
        {data.can_edit ? ' Arrastra una barra para moverla o su borde para alargarla.' : ''}
      </p>
      <Card title="Cronograma">
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <div className="seg" role="group" aria-label="Escala">
            <button type="button" className={zoom === 'semana' ? 'on' : ''} onClick={() => setZoom('semana')}>Días</button>
            <button type="button" className={zoom === 'mes' ? 'on' : ''} onClick={() => setZoom('mes')}>Semanas</button>
          </div>
          <span className="gantt-legend"><i className="lg-sprint" /> Sprint <i className="lg-issue" /> Incidencia <i className="lg-done" /> Terminada <i className="lg-dep" /> Dependencia en conflicto <span className="lg-diamond">◆</span> Entrega</span>
        </div>
        {rows.length <= 2 && data.issues.length === 0 ? (
          <EmptyState title="Todavía no hay incidencias con fechas"><p className="muted">Ponle inicio y vencimiento a las incidencias (abajo o en su ficha).</p></EmptyState>
        ) : (
          <div className="gantt" onPointerMove={moveDrag} onPointerUp={() => void endDrag()} onPointerCancel={() => { dragRef.current = null; setDrag(null) }}>
            <div className="gantt-labels">
              <div className="gantt-corner" />
              {rows.map((r) => (
                <div key={r.key} className={`gantt-label ${r.kind}`} title={r.label}>
                  {r.kind === 'issue' && r.item ? <Link to={`/proyectos/${project.key}/incidencias/${r.item.number}`}>{r.item.key}</Link> : null}
                  <span>{r.kind === 'issue' && r.item ? ` ${r.item.title}` : r.label}</span>
                </div>
              ))}
            </div>
            <div className="gantt-scroll" ref={scrollRef}>
              <div style={{ width: layout.width, position: 'relative' }}>
                <div className="gantt-head">
                  {ticks.map((t, n) => <span key={n} className={t.month ? 'gm' : 'gw'} style={{ left: t.left }}>{t.label}</span>)}
                </div>
                <div className="gantt-body" style={{ height: rows.length * ROW }}>
                  {ticks.filter((t) => !t.month).map((t, n) => <span key={n} className="gantt-grid" style={{ left: t.left }} />)}
                  <span className="gantt-today" style={{ left: todayX }} title="Hoy" />
                  {rows.map((r, n) => {
                    const top = n * ROW
                    if (r.kind === 'head') return <div key={r.key} className="gantt-row head" style={{ top }} />
                    if (r.kind === 'sprint' && r.s) return <div key={r.key} className="gantt-bar sprint" style={{ top: top + 9, left: x(r.s.start_on!), width: (toDay(r.s.end_on!) - toDay(r.s.start_on!) + 1) * px }} title={`${r.s.name}: ${fmt(r.s.start_on!)} – ${fmt(r.s.end_on!)}`} />
                    if (r.kind === 'version' && r.v) return <span key={r.key} className={`gantt-diamond ${r.v.status === 'liberada' ? 'ok' : ''}`} style={{ top: top + 7, left: x(r.v.release_on!) - 8 }} title={`Entrega ${r.v.name}: ${fmt(r.v.release_on!)}`}>◆</span>
                    if (r.item) {
                      const { s, e } = shown(r.item)
                      return (
                        <div key={r.key} className={`gantt-bar issue ${r.item.done ? 'done' : ''} ${data.can_edit ? 'editable' : ''} ${drag?.id === r.item.id ? 'dragging' : ''}`} style={{ top: top + 8, left: (s - layout.start) * px, width: (e - s + 1) * px }}
                          title={`${r.item.key}: ${fmt(toIso(s))} – ${fmt(toIso(e))}${r.item.assignee ? ` · ${r.item.assignee}` : ''}`}
                          onPointerDown={(ev) => begin(ev, r.item!, 'move')} aria-label={`${r.item.key} del ${fmt(toIso(s))} al ${fmt(toIso(e))}`}>
                          {data.can_edit && <span className="gh gh-l" onPointerDown={(ev) => begin(ev, r.item!, 'start')} />}
                          <span className="gantt-bar-text">{r.item.assignee ?? ''}</span>
                          {data.can_edit && <span className="gh gh-r" onPointerDown={(ev) => begin(ev, r.item!, 'end')} />}
                        </div>
                      )
                    }
                    return null
                  })}
                  <svg className="gantt-deps" width={layout.width} height={rows.length * ROW} aria-hidden>
                    {data.dependencies.map((d) => {
                      const a = data.issues.find((i) => i.id === d.from)
                      const b = data.issues.find((i) => i.id === d.to)
                      if (!a || !b) return null
                      const ax = (shown(a).e - layout.start + 1) * px
                      const bx = (shown(b).s - layout.start) * px
                      const ay = barY(`i${a.id}`)
                      const by = barY(`i${b.id}`)
                      const mid = Math.max(ax + 8, bx - 8)
                      return <path key={d.id} className={d.conflict ? 'conflict' : ''} d={`M${ax},${ay} H${mid} V${by} H${bx}`} markerEnd="url(#arrow)" />
                    })}
                    <defs><marker id="arrow" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto"><path d="M0,0 L8,4 L0,8 z" fill="currentColor" /></marker></defs>
                  </svg>
                </div>
              </div>
            </div>
          </div>
        )}
      </Card>
      {data.undated.length > 0 && (
        <Card title={`Sin fechas (${data.undated.length})`}>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Incidencia</th><th>Estado</th><th>Responsable</th><th /></tr></thead>
              <tbody>
                {data.undated.map((i) => (
                  <tr key={i.id}>
                    <td className="tt"><Link to={`/proyectos/${project.key}/incidencias/${i.number}`}>{i.key}</Link> {i.title}</td>
                    <td>{i.status}</td>
                    <td>{i.assignee ?? '—'}</td>
                    <td>{data.can_edit && <Button small onClick={() => setDating(i)}>Poner fechas</Button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
      {dating && <DatesModal issue={dating} onClose={() => setDating(null)} onDone={async (m) => { setDating(null); setToast(m); notifyIssuesChanged(); await reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function DatesModal({ issue, onClose, onDone }: { issue: GanttIssue; onClose: () => void; onDone: (message: string) => Promise<void> }) {
  const { project } = useProject()
  const [v, setV] = useState({ start_on: issue.start_on ?? todayIso(), due_on: issue.due_on ?? toIso(toDay(todayIso()) + 4) })
  const [error, setError] = useState<string | null>(null)
  return (
    <Modal title={`Fechas de ${issue.key}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={async () => { try { await api.patch(`/proyectos/${project.key}/incidencias/${issue.number}`, v); await onDone(`${issue.key} ya está en el Gantt.`) } catch (e) { setError(readError(e).message) } }}>Guardar</Button></>}>
      <p className="muted" style={{ margin: 0 }}>{issue.title}</p>
      <TextField label="Inicio" type="date" value={v.start_on} onChange={(e) => setV({ ...v, start_on: e.target.value })} />
      <TextField label="Vence" type="date" value={v.due_on} onChange={(e) => setV({ ...v, due_on: e.target.value })} />
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

// ---------- Calendario ----------

export type CalEvent = { date: string; kind: 'incidencia' | 'entrega' | 'sprint' | 'plazo'; title: string; link: string; done: boolean; late: boolean }
const KIND: Record<CalEvent['kind'], string> = { incidencia: 'Vencimiento', entrega: 'Entrega', sprint: 'Fin de sprint', plazo: 'Plazo de hallazgo' }

/** Calendario de 2 semanas o de un mes (lo usa el proyecto y la organización). */
export function CalendarView({ url, intro }: { url: string; intro: string }) {
  const [view, setView] = useState<'2s' | 'mes'>('2s')
  const [anchor, setAnchor] = useState(() => todayIso())
  const range = useMemo(() => {
    const a = toDay(anchor)
    if (view === '2s') {
      const start = a - ((new Date(a * DAY).getUTCDay() + 6) % 7)
      return { from: start, to: start + 13 }
    }
    const d = new Date(a * DAY)
    const first = toDay(`${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}-01`)
    const start = first - ((new Date(first * DAY).getUTCDay() + 6) % 7)
    const nextMonth = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1)).getTime() / DAY
    const end = nextMonth - 1 + (6 - ((new Date((nextMonth - 1) * DAY).getUTCDay() + 6) % 7))
    return { from: start, to: end }
  }, [anchor, view])
  const { data } = useApi<{ events: CalEvent[] }>(`${url}${url.includes('?') ? '&' : '?'}from=${toIso(range.from)}&to=${toIso(range.to)}`)
  const byDay = new Map<string, CalEvent[]>()
  data?.events.forEach((e) => byDay.set(e.date, [...(byDay.get(e.date) ?? []), e]))
  const step = (n: number) => {
    const d = new Date(toDay(anchor) * DAY)
    setAnchor(view === '2s' ? toIso(toDay(anchor) + 14 * n) : toIso(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 1) / DAY))
  }
  const month = new Date(toDay(anchor) * DAY)
  const title = view === 'mes' ? `${MONTHS[month.getUTCMonth()]} de ${month.getUTCFullYear()}` : `${fmt(toIso(range.from), { day: 'numeric', month: 'long' })} – ${fmt(toIso(range.to), { day: 'numeric', month: 'long' })}`
  const today = todayIso()

  return (
    <>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>{intro}</p>
      <Card>
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <h2 style={{ margin: 0, fontSize: 17, flex: '1 1 200px' }}>{title.charAt(0).toUpperCase() + title.slice(1)}</h2>
          <Button small onClick={() => step(-1)} aria-label="Anterior">‹</Button>
          <Button small onClick={() => setAnchor(todayIso())}>Hoy</Button>
          <Button small onClick={() => step(1)} aria-label="Siguiente">›</Button>
          <div className="seg" role="group" aria-label="Vista">
            <button type="button" className={view === '2s' ? 'on' : ''} onClick={() => setView('2s')}>2 semanas</button>
            <button type="button" className={view === 'mes' ? 'on' : ''} onClick={() => setView('mes')}>Mes</button>
          </div>
        </div>
        <div className="cal-legend">{(Object.keys(KIND) as CalEvent['kind'][]).map((k) => <span key={k}><i className={`ev-${k}`} /> {KIND[k]}</span>)}</div>
        <div className="cal">
          {['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'].map((d) => <div key={d} className="cal-dow">{d}</div>)}
          {Array.from({ length: range.to - range.from + 1 }, (_, n) => {
            const iso = toIso(range.from + n)
            const outside = view === 'mes' && new Date(iso + 'T12:00:00').getMonth() !== month.getUTCMonth()
            const events = byDay.get(iso) ?? []
            return (
              <div key={iso} className={`cal-day${iso === today ? ' today' : ''}${outside ? ' out' : ''}`}>
                <span className="cal-num">{+iso.slice(8, 10)}</span>
                {events.map((e, k) => <Link key={k} to={e.link} className={`cal-ev ev-${e.kind}${e.late ? ' late' : ''}${e.done ? ' done' : ''}`} title={`${KIND[e.kind]}: ${e.title}`}>{e.title}</Link>)}
              </div>
            )
          })}
        </div>
        {data && data.events.length === 0 && <p className="muted" style={{ margin: 0 }}>Nada en estas fechas.</p>}
      </Card>
    </>
  )
}

export function ProjectCalendarPage() {
  const { project } = useProject()
  return <ProjectShell title="Calendario"><CalendarView url={`/proyectos/${project.key}/calendario`} intro="Vencimientos, entregas, fin de sprints y plazos de corrección de hallazgos." /></ProjectShell>
}

// ---------- Dependencias ----------

type DepIssue = { number: number; key: string; title: string; status: string | null; done: boolean; start_on: string | null; due_on: string | null }
type DepsData = {
  links: { id: number; blocker: DepIssue; blocked: DepIssue; conflict: boolean; conflict_text: string | null }[]
  chain: { issue: DepIssue; finding: { id: number; title: string }; points: string[]; version: string | null }[]
  version: { name: string } | null
  block_closing_blocked: boolean
  can_edit: boolean
}

/** Proyecto · Dependencias: qué incidencia bloquea a cuál y la cadena hasta la entrega (S6-2). */
export function DependenciesPage() {
  const { project } = useProject()
  const { data, reload } = useApi<DepsData>(`/proyectos/${project.key}/dependencias`)
  const [pick, setPick] = useState({ blocker: '', blocked: '' })
  const [toast, setToast] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const issueLink = (i: DepIssue) => <Link to={`/proyectos/${project.key}/incidencias/${i.number}`} className={`dep-node${i.done ? ' done' : ''}`} title={i.status ?? ''}>{i.key} <span>{i.title}</span></Link>

  return (
    <ProjectShell title="Dependencias">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Qué incidencia bloquea a cuál. {data?.block_closing_blocked ? 'En este proyecto no se puede cerrar una incidencia mientras otra abierta la bloquee.' : 'Las dependencias avisan, pero no impiden cerrar (se cambia en Configuración del proyecto).'}
      </p>
      {data && data.chain.length > 0 && (
        <Card title={`Cadena de la entrega ${data.version?.name ?? ''}`}>
          {data.chain.map((c, n) => (
            <div key={n} className="dep-chain">
              {issueLink(c.issue)}
              <span className="dep-arrow">bloquea a</span>
              <Link className="dep-node" to={`/proyectos/${project.key}/seguridad/hallazgos/${c.finding.id}`}>Hallazgo #{c.finding.id} <span>{c.finding.title}</span></Link>
              <span className="dep-arrow">→</span>
              {c.points.map((p) => <Chip key={p} tone="crit">Punto {p}</Chip>)}
              <span className="dep-arrow">→</span>
              <Link className="dep-node" to={`/proyectos/${project.key}/entrega`}>Entrega {c.version ?? ''}</Link>
            </div>
          ))}
        </Card>
      )}
      <Card title="Dependencias entre incidencias">
        {!data ? <p className="muted">Cargando…</p> : data.links.length === 0 ? <p className="muted" style={{ margin: 0 }}>Todavía no hay dependencias.</p> : data.links.map((l) => (
          <div key={l.id} className="dep-chain">
            {issueLink(l.blocker)}
            <span className="dep-arrow">bloquea a</span>
            {issueLink(l.blocked)}
            {l.conflict && <Chip tone="crit">Conflicto de fechas</Chip>}
            <span style={{ flex: 1 }} />
            {data.can_edit && <Button small onClick={async () => { try { const r = await api.delete<{ message: string }>(`/proyectos/${project.key}/dependencias/${l.id}`); setToast(r.data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>Quitar</Button>}
            {l.conflict_text && <div className="dep-warn" style={{ flexBasis: '100%' }}>{l.conflict_text}</div>}
          </div>
        ))}
        {data?.can_edit && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
            <div style={{ flex: '1 1 220px' }}><IssuePicker label="Esta incidencia" value={pick.blocker} onChange={(v) => setPick({ ...pick, blocker: v })} /></div>
            <span className="muted">bloquea a</span>
            <div style={{ flex: '1 1 220px' }}><IssuePicker label="Esta otra" value={pick.blocked} onChange={(v) => setPick({ ...pick, blocked: v })} exclude={pick.blocker ? [Number(pick.blocker)] : []} /></div>
            <Button variant="primary" disabled={!pick.blocker || !pick.blocked} onClick={async () => { setError(null); try { const r = await api.post<{ message: string }>(`/proyectos/${project.key}/dependencias`, { blocker: Number(pick.blocker), blocked: Number(pick.blocked) }); setPick({ blocker: '', blocked: '' }); setToast(r.data.message); await reload() } catch (e) { setError(readError(e).message) } }}>Agregar</Button>
          </div>
        )}
        {error && <Notice>{error}</Notice>}
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

// ---------- Carga del sprint ----------

type LoadData = { sprint: { id: number; name: string; start_on: string | null; end_on: string | null } | null; rows: { member_id: number; user_id: number; name: string; role: string | null; points: number; issues: number; capacity: number | null }[]; unassigned_points: number; can_manage: boolean }

/** Proyecto · Carga de trabajo: puntos del sprint por persona frente a su capacidad (S6-4). */
export function ProjectWorkloadPage() {
  const { project } = useProject()
  const { data, reload } = useApi<LoadData>(`/proyectos/${project.key}/carga`)
  const [toast, setToast] = useState<string | null>(null)
  const save = async (memberId: number, value: string) => {
    try {
      const r = await api.put<{ message: string }>(`/proyectos/${project.key}/carga/${memberId}`, { capacity_points: value === '' ? null : Number(value) })
      setToast(r.data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  return (
    <ProjectShell title="Carga de trabajo">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Carga del equipo de este proyecto en el sprint actual: puntos asignados frente a la capacidad de cada persona. La carga de toda la organización por horas está en <Link to="/carga-de-trabajo">Carga de trabajo</Link>.</p>
      {!data ? <p className="muted">Cargando…</p> : !data.sprint ? (
        <EmptyState title="No hay un sprint activo o planificado"><Link className="btn" to={`/proyectos/${project.key}/backlog`}>Ir al backlog</Link></EmptyState>
      ) : (
        <Card title={data.sprint.name}>
          {data.sprint.start_on && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Del {fmt(data.sprint.start_on)} al {data.sprint.end_on ? fmt(data.sprint.end_on) : '—'}</p>}
          {data.rows.length === 0 && <p className="muted" style={{ margin: 0 }}>Nadie tiene puntos asignados en este sprint.</p>}
          {data.rows.map((r) => {
            const cap = r.capacity ?? 0
            const over = r.capacity != null && r.points > r.capacity
            const pct = cap ? Math.min(100, Math.round((100 * r.points) / cap)) : r.points ? 100 : 0
            return (
              <div key={r.member_id} className="load-row">
                <div className="load-name"><b>{r.name}</b><span className="muted">{r.role} · {r.issues} incidencia{r.issues === 1 ? '' : 's'}</span></div>
                <div className="load-bar"><span className={over ? 'over' : pct >= 90 ? 'full' : ''} style={{ width: `${pct}%` }} /></div>
                <div className={`load-num${over ? ' over' : ''}`}>{r.points} / {r.capacity ?? '—'} puntos</div>
                {data.can_manage && <input className="in load-cap" type="number" min={0} max={200} aria-label={`Capacidad de ${r.name} en puntos`} defaultValue={r.capacity ?? ''} key={`${r.member_id}-${r.capacity}`} onBlur={(e) => String(r.capacity ?? '') !== e.target.value && void save(r.member_id, e.target.value)} />}
              </div>
            )
          })}
          {data.unassigned_points > 0 && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Sin asignar: {data.unassigned_points} puntos.</p>}
          {data.can_manage && <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>La casilla de la derecha es la capacidad de cada persona en puntos por sprint.</p>}
        </Card>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

// ---------- Riesgos ----------

type RiskRow = { id: number; title: string; description: string | null; probability: number; impact: number; status: 'abierto' | 'mitigando' | 'cerrado' | 'ocurrio'; mitigation: string | null; finding_id: number | null; score: number; owner: { id: number; name: string } | null }
type RisksData = { risks: RiskRow[]; suggestion: { finding_id: number; title: string; probability: number; impact: number } | null; people: { id: number; name: string }[]; can: { create: boolean; manage: boolean } }
const RISK_STATUS: Record<RiskRow['status'], [string, ChipTone]> = { abierto: ['Abierto', 'alta'], mitigando: ['Mitigando', 'baja'], cerrado: ['Cerrado', 'ok'], ocurrio: ['Ocurrió', 'crit'] }
const heat = (p: number, i: number) => { const s = p * i; return s >= 20 ? 'h5' : s >= 15 ? 'h4' : s >= 10 ? 'h3' : s >= 5 ? 'h2' : 'h1' }

/** Proyecto · Riesgos: probabilidad × impacto, matriz de calor, responsable y mitigación (S6-6). */
export function RisksPage() {
  const { project } = useProject()
  const { data, reload } = useApi<RisksData>(`/proyectos/${project.key}/riesgos`)
  const [edit, setEdit] = useState<Partial<RiskRow> | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const active = (data?.risks ?? []).filter((r) => r.status !== 'cerrado')

  return (
    <ProjectShell title="Riesgos" actions={data?.can.create ? <Button variant="accent" onClick={() => setEdit({ probability: 3, impact: 3, status: 'abierto' })}>+ Nuevo riesgo</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Registro de riesgos del proyecto: probabilidad × impacto, responsable, mitigación y matriz de calor.</p>
      {data?.suggestion && data.can.create && (
        <div className="risk-suggest">
          <div><b>Riesgo sugerido:</b> {data.suggestion.title} ({data.suggestion.probability} × {data.suggestion.impact}). <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${data.suggestion.finding_id}`}>Ver hallazgo</Link></div>
          <Button small onClick={() => setEdit({ title: data.suggestion!.title, probability: data.suggestion!.probability, impact: data.suggestion!.impact, finding_id: data.suggestion!.finding_id, status: 'abierto', mitigation: 'Priorizar la corrección de los hallazgos críticos antes de la entrega.' })}>Registrar este riesgo</Button>
        </div>
      )}
      <div className="risk-grid">
        <Card title="Matriz de calor">
          <p className="muted" style={{ margin: 0, fontSize: 13 }}>Filas: probabilidad (arriba alta) · Columnas: impacto (derecha alto)</p>
          <div className="heat" role="table" aria-label="Matriz de calor">
            {[5, 4, 3, 2, 1].map((p) => (
              <div key={p} className="heat-row" role="row">
                <span className="heat-axis">{p}</span>
                {[1, 2, 3, 4, 5].map((i) => {
                  const here = active.filter((r) => r.probability === p && r.impact === i)
                  return <div key={i} role="cell" className={`heat-cell ${heat(p, i)}`} title={here.map((r) => r.title).join('\n') || `${p} × ${i}`}>{here.length > 0 && <span className="heat-dot">{here.length > 1 ? here.length : '●'}</span>}</div>
                })}
              </div>
            ))}
            <div className="heat-row"><span className="heat-axis" />{[1, 2, 3, 4, 5].map((i) => <span key={i} className="heat-axis x">{i}</span>)}</div>
          </div>
        </Card>
        <Card title="Riesgos">
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Riesgo</th><th>P × I</th><th>Responsable</th><th>Estado</th></tr></thead>
              <tbody>
                {(data?.risks ?? []).map((r) => (
                  <tr key={r.id} className={r.status === 'cerrado' ? 'done' : undefined}>
                    <td className="tt"><button type="button" className="linkish" onClick={() => setEdit(r)}>{r.title}</button>{r.score >= 15 && r.status !== 'cerrado' && <> <Chip tone="crit">alto</Chip></>}</td>
                    <td>{r.probability} × {r.impact}</td>
                    <td>{r.owner?.name ?? '—'}</td>
                    <td><Chip tone={RISK_STATUS[r.status][1]}>{RISK_STATUS[r.status][0]}</Chip></td>
                  </tr>
                ))}
                {data && data.risks.length === 0 && <tr><td colSpan={4} className="muted">Todavía no hay riesgos registrados.</td></tr>}
              </tbody>
            </table>
          </div>
        </Card>
      </div>
      {edit && data && <RiskModal risk={edit} data={data} onClose={() => setEdit(null)} onDone={async (m) => { setEdit(null); setToast(m); await reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function RiskModal({ risk, data, onClose, onDone }: { risk: Partial<RiskRow>; data: RisksData; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [v, setV] = useState({ title: risk.title ?? '', description: risk.description ?? '', probability: risk.probability ?? 3, impact: risk.impact ?? 3, status: risk.status ?? 'abierto', mitigation: risk.mitigation ?? '', owner_id: risk.owner?.id ?? '' as number | '' })
  const [error, setError] = useState<string | null>(null)
  const isNew = !risk.id
  const manage = data.can.manage
  const editable = isNew ? data.can.create : manage || data.can.create
  const submit = async () => {
    setError(null)
    const body: Record<string, unknown> = { title: v.title.trim(), description: v.description.trim() || null, probability: v.probability, impact: v.impact, mitigation: v.mitigation.trim() || null }
    if (manage) { body.status = v.status; body.owner_id = v.owner_id || null }
    if (isNew && risk.finding_id) body.finding_id = risk.finding_id
    try {
      const r = isNew ? await api.post<{ message: string }>(`/proyectos/${project.key}/riesgos`, body) : await api.patch<{ message: string }>(`/proyectos/${project.key}/riesgos/${risk.id}`, body)
      await onDone(r.data.message)
    } catch (e) {
      setError(readError(e).message)
    }
  }
  const score = v.probability * v.impact

  return (
    <Modal title={isNew ? 'Nuevo riesgo' : 'Riesgo'} open onClose={onClose} footer={
      <>
        {!isNew && manage && <Button onClick={async () => { if (!window.confirm('¿Quitar este riesgo?')) return; try { await onDone((await api.delete<{ message: string }>(`/proyectos/${project.key}/riesgos/${risk.id}`)).data.message) } catch (e) { setError(readError(e).message) } }}>Quitar</Button>}
        <Button onClick={onClose}>Cancelar</Button>
        {editable && <Button variant="primary" disabled={v.title.trim().length < 3} onClick={() => void submit()}>Guardar</Button>}
      </>
    }>
      <TextField label="Riesgo" value={v.title} maxLength={200} onChange={(e) => setV({ ...v, title: e.target.value })} />
      <div style={{ display: 'flex', gap: 10 }}>
        <SelectField label="Probabilidad" value={v.probability} onChange={(e) => setV({ ...v, probability: Number(e.target.value) })}>{[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{n}</option>)}</SelectField>
        <SelectField label="Impacto" value={v.impact} onChange={(e) => setV({ ...v, impact: Number(e.target.value) })}>{[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{n}</option>)}</SelectField>
      </div>
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>Puntaje: {score}{score >= 15 ? ' · riesgo alto (avisa al líder)' : ''}</p>
      {manage ? (
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
          <SelectField label="Estado" value={v.status} onChange={(e) => setV({ ...v, status: e.target.value as RiskRow['status'] })}>{Object.entries(RISK_STATUS).map(([k, [l]]) => <option key={k} value={k}>{l}</option>)}</SelectField>
          <SelectField label="Responsable" value={v.owner_id} onChange={(e) => setV({ ...v, owner_id: e.target.value ? Number(e.target.value) : '' })}><option value="">Sin responsable</option>{data.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</SelectField>
        </div>
      ) : !isNew && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Estado: {RISK_STATUS[v.status][0]} · Responsable: {risk.owner?.name ?? '—'} (los cambia quien administra el proyecto).</p>}
      <label className="fl">Descripción<textarea className="in" rows={2} maxLength={5000} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} /></label>
      <label className="fl">Mitigación<textarea className="in" rows={2} maxLength={5000} value={v.mitigation} onChange={(e) => setV({ ...v, mitigation: e.target.value })} /></label>
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
