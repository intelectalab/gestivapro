import { useCallback, useEffect, useMemo, useRef, useState, type KeyboardEvent as ReactKeyboardEvent, type PointerEvent as ReactPointerEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { ConflictNotice, LoadState, Modal, Notice, SidePanel, Toast } from '../../../components/feedback'
import { SelectField, TextField } from '../../../components/forms'
import { Button, Card, Chip, EmptyState } from '../../../components/ui'
import { api, readError } from '../../../lib/api'
import { useProject } from '../../../lib/projects'
import { useApi } from '../../../lib/useApi'
import { IssuePicker } from '../IssuePlanning'
import { notifyIssuesChanged } from '../projectHooks'
import { ProjectShell } from '../ProjectRoute'
import { addWorkdays, buildTree, DAY, resizeTask, shiftTask, toDay, toIso, todayIso, workdaysBetween, type Calendar } from './ganttMath'
import './gantt.css'

/**
 * S32 y S33 · Cronograma profesional (kit 1.8, GAN-01 a GAN-06; 18-gantt.md). Dibujo propio sin bibliotecas (S32-5).
 * Tabla jerárquica y línea de tiempo en un mismo desplazamiento; solo se dibujan las filas visibles (RN-139).
 * Mover: arrastrar o Alt + flechas; antes de guardar se muestra qué sucesoras se mueven (RN-133) y se guarda con la
 * versión de la fila (RN-134): si otra persona cambió la tarea, se avisa y no se guarda nada.
 */

type Task = {
  id: number; number: number; key: string; title: string; parent_id: number | null
  start_on: string | null; due_on: string | null; workdays: number; done: boolean; status: string | null
  assignee: string | null; assignee_id: number | null; priority: string | null; sprint_id: number | null; version_id: number | null
  type: { key: string; name: string; color: string } | null; row_version: number; summary: boolean; milestone: boolean; locked: boolean
  progress: number; late: boolean; critical: boolean; slack: number | null; nonworking: boolean
  baseline?: { start_on: string | null; due_on: string | null; deviation: number | null } | 'nueva'
}
type Link_ = { id: number; from: number; to: number; type: 'FS' | 'SS' | 'FF' | 'SF'; lag: number; conflict: boolean }
type View = { id: number; name: string; shared: boolean; mine: boolean; config: ViewConfig }
type ViewConfig = { scale?: Scale; critical?: boolean; late?: boolean; assignee?: string; q?: string; baseline?: number | null; version?: number | null; cols?: string[] }
type Data = {
  issues: Task[]; undated: Task[]; dependencies: Link_[]
  sprints: { id: number; name: string; start_on: string | null; end_on: string | null; status: string }[]
  versions: { id: number; name: string; release_on: string | null; status: string }[]
  calendar: Calendar & { from: string; to: string }
  critical: { version_id: number | null; project_end: string | null; planned_end: string | null; late_by: number; undated: number }
  baseline: { id: number; name: string; removed: { issue_id: number; title: string; start_on: string | null; due_on: string | null }[] } | null
  baselines: { id: number; name: string; version_id: number | null; created_at: string }[]
  views: View[]
  reschedule: 'avisar' | 'automatico' | 'nada'
  truncated: boolean
  can: { edit: boolean; create: boolean; baseline: boolean; manage: boolean; calendar: boolean; export: boolean }
  me: number
}
type Scale = 'dia' | 'semana' | 'mes' | 'trimestre'
type Preview = { start_on: string; due_on: string; moves: { id: number; key: string; title: string; from: [string | null, string | null]; to: [string, string] }[]; conflicts: { id: number; key: string; title: string; reason: string }[] }
type Pending = { task: Task; start_on: string; due_on: string; preview: Preview }
type Undo = { label: string; items: { id: number; row_version: number; start_on: string | null; due_on: string | null }[] }
type Drag = { id: number; mode: 'move' | 'end'; x0: number; delta: number }

const PX: Record<Scale, number> = { dia: 30, semana: 13, mes: 4.5, trimestre: 1.7 }
const SCALE_NAMES: Record<Scale, string> = { dia: 'Día', semana: 'Semana', mes: 'Mes', trimestre: 'Trimestre' }
const ROW = 32
const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
const LINK_NAMES: Record<Link_['type'], string> = { FS: 'fin → inicio', SS: 'inicio → inicio', FF: 'fin → fin', SF: 'inicio → fin' }
const COLS: { key: string; label: string; width: number }[] = [
  { key: 'start', label: 'Inicio', width: 66 }, { key: 'end', label: 'Fin', width: 66 }, { key: 'days', label: 'Días', width: 44 },
  { key: 'progress', label: 'Avance', width: 54 }, { key: 'slack', label: 'Holgura', width: 58 }, { key: 'assignee', label: 'Responsable', width: 110 },
]
const fmt = (iso: string | null) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' }) : '—')
const fmtLong = (iso: string | null) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
const lagText = (l: Link_) => `${l.type}${l.lag ? (l.lag > 0 ? ` +${l.lag}` : ` ${l.lag}`) : ''}`

function useNarrow() {
  const [narrow, setNarrow] = useState(() => typeof window !== 'undefined' && window.matchMedia?.('(max-width: 767px)').matches)
  useEffect(() => {
    const m = window.matchMedia?.('(max-width: 767px)')
    if (!m) return
    const on = () => setNarrow(m.matches)
    m.addEventListener('change', on)
    return () => m.removeEventListener('change', on)
  }, [])
  return narrow
}

export function GanttPage() {
  const { project } = useProject()
  const [params, setParams] = useSearchParams()
  const [cfg, setCfg] = useState<ViewConfig>({ scale: 'semana', cols: ['start', 'end', 'days', 'progress'] })
  const url = `/proyectos/${project.key}/gantt?${new URLSearchParams({ ...(cfg.baseline ? { linea_base: String(cfg.baseline) } : {}), ...(cfg.version ? { version: String(cfg.version) } : {}) })}`
  const page = useApi<Data>(url)
  const data = page.data
  const narrow = useNarrow()
  const [toast, setToast] = useState<string | null>(null)
  const [conflict, setConflict] = useState<string | null>(null)
  const [undo, setUndo] = useState<Undo | null>(null)
  const [pending, setPending] = useState<Pending | null>(null)
  const [selected, setSelected] = useState<number | null>(null)
  const [collapsed, setCollapsed] = useState<Set<number>>(new Set())
  const [drag, setDrag] = useState<Drag | null>(null)
  const [busy, setBusy] = useState(false)
  const [modal, setModal] = useState<null | 'baseline' | 'view' | 'calendar' | 'dates'>(null)
  const [dating, setDating] = useState<Task | null>(null)
  const [scrollTop, setScrollTop] = useState(0)
  const [viewport, setViewport] = useState(600)
  const [titleW, setTitleW] = useState(260)
  const scroller = useRef<HTMLDivElement | null>(null)
  const [printing, setPrinting] = useState(false)
  useEffect(() => {
    const on = () => setPrinting(true)
    const off = () => setPrinting(false)
    window.addEventListener('beforeprint', on)
    window.addEventListener('afterprint', off)
    return () => { window.removeEventListener('beforeprint', on); window.removeEventListener('afterprint', off) }
  }, [])
  const dragRef = useRef<Drag | null>(null)
  const scale = cfg.scale ?? 'semana'
  const px = PX[scale]
  const cols = COLS.filter((c) => (cfg.cols ?? []).includes(c.key))
  const leftW = titleW + cols.reduce((n, c) => n + c.width, 0)

  // Vista guardada desde el enlace (?vista=ID).
  const viewId = Number(params.get('vista')) || null
  useEffect(() => {
    const v = data?.views.find((x) => x.id === viewId)
    if (v) setCfg((c) => ({ ...c, ...v.config }))
  }, [viewId, data?.views.length])

  const reload = useCallback(async () => { await page.reload(); notifyIssuesChanged() }, [page])

  // Filas: árbol con resúmenes, filtros que no cambian los datos (RN-138).
  const all = useMemo(() => data?.issues ?? [], [data])
  const byId = useMemo(() => new Map([...(data?.issues ?? []), ...(data?.undated ?? [])].map((t) => [t.id, t])), [data])
  const rows = useMemo(() => {
    const q = (cfg.q ?? '').trim().toLowerCase()
    return buildTree(all, collapsed, (t) =>
      (!cfg.critical || t.critical) && (!cfg.late || t.late) && (!cfg.assignee || String(t.assignee_id ?? '') === cfg.assignee) && (!q || `${t.key} ${t.title}`.toLowerCase().includes(q)))
  }, [all, collapsed, cfg.critical, cfg.late, cfg.assignee, cfg.q])
  const rowIndex = useMemo(() => new Map(rows.map((r, n) => [r.item.id, n])), [rows])
  const people = useMemo(() => [...new Map(all.filter((t) => t.assignee_id).map((t) => [t.assignee_id, t.assignee])).entries()], [all])

  const range = useMemo(() => {
    if (!data) return null
    let start = toDay(data.calendar.from)
    start -= (new Date(start * DAY).getUTCDay() + 6) % 7
    const end = Math.max(toDay(data.calendar.to), toDay(todayIso()) + 30)
    return { start, end, width: Math.ceil((end - start + 1) * px) }
  }, [data, px])

  useEffect(() => {
    const el = scroller.current
    if (!el) return
    const ro = new ResizeObserver(() => setViewport(el.clientHeight))
    ro.observe(el)
    return () => ro.disconnect()
  }, [data, narrow])

  const goToday = useCallback(() => {
    if (range && scroller.current) scroller.current.scrollLeft = Math.max(0, (toDay(todayIso()) - range.start) * px - 200)
  }, [range, px])
  useEffect(() => { goToday() }, [goToday])

  // Deshacer con Ctrl + Z mientras el aviso está visible.
  useEffect(() => {
    if (!undo) return
    const t = setTimeout(() => setUndo(null), 12000)
    const onKey = (e: KeyboardEvent) => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); void runUndo() } }
    document.addEventListener('keydown', onKey)
    return () => { clearTimeout(t); document.removeEventListener('keydown', onKey) }
  }, [undo])

  if (!data || !range) return <ProjectShell title="Gantt"><LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /></ProjectShell>

  const cal: Calendar = data.calendar
  const x = (iso: string) => (toDay(iso) - range.start) * px
  const canMove = (t: Task) => data.can.edit && !t.summary && !busy

  async function runUndo() {
    if (!undo) return
    const u = undo
    setUndo(null)
    try {
      await api.post(`/proyectos/${project.key}/gantt/deshacer`, { items: u.items })
      setToast('Se deshizo el cambio.')
      await reload()
    } catch (e) {
      const err = readError(e)
      if (err.status === 409) setConflict(err.message)
      else setToast(err.message)
    }
  }

  // Mover: primero la vista previa; en modo «avisar», si se mueven otras, se pide confirmación.
  async function requestMove(t: Task, dates: { start_on: string; due_on: string }) {
    if (dates.start_on === t.start_on && dates.due_on === t.due_on) return
    setBusy(true)
    try {
      const p = (await api.post<{ data: Preview }>(`/proyectos/${project.key}/gantt/vista-previa`, { number: t.number, ...dates })).data.data
      if (p.moves.length && data!.reschedule === 'avisar') setPending({ task: t, ...dates, preview: p })
      else await save(t, dates, data!.reschedule === 'automatico')
    } catch (e) {
      setToast(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  async function save(t: Task, dates: { start_on: string; due_on: string }, cascade: boolean) {
    try {
      const res = await api.post<{ message: string; data: { undo: Undo['items']; pending: unknown[]; conflicts: Preview['conflicts'] } }>(`/proyectos/${project.key}/gantt/mover`, { number: t.number, ...dates, row_version: t.row_version, cascade })
      const d = res.data.data
      setUndo({ label: res.data.message + (d.conflicts.length ? ` No se movieron ${d.conflicts.map((c) => `${c.key} (${c.reason})`).join(', ')}.` : '') + (d.pending.length ? ` ${d.pending.length} sucesora(s) quedan en conflicto.` : ''), items: d.undo })
      setPending(null)
      await reload()
    } catch (e) {
      const err = readError(e)
      setPending(null)
      if (err.status === 409) setConflict(err.message)
      else setToast(err.message)
    }
  }

  // Arrastre (la barra nunca queda donde el servidor no guardó: se dibuja con el desplazamiento hasta recargar).
  const shown = (t: Task) => {
    let s = t.start_on!
    let e = t.due_on!
    if (drag?.id === t.id && drag.delta) {
      if (drag.mode === 'move') ({ start_on: s, due_on: e } = shiftTask(s, e, toIso(toDay(s) + drag.delta), cal, t.milestone))
      else ({ start_on: s, due_on: e } = resizeTask(s, toIso(toDay(e) + drag.delta), cal))
    }
    return { s, e }
  }
  const begin = (ev: ReactPointerEvent, t: Task, mode: Drag['mode']) => {
    if (!canMove(t)) return
    ev.preventDefault()
    ev.stopPropagation()
    ;(ev.target as Element).setPointerCapture?.(ev.pointerId)
    dragRef.current = { id: t.id, mode, x0: ev.clientX, delta: 0 }
    setDrag(dragRef.current)
  }
  const onPointerMove = (ev: ReactPointerEvent) => {
    const d = dragRef.current
    if (!d) return
    const delta = Math.round((ev.clientX - d.x0) / px)
    if (delta !== d.delta) { dragRef.current = { ...d, delta }; setDrag(dragRef.current) }
  }
  const onPointerUp = async () => {
    const d = dragRef.current
    dragRef.current = null
    if (!d) return
    const t = byId.get(d.id)
    if (!t || !d.delta) { setDrag(null); setSelected(d.id); return }
    const { s, e } = shown(t)
    setDrag(null)
    await requestMove(t, { start_on: s, due_on: e })
  }

  // Teclado sobre la barra: Alt + ←/→ un día hábil; con Shift, una semana; Ctrl + Alt cambia la duración.
  const onBarKey = (ev: ReactKeyboardEvent, t: Task) => {
    if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); setSelected(t.id); return }
    if (!ev.altKey || (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight') || !canMove(t)) return
    ev.preventDefault()
    const dir = ev.key === 'ArrowRight' ? 1 : -1
    if (ev.ctrlKey) {
      const due = addWorkdays(t.due_on!, dir, cal)
      if (due >= t.start_on!) void requestMove(t, { start_on: t.start_on!, due_on: due })
      return
    }
    const s = addWorkdays(t.start_on!, dir * (ev.shiftKey ? 5 : 1), cal)
    void requestMove(t, shiftTask(t.start_on!, t.due_on!, s, cal, t.milestone))
  }
  const onRowKey = (ev: ReactKeyboardEvent, n: number) => {
    const r = rows[n]
    if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
      ev.preventDefault()
      const next = rows[n + (ev.key === 'ArrowDown' ? 1 : -1)]
      if (next) document.getElementById(`gx-row-${next.item.id}`)?.focus()
    } else if (ev.key === ' ' && r.hasChildren) {
      ev.preventDefault()
      toggle(r.item.id)
    } else if (ev.key === 'Enter') {
      setSelected(r.item.id)
    }
  }
  const toggle = (id: number) => setCollapsed((c) => { const n = new Set(c); if (n.has(id)) n.delete(id); else n.add(id); return n })

  async function download(format: 'csv' | 'xlsx') {
    try {
      const res = await api.get<Blob>(`/proyectos/${project.key}/gantt/exportar?formato=${format}${cfg.baseline ? `&linea_base=${cfg.baseline}` : ''}`, { responseType: 'blob' })
      const a = document.createElement('a')
      a.href = URL.createObjectURL(res.data)
      a.download = `cronograma-${project.key}.${format}`
      a.click()
      URL.revokeObjectURL(a.href)
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  // Encabezado de la línea de tiempo.
  const ticks: { left: number; label: string; top: boolean }[] = []
  for (let d = range.start; d <= range.end; d++) {
    const date = new Date(d * DAY)
    const day = date.getUTCDate()
    const month = date.getUTCMonth()
    if (scale === 'trimestre') {
      if (day === 1 && month % 3 === 0) ticks.push({ left: (d - range.start) * px, label: `T${month / 3 + 1} ${date.getUTCFullYear()}`, top: true })
      if (day === 1) ticks.push({ left: (d - range.start) * px, label: MONTHS[month], top: false })
    } else {
      if (day === 1 || d === range.start) ticks.push({ left: (d - range.start) * px, label: `${MONTHS[month]} ${date.getUTCFullYear()}`, top: true })
      if (scale === 'dia') ticks.push({ left: (d - range.start) * px, label: String(day), top: false })
      else if (scale === 'semana' && date.getUTCDay() === 1) ticks.push({ left: (d - range.start) * px, label: String(day), top: false })
      else if (scale === 'mes' && date.getUTCDay() === 1 && day <= 28) ticks.push({ left: (d - range.start) * px, label: '', top: false })
    }
  }
  // Fines de semana y feriados sombreados (solo con escala día y semana).
  const shade: { left: number; width: number; title?: string }[] = []
  if (scale === 'dia' || scale === 'semana') {
    for (let d = range.start; d <= range.end; d++) {
      const iso = toIso(d)
      const holiday = cal.holidays[iso]
      if (holiday || !cal.workdays.includes(((new Date(d * DAY).getUTCDay() + 6) % 7) + 1)) shade.push({ left: (d - range.start) * px, width: px, title: holiday })
    }
  }

  // Al imprimir se dibujan todas las filas; en pantalla, solo las visibles más un margen.
  const first = printing ? 0 : Math.max(0, Math.floor(scrollTop / ROW) - 10)
  const last = printing ? rows.length : Math.min(rows.length, Math.ceil((scrollTop + viewport) / ROW) + 10)
  const visibleRows = rows.slice(first, last)
  const height = rows.length * ROW
  const sel = selected ? byId.get(selected) ?? null : null
  const versionMarks = data.versions.filter((v) => v.release_on && toDay(v.release_on) >= range.start && toDay(v.release_on) <= range.end)
  const todayX = x(todayIso())

  return (
    <ProjectShell title="Gantt">
      <div className="gx-print-head">
        <b>{project.name} · Cronograma</b> · {fmtLong(todayIso())}{data.baseline ? ` · Línea base: ${data.baseline.name}` : ''}{cfg.critical ? ' · Solo críticas' : ''}{cfg.late ? ' · Solo atrasadas' : ''}
      </div>
      <p className="muted gx-noprint" style={{ margin: 0, fontSize: 14 }}>
        Días hábiles con el calendario del proyecto. {data.can.edit ? 'Arrastra una barra para moverla o su borde derecho para cambiar la duración; con el teclado: Alt + flechas.' : ''}{' '}
        <Link to="/ayuda/cronograma">Cómo se calcula</Link>
      </p>
      <ConflictNotice message={conflict} onReload={() => { setConflict(null); void reload() }} />

      <Card>
        <div className="gx-toolbar gx-noprint">
          <div className="seg" role="group" aria-label="Escala">
            {(Object.keys(PX) as Scale[]).map((s) => <button key={s} type="button" className={scale === s ? 'on' : ''} onClick={() => setCfg({ ...cfg, scale: s })}>{SCALE_NAMES[s]}</button>)}
          </div>
          <Button small onClick={goToday}>Hoy</Button>
          <input className="in gx-search" type="search" placeholder="Buscar tarea" aria-label="Buscar tarea" value={cfg.q ?? ''} onChange={(e) => setCfg({ ...cfg, q: e.target.value })} />
          <select className="in" aria-label="Persona" value={cfg.assignee ?? ''} onChange={(e) => setCfg({ ...cfg, assignee: e.target.value || undefined })}>
            <option value="">Todas las personas</option>
            {people.map(([id, name]) => <option key={id} value={String(id)}>{name}</option>)}
          </select>
          <label className="gx-check"><input type="checkbox" checked={!!cfg.critical} onChange={(e) => setCfg({ ...cfg, critical: e.target.checked })} /> Solo críticas</label>
          <label className="gx-check"><input type="checkbox" checked={!!cfg.late} onChange={(e) => setCfg({ ...cfg, late: e.target.checked })} /> Solo atrasadas</label>
          <span className="gx-spacer" />
          <select className="in" aria-label="Ruta crítica contra" value={cfg.version ?? ''} onChange={(e) => setCfg({ ...cfg, version: Number(e.target.value) || null })}>
            <option value="">Ruta crítica: fin de la última tarea</option>
            {data.versions.filter((v) => v.release_on).map((v) => <option key={v.id} value={v.id}>Ruta crítica: entrega {v.name} ({fmt(v.release_on)})</option>)}
          </select>
          <select className="in" aria-label="Comparar con línea base" value={cfg.baseline ?? ''} onChange={(e) => setCfg({ ...cfg, baseline: Number(e.target.value) || null })}>
            <option value="">Sin línea base</option>
            {data.baselines.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select>
          <select className="in" aria-label="Vista guardada" value={viewId ?? ''} onChange={(e) => { const v = e.target.value; setParams(v ? { vista: v } : {}); if (!v) setCfg({ scale: 'semana', cols: ['start', 'end', 'days', 'progress'] }) }}>
            <option value="">Vista: predeterminada</option>
            {data.views.map((v) => <option key={v.id} value={v.id}>{v.shared ? '👥 ' : ''}{v.name}</option>)}
          </select>
        </div>
        <div className="gx-toolbar gx-noprint">
          <details className="gx-menu">
            <summary className="btn s">Columnas</summary>
            <div className="gx-menu-list">
              {COLS.map((c) => <label key={c.key} className="gx-check"><input type="checkbox" checked={(cfg.cols ?? []).includes(c.key)} onChange={(e) => setCfg({ ...cfg, cols: e.target.checked ? [...(cfg.cols ?? []), c.key] : (cfg.cols ?? []).filter((k) => k !== c.key) })} /> {c.label}</label>)}
            </div>
          </details>
          <Button small onClick={() => setCollapsed(new Set())}>Desplegar todo</Button>
          <Button small onClick={() => setCollapsed(new Set(all.filter((t) => t.summary).map((t) => t.id)))}>Plegar todo</Button>
          <Button small onClick={() => setModal('view')}>Guardar vista</Button>
          {data.can.baseline && <Button small onClick={() => setModal('baseline')}>Guardar línea base</Button>}
          {data.can.export && <><Button small onClick={() => void download('csv')}>CSV</Button><Button small onClick={() => void download('xlsx')}>Excel</Button></>}
          <Button small onClick={() => window.print()}>Imprimir (A3)</Button>
          <Button small onClick={() => setModal('calendar')}>Calendario</Button>
        </div>

        <div className="gx-summary">
          <span>Fin planificado: <b>{fmtLong(data.critical.planned_end)}</b></span>
          {data.critical.version_id && <span>Entrega: <b>{fmtLong(data.critical.project_end)}</b></span>}
          {data.critical.late_by > 0 && <Chip tone="crit">Atrasado {data.critical.late_by} día(s) hábil(es) contra la entrega</Chip>}
          {data.critical.undated > 0 && <span className="muted">{data.critical.undated} tarea(s) sin fechas quedan fuera de la ruta crítica</span>}
          {data.truncated && <Chip tone="media">Se muestran las primeras 2000 tareas</Chip>}
          <span className="gx-legend"><i className="lg-task" /> Tarea <i className="lg-crit" /> Crítica <i className="lg-late" /> Atrasada <i className="lg-sum" /> Resumen <span>◆</span> Hito o entrega {data.baseline && <><i className="lg-base" /> Línea base</>}</span>
        </div>

        {rows.length === 0 && data.issues.length === 0 ? (
          <EmptyState title="Todavía no hay tareas con fechas"><p className="muted">Usa «Programar» en las tareas sin fechas (abajo) o ponles inicio y fin en su ficha.</p></EmptyState>
        ) : narrow ? (
          <MobileTable rows={rows.map((r) => r.item)} deps={data.dependencies} byId={byId} onOpen={setSelected} />
        ) : (
          <div className="gx-scroll" ref={scroller} onScroll={(e) => setScrollTop(e.currentTarget.scrollTop)} onPointerMove={onPointerMove} onPointerUp={() => void onPointerUp()} onPointerCancel={() => { dragRef.current = null; setDrag(null) }}>
            <div className="gx-head" style={{ width: leftW + range.width }}>
              <div className="gx-corner" style={{ width: leftW }}>
                <span style={{ width: titleW }} className="gx-th">Tarea<span className="gx-divider" role="separator" aria-label="Ancho de la columna Tarea" tabIndex={0}
                  onPointerDown={(e) => { e.preventDefault(); const x0 = e.clientX; const w0 = titleW; const mv = (ev: PointerEvent) => setTitleW(Math.min(600, Math.max(160, w0 + ev.clientX - x0))); const up = () => { window.removeEventListener('pointermove', mv); window.removeEventListener('pointerup', up) }; window.addEventListener('pointermove', mv); window.addEventListener('pointerup', up) }}
                  onKeyDown={(e) => { if (e.key === 'ArrowLeft') setTitleW((w) => Math.max(160, w - 20)); if (e.key === 'ArrowRight') setTitleW((w) => Math.min(600, w + 20)) }} /></span>
                {cols.map((c) => <span key={c.key} className="gx-th" style={{ width: c.width }}>{c.label}</span>)}
              </div>
              <div className="gx-ticks" style={{ width: range.width }}>
                {ticks.map((t, n) => <span key={n} className={t.top ? 'gm' : 'gw'} style={{ left: t.left }}>{t.label}</span>)}
              </div>
            </div>
            <div className="gx-body" style={{ width: leftW + range.width, height }}>
              <div className="gx-left" style={{ width: leftW, height }}>
                {visibleRows.map((r, k) => {
                  const t = r.item
                  const n = first + k
                  const b = t.baseline
                  return (
                    <div key={t.id} id={`gx-row-${t.id}`} className={`gx-row ${selected === t.id ? 'sel' : ''} ${t.summary ? 'sum' : ''}`} style={{ top: n * ROW }} tabIndex={0} onKeyDown={(e) => onRowKey(e, n)} onClick={() => setSelected(t.id)} aria-selected={selected === t.id}>
                      <span className="gx-td gx-title" style={{ width: titleW, paddingLeft: 6 + r.depth * 16 }}>
                        {r.hasChildren ? <button type="button" className="gx-tog" aria-label={collapsed.has(t.id) ? 'Desplegar' : 'Plegar'} aria-expanded={!collapsed.has(t.id)} onClick={(e) => { e.stopPropagation(); toggle(t.id) }}>{collapsed.has(t.id) ? '▸' : '▾'}</button> : <span className="gx-tog" />}
                        <Link to={`/proyectos/${project.key}/incidencias/${t.number}`} onClick={(e) => e.stopPropagation()}>{t.key}</Link>
                        <span className="gx-tt" title={t.title}>{t.locked ? '🔒 ' : ''}{t.title}</span>
                        {b === 'nueva' && <Chip tone="baja">Nueva</Chip>}
                        {t.nonworking && <span title="Empieza en un día no hábil" aria-label="Empieza en un día no hábil">⚠</span>}
                      </span>
                      {cols.map((c) => (
                        <span key={c.key} className="gx-td" style={{ width: c.width }}>
                          {c.key === 'start' && fmt(t.start_on)}
                          {c.key === 'end' && <>{fmt(t.due_on)}{b && b !== 'nueva' && b.deviation ? <b className={b.deviation > 0 ? 'gx-dev-bad' : 'gx-dev-ok'}> {b.deviation > 0 ? '+' : ''}{b.deviation}</b> : null}</>}
                          {c.key === 'days' && (t.milestone ? 'hito' : t.workdays)}
                          {c.key === 'progress' && `${t.progress} %`}
                          {c.key === 'slack' && (t.slack === null ? '—' : <span className={t.slack <= 0 ? 'gx-dev-bad' : ''}>{t.slack}</span>)}
                          {c.key === 'assignee' && (t.assignee ?? '—')}
                        </span>
                      ))}
                    </div>
                  )
                })}
              </div>
              <div className="gx-time" style={{ width: range.width, height }}>
                {shade.map((s, n) => <span key={n} className={`gx-shade ${s.title ? 'hol' : ''}`} style={{ left: s.left, width: s.width }} title={s.title} />)}
                {ticks.filter((t) => !t.top).map((t, n) => <span key={n} className="gx-grid" style={{ left: t.left }} />)}
                <span className="gx-today" style={{ left: todayX }} title="Hoy" />
                {versionMarks.map((v) => <span key={v.id} className={`gx-release ${v.status === 'liberada' ? 'ok' : ''}`} style={{ left: x(v.release_on!) + px / 2 }} title={`Entrega ${v.name}: ${fmtLong(v.release_on)}`}><b>◆ {v.name}</b></span>)}
                {visibleRows.map((r, k) => {
                  const t = r.item
                  const top = (first + k) * ROW
                  const { s, e } = shown(t)
                  const left = x(s)
                  const width = Math.max(px, (toDay(e) - toDay(s) + 1) * px)
                  const b = t.baseline && t.baseline !== 'nueva' && t.baseline.start_on && t.baseline.due_on ? t.baseline : null
                  const tip = `${t.key} ${t.title}\n${fmtLong(s)} – ${fmtLong(e)} · ${t.milestone ? 'hito' : `${workdaysBetween(s, e, cal)} días hábiles`} · avance ${t.progress} %${t.assignee ? ` · ${t.assignee}` : ''}${t.status ? ` · ${t.status}` : ''}${t.slack !== null ? ` · holgura ${t.slack}` : ''}${b && t.baseline !== 'nueva' && (t.baseline as { deviation: number | null }).deviation ? ` · desviación ${(t.baseline as { deviation: number }).deviation}` : ''}`
                  return (
                    <div key={t.id}>
                      {b && <span className="gx-base" style={{ top: top + 24, left: x(b.start_on!), width: Math.max(px, (toDay(b.due_on!) - toDay(b.start_on!) + 1) * px) }} />}
                      {t.milestone ? (
                        <span className={`gx-ms ${t.critical ? 'crit' : ''} ${t.done ? 'done' : ''} ${drag?.id === t.id ? 'dragging' : ''}`} style={{ top: top + 6, left: left + px / 2 - 9 }} tabIndex={0} role="button" title={tip} aria-label={tip}
                          onPointerDown={(ev) => begin(ev, t, 'move')} onKeyDown={(ev) => onBarKey(ev, t)}>◆</span>
                      ) : (
                        <div className={`gx-bar ${t.summary ? 'sum' : ''} ${t.done ? 'done' : ''} ${t.critical ? 'crit' : ''} ${t.late ? 'late' : ''} ${canMove(t) ? 'editable' : ''} ${drag?.id === t.id ? 'dragging' : ''} ${selected === t.id ? 'sel' : ''}`}
                          style={{ top: top + (t.summary ? 10 : 7), left, width }} tabIndex={0} role="button" title={tip} aria-label={tip}
                          onPointerDown={(ev) => begin(ev, t, 'move')} onKeyDown={(ev) => onBarKey(ev, t)}>
                          <span className="gx-fill" style={{ width: `${t.progress}%` }} />
                          {!t.summary && <span className="gx-bar-text">{t.locked ? '🔒 ' : ''}{scale === 'dia' || scale === 'semana' ? t.assignee ?? '' : ''}</span>}
                          {canMove(t) && <span className="gx-handle" onPointerDown={(ev) => begin(ev, t, 'end')} aria-hidden />}
                        </div>
                      )}
                    </div>
                  )
                })}
                <svg className="gx-deps" width={range.width} height={height} aria-hidden>
                  <defs><marker id="gx-arrow" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto"><path d="M0,0 L8,4 L0,8 z" fill="context-stroke" /></marker></defs>
                  {data.dependencies.map((d) => {
                    const ia = rowIndex.get(d.from)
                    const ib = rowIndex.get(d.to)
                    if (ia === undefined || ib === undefined) return null
                    if ((ia < first || ia > last) && (ib < first || ib > last)) return null // RN-139: solo con un extremo visible
                    const a = byId.get(d.from)!
                    const b = byId.get(d.to)!
                    const sa = shown(a)
                    const sb = shown(b)
                    const fromEnd = d.type === 'FS' || d.type === 'FF'
                    const toStart = d.type === 'FS' || d.type === 'SS'
                    const ax = fromEnd ? x(sa.e) + px : x(sa.s)
                    const bx = toStart ? x(sb.s) : x(sb.e) + px
                    const ay = ia * ROW + ROW / 2
                    const by = ib * ROW + ROW / 2
                    const out = fromEnd ? ax + 8 : ax - 8
                    const inn = toStart ? bx - 8 : bx + 8
                    const path = `M${ax},${ay} H${out} V${(ay + by) / 2} H${inn} V${by} H${bx}`
                    return <path key={d.id} className={d.conflict ? 'conflict' : ''} d={path} markerEnd="url(#gx-arrow)"><title>{`${a.key} → ${b.key}: ${lagText(d)} (${LINK_NAMES[d.type]})${d.conflict ? ' · en conflicto' : ''}`}</title></path>
                  })}
                </svg>
              </div>
            </div>
          </div>
        )}
      </Card>

      {data.baseline && data.baseline.removed.length > 0 && (
        <Card title={`Ya no están en el plan (${data.baseline.removed.length})`}>
          <ul style={{ margin: 0, paddingLeft: 18, fontSize: 14 }}>{data.baseline.removed.map((r) => <li key={r.issue_id}>{r.title} · {fmt(r.start_on)} – {fmt(r.due_on)}</li>)}</ul>
        </Card>
      )}

      {data.undated.length > 0 && (
        <Card title={`Sin fechas (${data.undated.length})`}>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Tarea</th><th>Estado</th><th>Responsable</th><th /></tr></thead>
              <tbody>
                {data.undated.map((t) => (
                  <tr key={t.id}>
                    <td className="tt"><Link to={`/proyectos/${project.key}/incidencias/${t.number}`}>{t.key}</Link> {t.title}</td>
                    <td>{t.status}</td>
                    <td>{t.assignee ?? '—'}</td>
                    <td>{data.can.edit && !t.summary && <Button small onClick={() => { setDating(t); setModal('dates') }}>Programar</Button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {undo && (
        <div className="gx-undo" role="status" aria-live="polite">
          <span>{undo.label}</span>
          <Button small onClick={() => void runUndo()}>Deshacer</Button>
          <Button small onClick={() => setUndo(null)} aria-label="Cerrar aviso">✕</Button>
        </div>
      )}

      {pending && (
        <Modal title="Esto mueve otras tareas" open onClose={() => setPending(null)} footer={<>
          <Button onClick={() => setPending(null)}>Cancelar</Button>
          <Button onClick={() => void save(pending.task, pending, false)}>Solo {pending.task.key}</Button>
          <Button variant="primary" onClick={() => void save(pending.task, pending, true)}>Mover las siguientes</Button>
        </>}>
          <p style={{ margin: 0 }}>{pending.task.key} pasa al {fmtLong(pending.start_on)} – {fmtLong(pending.due_on)}. Se moverán {pending.preview.moves.length} tarea(s):</p>
          <ul style={{ margin: 0, paddingLeft: 18, fontSize: 14 }}>{pending.preview.moves.map((m) => <li key={m.id}><b>{m.key}</b> {m.title}: {fmt(m.from[0])}–{fmt(m.from[1])} → {fmt(m.to[0])}–{fmt(m.to[1])}</li>)}</ul>
          {pending.preview.conflicts.length > 0 && <Notice tone="info">No se mueven (quedan en conflicto): {pending.preview.conflicts.map((c) => `${c.key} (${c.reason})`).join(', ')}.</Notice>}
        </Modal>
      )}

      {sel && <TaskPanel task={sel} data={data} byId={byId} onClose={() => setSelected(null)} onDone={async (m) => { setToast(m); await reload() }} onConflict={setConflict} onMove={(dates) => void requestMove(sel, dates)} />}
      {modal === 'baseline' && <BaselineModal data={data} onClose={() => setModal(null)} onDone={async (m, id) => { setModal(null); setToast(m); setCfg({ ...cfg, baseline: id }); await reload() }} />}
      {modal === 'view' && <ViewModal cfg={cfg} canShare={data.can.manage} views={data.views} onClose={() => setModal(null)} onDone={async (m, id) => { setModal(null); setToast(m); await page.reload(); if (id) setParams({ vista: String(id) }) }} />}
      {modal === 'calendar' && <CalendarModal canEdit={data.can.calendar} canMode={data.can.manage} onClose={() => setModal(null)} onDone={async (m) => { setModal(null); setToast(m); await reload() }} />}
      {modal === 'dates' && dating && <DatesModal task={dating} cal={cal} onClose={() => { setModal(null); setDating(null) }} onDone={async (m) => { setModal(null); setDating(null); setToast(m); await reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

/** Celular (RN-143): la línea de tiempo no se comprime; se muestra la tabla con fechas, holgura y dependencias. */
function MobileTable({ rows, deps, byId, onOpen }: { rows: Task[]; deps: Link_[]; byId: Map<number, Task>; onOpen: (id: number) => void }) {
  return (
    <div className="t-wrap">
      <table className="t">
        <thead><tr><th>Tarea</th><th>Fechas</th><th>Holgura</th><th>Depende de</th></tr></thead>
        <tbody>
          {rows.map((t) => (
            <tr key={t.id} onClick={() => onOpen(t.id)} className={t.critical ? 'gx-m-crit' : ''}>
              <td className="tt"><b>{t.key}</b> {t.title}{t.late && <> <Chip tone="crit">Atrasada</Chip></>}</td>
              <td>{fmt(t.start_on)} – {fmt(t.due_on)}</td>
              <td>{t.slack ?? '—'}</td>
              <td>{deps.filter((d) => d.to === t.id).map((d) => `${byId.get(d.from)?.key ?? '?'} ${lagText(d)}`).join(', ') || '—'}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

/** Panel lateral: detalle, dependencias (predecesoras con tipo y desfase), hito, fecha fijada y avance. */
function TaskPanel({ task, data, byId, onClose, onDone, onConflict, onMove }: { task: Task; data: Data; byId: Map<number, Task>; onClose: () => void; onDone: (m: string) => Promise<void>; onConflict: (m: string) => void; onMove: (d: { start_on: string; due_on: string }) => void }) {
  const { project } = useProject()
  const preds = data.dependencies.filter((d) => d.to === task.id)
  const succs = data.dependencies.filter((d) => d.from === task.id)
  const [add, setAdd] = useState({ from: '', type: 'FS', lag: '0' })
  const [dates, setDates] = useState({ start_on: task.start_on ?? '', due_on: task.due_on ?? '' })
  const [progress, setProgress] = useState(String(task.progress))
  const [error, setError] = useState<string | null>(null)
  const can = data.can.edit
  const run = async (fn: () => Promise<unknown>, message: string) => {
    setError(null)
    try { await fn(); await onDone(message) } catch (e) { const err = readError(e); if (err.status === 409) onConflict(err.message); else setError(err.message) }
  }
  const set = (body: Record<string, unknown>, message: string) => run(() => api.patch(`/proyectos/${project.key}/gantt/tareas/${task.number}`, { ...body, row_version: task.row_version }), message)
  const b = task.baseline
  return (
    <SidePanel title={`${task.key} ${task.title}`} open onClose={onClose} footer={<Link to={`/proyectos/${project.key}/incidencias/${task.number}`}>Abrir la ficha completa</Link>}>
      <div className="gx-facts">
        <span>Estado: <b>{task.status ?? '—'}</b></span>
        <span>Responsable: <b>{task.assignee ?? '—'}</b></span>
        <span>{fmtLong(task.start_on)} – {fmtLong(task.due_on)} · {task.milestone ? 'hito' : `${task.workdays} días hábiles`}</span>
        <span>Holgura: <b>{task.slack ?? '—'}</b>{task.critical && <> · <Chip tone="alta">Crítica</Chip></>}{task.late && <> · <Chip tone="crit">Atrasada</Chip></>}</span>
        {b && b !== 'nueva' && <span>Línea base: {fmt(b.start_on)} – {fmt(b.due_on)}{b.deviation ? ` · desviación ${b.deviation > 0 ? '+' : ''}${b.deviation} día(s) hábil(es)` : ''}</span>}
        {task.summary && <Notice tone="info">Es un resumen: sus fechas salen de sus subtareas. Para moverlo, mueve sus subtareas.</Notice>}
        {task.nonworking && <Notice tone="info">Empieza en un día no hábil del calendario. Al moverla, quedará en el siguiente día hábil.</Notice>}
      </div>

      {can && !task.summary && task.start_on && (
        <div className="gx-panel-block">
          <b>Fechas</b>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <TextField label="Inicio" type="date" value={dates.start_on} onChange={(e) => setDates({ ...dates, start_on: e.target.value })} />
            <TextField label="Fin" type="date" value={dates.due_on} onChange={(e) => setDates({ ...dates, due_on: e.target.value })} />
          </div>
          <Button small onClick={() => onMove(dates)} disabled={!dates.start_on || !dates.due_on}>Mover a estas fechas</Button>
          <label className="gx-check"><input type="checkbox" checked={task.milestone} onChange={(e) => void set({ is_milestone: e.target.checked }, e.target.checked ? 'Ahora es un hito.' : 'Ya no es un hito.')} /> Hito (dura 0 días)</label>
          <label className="gx-check"><input type="checkbox" checked={task.locked} onChange={(e) => void set({ date_locked: e.target.checked }, e.target.checked ? 'Fecha fijada: no se moverá en cadena.' : 'Fecha liberada.')} /> Fecha fijada (no se reprograma en cadena)</label>
          <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
            <TextField label="Avance manual (%)" type="number" min={0} max={100} value={progress} onChange={(e) => setProgress(e.target.value)} />
            <Button small onClick={() => void set({ progress: progress === '' ? null : Number(progress) }, 'Avance guardado.')}>Guardar</Button>
          </div>
        </div>
      )}

      <div className="gx-panel-block">
        <b>Depende de</b>
        {preds.length ? preds.map((d) => (
          <div key={d.id} className="gx-link-row">
            <span className={d.conflict ? 'gx-dev-bad' : ''}>{byId.get(d.from)?.key} {byId.get(d.from)?.title}</span>
            {can ? (
              <>
                <select className="in" aria-label="Tipo de dependencia" value={d.type} onChange={(e) => void run(() => api.patch(`/proyectos/${project.key}/gantt/enlaces/${d.id}`, { type: e.target.value }), 'Dependencia guardada.')}>
                  {(Object.keys(LINK_NAMES) as Link_['type'][]).map((t) => <option key={t} value={t}>{t} · {LINK_NAMES[t]}</option>)}
                </select>
                <input className="in gx-lag" type="number" aria-label="Desfase en días hábiles" defaultValue={d.lag} onBlur={(e) => Number(e.target.value) !== d.lag && void run(() => api.patch(`/proyectos/${project.key}/gantt/enlaces/${d.id}`, { lag: Number(e.target.value) }), 'Desfase guardado.')} />
                <Button small onClick={() => void run(() => api.delete(`/proyectos/${project.key}/dependencias/${d.id}`), 'Dependencia quitada.')} aria-label="Quitar dependencia">✕</Button>
              </>
            ) : <Chip>{lagText(d)}</Chip>}
          </div>
        )) : <span className="muted">Ninguna.</span>}
        {can && (
          <div className="gx-link-row">
            <IssuePicker label="Agregar predecesora" value={add.from} onChange={(v) => setAdd({ ...add, from: v })} exclude={[task.number]} />
            <select className="in" aria-label="Tipo" value={add.type} onChange={(e) => setAdd({ ...add, type: e.target.value })}>{(Object.keys(LINK_NAMES) as Link_['type'][]).map((t) => <option key={t} value={t}>{t}</option>)}</select>
            <input className="in gx-lag" type="number" aria-label="Desfase en días hábiles" value={add.lag} onChange={(e) => setAdd({ ...add, lag: e.target.value })} />
            <Button small disabled={!add.from} onClick={() => void run(() => api.post(`/proyectos/${project.key}/gantt/enlaces`, { from: Number(add.from), to: task.number, type: add.type, lag: Number(add.lag) || 0 }), 'Dependencia agregada.')}>Agregar</Button>
          </div>
        )}
        <span className="muted" style={{ fontSize: 12.5 }}>FS: empieza cuando la otra termina · SS: empieza cuando la otra empieza · FF: termina cuando la otra termina · SF: termina cuando la otra empieza. El desfase es en días hábiles (puede ser negativo).</span>
      </div>
      {succs.length > 0 && (
        <div className="gx-panel-block">
          <b>La siguen</b>
          <ul style={{ margin: 0, paddingLeft: 18, fontSize: 14 }}>{succs.map((d) => <li key={d.id}>{byId.get(d.to)?.key} {byId.get(d.to)?.title} · {lagText(d)}</li>)}</ul>
        </div>
      )}
      {error && <Notice>{error}</Notice>}
    </SidePanel>
  )
}

function BaselineModal({ data, onClose, onDone }: { data: Data; onClose: () => void; onDone: (m: string, id: number) => Promise<void> }) {
  const { project } = useProject()
  const [v, setV] = useState({ name: `Línea base ${new Date().toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric' })}`, version_id: '' })
  const [del, setDel] = useState<{ id: number; reason: string } | null>(null)
  const [error, setError] = useState<string | null>(null)
  return (
    <Modal title="Línea base" open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button><Button variant="primary" onClick={async () => { try { const r = await api.post<{ message: string; data: { id: number } }>(`/proyectos/${project.key}/gantt/lineas-base`, { name: v.name, version_id: v.version_id ? Number(v.version_id) : null }); await onDone(r.data.message, r.data.data.id) } catch (e) { setError(readError(e).message) } }}>Guardar línea base</Button></>}>
      <p className="muted" style={{ margin: 0 }}>Guarda una foto de las fechas de todas las tareas para compararlas después. Una línea base no se edita.</p>
      <TextField label="Nombre" value={v.name} maxLength={120} onChange={(e) => setV({ ...v, name: e.target.value })} />
      <SelectField label="Versión (opcional)" value={v.version_id} onChange={(e) => setV({ ...v, version_id: e.target.value })}>
        <option value="">Ninguna</option>
        {data.versions.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
      </SelectField>
      {data.can.manage && data.baselines.length > 0 && (
        <div className="gx-panel-block">
          <b>Borrar una línea base</b>
          <span className="muted" style={{ fontSize: 13 }}>Solo quien administra el proyecto; el motivo queda en la bitácora.</span>
          {data.baselines.map((b) => <div key={b.id} className="gx-link-row"><span>{b.name}</span><Button small onClick={() => setDel({ id: b.id, reason: '' })}>Borrar…</Button></div>)}
          {del && (
            <>
              <TextField label="Motivo" value={del.reason} onChange={(e) => setDel({ ...del, reason: e.target.value })} />
              <Button small disabled={del.reason.trim().length < 5} onClick={async () => { try { await api.delete(`/proyectos/${project.key}/gantt/lineas-base/${del.id}`, { data: { reason: del.reason } }); setDel(null); await onDone('Línea base borrada.', 0) } catch (e) { setError(readError(e).message) } }}>Borrar definitivamente</Button>
            </>
          )}
        </div>
      )}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

function ViewModal({ cfg, canShare, views, onClose, onDone }: { cfg: ViewConfig; canShare: boolean; views: View[]; onClose: () => void; onDone: (m: string, id?: number) => Promise<void> }) {
  const { project } = useProject()
  const [name, setName] = useState('')
  const [shared, setShared] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const mine = views.filter((v) => v.mine || (v.shared && canShare))
  return (
    <Modal title="Guardar vista" open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button><Button variant="primary" disabled={name.trim().length < 2} onClick={async () => { try { const r = await api.post<{ message: string; data: { id: number } }>(`/proyectos/${project.key}/gantt/vistas`, { name, shared, config: cfg }); await onDone(r.data.message, r.data.data.id) } catch (e) { setError(readError(e).message) } }}>Guardar</Button></>}>
      <p className="muted" style={{ margin: 0 }}>Guarda la escala, los filtros, las columnas, la línea base y la entrega elegidas. El enlace respeta los permisos de quien lo abre.</p>
      <TextField label="Nombre" value={name} maxLength={120} onChange={(e) => setName(e.target.value)} />
      {canShare && <label className="gx-check"><input type="checkbox" checked={shared} onChange={(e) => setShared(e.target.checked)} /> Compartir con el proyecto</label>}
      {mine.length > 0 && (
        <div className="gx-panel-block">
          <b>Tus vistas</b>
          {mine.map((v) => <div key={v.id} className="gx-link-row"><span>{v.shared ? '👥 ' : ''}{v.name}</span><Button small onClick={async () => { try { await api.delete(`/proyectos/${project.key}/gantt/vistas/${v.id}`); await onDone('Vista borrada.') } catch (e) { setError(readError(e).message) } }}>Borrar</Button></div>)}
        </div>
      )}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

type CalData = { scope: string; country: string; workdays: number[]; org_holidays: { date: string; name: string }[]; project_holidays: { date: string; name: string }[]; working_days: string[]; national: { date: string; name: string }[]; reschedule: Data['reschedule']; can_org: boolean }
const DOW = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom']

function CalendarModal({ canEdit, canMode, onClose, onDone }: { canEdit: boolean; canMode: boolean; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const cal = useApi<CalData>(`/proyectos/${project.key}/gantt/calendario`)
  const [scope, setScope] = useState<'proyecto' | 'organizacion'>('proyecto')
  const [days, setDays] = useState<number[] | null>(null)
  const [hol, setHol] = useState<{ date: string; name: string }[] | null>(null)
  const [mode, setMode] = useState<Data['reschedule'] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const d = cal.data
  const workdays = days ?? d?.workdays ?? [1, 2, 3, 4, 5]
  const holidays = hol ?? (scope === 'proyecto' ? d?.project_holidays : d?.org_holidays) ?? []
  const saveAll = async () => {
    try {
      if (canEdit && (days || hol)) await api.put(`/proyectos/${project.key}/gantt/calendario`, { scope, workdays, holidays: holidays.filter((h) => h.date && h.name) })
      if (canMode && mode && mode !== d?.reschedule) await api.put(`/proyectos/${project.key}/gantt/reprogramacion`, { mode })
      await onDone('Calendario guardado.')
    } catch (e) { setError(readError(e).message) }
  }
  return (
    <Modal title="Calendario laboral" open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button>{(canEdit || canMode) && <Button variant="primary" onClick={() => void saveAll()}>Guardar</Button>}</>}>
      {!d ? <LoadState loading={cal.loading} error={cal.error} /> : (
        <>
          <p className="muted" style={{ margin: 0 }}>Los plazos se cuentan en días hábiles. Feriados de Perú de fábrica (con Jueves y Viernes Santo de cada año); se suman los feriados propios.</p>
          {canEdit && d.can_org && (
            <div className="seg" role="group" aria-label="Para quién">
              <button type="button" className={scope === 'proyecto' ? 'on' : ''} onClick={() => { setScope('proyecto'); setHol(null) }}>Este proyecto</button>
              <button type="button" className={scope === 'organizacion' ? 'on' : ''} onClick={() => { setScope('organizacion'); setHol(null) }}>Toda la organización</button>
            </div>
          )}
          <div><b>Días hábiles</b>
            <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
              {DOW.map((name, i) => <label key={name} className="gx-check"><input type="checkbox" disabled={!canEdit} checked={workdays.includes(i + 1)} onChange={(e) => setDays(e.target.checked ? [...workdays, i + 1].sort() : workdays.filter((x) => x !== i + 1))} /> {name}</label>)}
            </div>
          </div>
          <div><b>Feriados propios {scope === 'proyecto' ? 'del proyecto' : 'de la organización'}</b>
            {holidays.map((h, i) => (
              <div key={i} className="gx-link-row">
                <input className="in" type="date" aria-label="Fecha" disabled={!canEdit} value={h.date} onChange={(e) => setHol(holidays.map((x, k) => (k === i ? { ...x, date: e.target.value } : x)))} />
                <input className="in" aria-label="Nombre" disabled={!canEdit} value={h.name} maxLength={80} onChange={(e) => setHol(holidays.map((x, k) => (k === i ? { ...x, name: e.target.value } : x)))} />
                {canEdit && <Button small onClick={() => setHol(holidays.filter((_, k) => k !== i))} aria-label="Quitar feriado">✕</Button>}
              </div>
            ))}
            {canEdit && <Button small onClick={() => setHol([...holidays, { date: '', name: '' }])}>Agregar feriado</Button>}
          </div>
          <details><summary>Feriados nacionales ({d.national.length})</summary>
            <ul style={{ margin: 0, paddingLeft: 18, fontSize: 13.5 }}>{d.national.map((h) => <li key={h.date}>{fmtLong(h.date)}: {h.name}</li>)}</ul>
          </details>
          <SelectField label="Al mover una tarea de la que dependen otras" disabled={!canMode} value={mode ?? d.reschedule} onChange={(e) => setMode(e.target.value as Data['reschedule'])}>
            <option value="avisar">Avisar y ofrecer «Mover las siguientes» (recomendado)</option>
            <option value="automatico">Mover las siguientes solas</option>
            <option value="nada">No mover las siguientes (quedan en conflicto)</option>
          </SelectField>
          <span className="muted" style={{ fontSize: 12.5 }}>Nunca se mueven las tareas terminadas ni las de fecha fijada.</span>
        </>
      )}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

function DatesModal({ task, cal, onClose, onDone }: { task: Task; cal: Calendar; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const start = todayIso()
  const [v, setV] = useState({ start_on: start, due_on: addWorkdays(start, 4, cal) })
  const [error, setError] = useState<string | null>(null)
  return (
    <Modal title={`Programar ${task.key}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={async () => { try { await api.patch(`/proyectos/${project.key}/incidencias/${task.number}`, { ...v, row_version: task.row_version }); await onDone(`${task.key} ya está en el cronograma.`) } catch (e) { setError(readError(e).message) } }}>Guardar</Button></>}>
      <p className="muted" style={{ margin: 0 }}>{task.title}</p>
      <TextField label="Inicio" type="date" value={v.start_on} onChange={(e) => setV({ ...v, start_on: e.target.value })} />
      <TextField label="Fin" type="date" value={v.due_on} onChange={(e) => setV({ ...v, due_on: e.target.value })} hint={v.start_on && v.due_on ? `${workdaysBetween(v.start_on, v.due_on, cal)} días hábiles` : undefined} />
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
