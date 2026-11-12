import { useMemo, useState } from 'react'
import { Link } from 'react-router'
import { ConflictNotice, LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { addWorkdays, DAY, isWorkday, shiftTask, snapWorkday, toDay, toIso, todayIso, type Calendar } from './gantt/ganttMath'
import { IssuePicker } from './IssuePlanning'
import { useMembers } from './projectHooks'
import { ProjectShell } from './ProjectRoute'
import './planning.css'

// ---------- Fechas (días enteros, sin zona horaria) ----------

const fmt = (iso: string, opts: Intl.DateTimeFormatOptions = { day: '2-digit', month: '2-digit' }) => new Date(iso + 'T12:00:00').toLocaleDateString('es-PE', opts)
const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']

// ---------- Gantt ----------

// S32: el cronograma vive en ./gantt/GanttPage (se reexporta para las rutas).
export { GanttPage } from './gantt/GanttPage'

// ---------- Calendario ----------

export type CalEvent = { date: string; kind: 'incidencia' | 'entrega' | 'sprint' | 'plazo'; title: string; link: string; done: boolean; late: boolean; number?: number; start_on?: string | null; row_version?: number; milestone?: boolean; assignee_id?: number | null }
type CalData = { events: CalEvent[]; calendar?: Calendar; can_edit?: boolean; reschedule?: 'avisar' | 'automatico' | 'nada' }
type CalPending = { ev: CalEvent; start_on: string; due_on: string; moves: { id: number; key: string; title: string; to: [string, string] }[] }
const KIND: Record<CalEvent['kind'], string> = { incidencia: 'Vencimiento', entrega: 'Entrega', sprint: 'Fin de sprint', plazo: 'Plazo de hallazgo' }

/**
 * Calendario de 2 semanas, de un mes o en agenda (lo usan el proyecto y la organización). S33b (UX-02): filtros por tipo,
 * persona y estado; feriados y días no hábiles sombreados; en el proyecto, una incidencia se arrastra a otro día con la
 * misma validación que el Gantt (vista previa de las sucesoras y versión de la fila). En el celular abre en agenda.
 */
export function CalendarView({ url, intro, projectKey, people }: { url: string; intro: string; projectKey?: string; people?: { user_id: number; name: string }[] }) {
  const narrow = typeof window !== 'undefined' && window.matchMedia?.('(max-width: 767px)').matches
  const [view, setView] = useState<'2s' | 'mes' | 'agenda'>(narrow ? 'agenda' : '2s')
  const [anchor, setAnchor] = useState(() => todayIso())
  const [kinds, setKinds] = useState<Set<CalEvent['kind']>>(new Set(Object.keys(KIND) as CalEvent['kind'][]))
  const [openOnly, setOpenOnly] = useState(false)
  const [person, setPerson] = useState('')
  const [dragging, setDragging] = useState<CalEvent | null>(null)
  const [pending, setPending] = useState<CalPending | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [conflict, setConflict] = useState<string | null>(null)
  const range = useMemo(() => {
    const a = toDay(anchor)
    if (view !== 'mes') {
      const start = a - ((new Date(a * DAY).getUTCDay() + 6) % 7)
      return { from: start, to: start + (view === 'agenda' ? 27 : 13) }
    }
    const d = new Date(a * DAY)
    const first = toDay(`${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}-01`)
    const start = first - ((new Date(first * DAY).getUTCDay() + 6) % 7)
    const nextMonth = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1)).getTime() / DAY
    const end = nextMonth - 1 + (6 - ((new Date((nextMonth - 1) * DAY).getUTCDay() + 6) % 7))
    return { from: start, to: end }
  }, [anchor, view])
  const page = useApi<CalData>(`${url}${url.includes('?') ? '&' : '?'}from=${toIso(range.from)}&to=${toIso(range.to)}${person ? `&persona=${person}` : ''}`)
  const data = page.data
  const cal = data?.calendar
  const canDrag = !!(projectKey && data?.can_edit)
  const events = (data?.events ?? []).filter((e) => kinds.has(e.kind) && (!openOnly || !e.done))
  const byDay = new Map<string, CalEvent[]>()
  events.forEach((e) => byDay.set(e.date, [...(byDay.get(e.date) ?? []), e]))
  const step = (n: number) => {
    const d = new Date(toDay(anchor) * DAY)
    setAnchor(view === 'mes' ? toIso(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 1) / DAY) : toIso(toDay(anchor) + (view === 'agenda' ? 28 : 14) * n))
  }
  const month = new Date(toDay(anchor) * DAY)
  const title = view === 'mes' ? `${MONTHS[month.getUTCMonth()]} de ${month.getUTCFullYear()}` : `${fmt(toIso(range.from), { day: 'numeric', month: 'long' })} – ${fmt(toIso(range.to), { day: 'numeric', month: 'long' })}`
  const today = todayIso()
  const nonWorking = (iso: string) => !!cal && !isWorkday(iso, cal)

  // Mover una incidencia a otro día: conserva su duración en días hábiles y avisa si mueve a otras.
  const dropOn = async (ev: CalEvent, iso: string) => {
    setDragging(null)
    if (!projectKey || !ev.number || iso === ev.date) return
    try {
      if (ev.start_on && cal) {
        const delta = toDay(iso) - toDay(ev.date)
        const dates = shiftTask(ev.start_on, ev.date, toIso(toDay(ev.start_on) + delta), cal, ev.milestone)
        const p = (await api.post<{ data: { moves: CalPending['moves'] } }>(`/proyectos/${projectKey}/gantt/vista-previa`, { number: ev.number, ...dates })).data.data
        if (p.moves.length && data?.reschedule === 'avisar') { setPending({ ev, ...dates, moves: p.moves }); return }
        await saveMove(ev, dates, data?.reschedule === 'automatico')
      } else {
        await api.patch(`/proyectos/${projectKey}/incidencias/${ev.number}`, { due_on: cal ? snapWorkday(iso, cal, -1) : iso, row_version: ev.row_version })
        setToast(`${ev.title.split(' ')[0]}: vence el ${fmt(iso)}.`)
        await page.reload()
      }
    } catch (e) {
      const err = readError(e)
      if (err.status === 409) setConflict(err.message)
      else setToast(err.message)
    }
  }
  const saveMove = async (ev: CalEvent, dates: { start_on: string; due_on: string }, cascade: boolean) => {
    try {
      const r = await api.post<{ message: string }>(`/proyectos/${projectKey}/gantt/mover`, { number: ev.number, ...dates, row_version: ev.row_version, cascade })
      setPending(null)
      setToast(r.data.message)
      await page.reload()
    } catch (e) {
      const err = readError(e)
      setPending(null)
      if (err.status === 409) setConflict(err.message)
      else setToast(err.message)
    }
  }
  const evLink = (e: CalEvent, k: number) => (
    <Link key={k} to={e.link} className={`cal-ev ev-${e.kind}${e.late ? ' late' : ''}${e.done ? ' done' : ''}${canDrag && e.number ? ' drag' : ''}`} title={`${KIND[e.kind]}: ${e.title}${canDrag && e.number ? ' · arrástrala a otro día o usa Alt + flechas' : ''}`}
      draggable={canDrag && !!e.number} onDragStart={(ev) => { ev.dataTransfer.setData('text/plain', e.link); setDragging(e) }} onDragEnd={() => setDragging(null)}
      onKeyDown={(ev) => { if (canDrag && e.number && ev.altKey && (ev.key === 'ArrowLeft' || ev.key === 'ArrowRight')) { ev.preventDefault(); void dropOn(e, cal ? addWorkdays(e.date, ev.key === 'ArrowRight' ? 1 : -1, cal) : toIso(toDay(e.date) + (ev.key === 'ArrowRight' ? 1 : -1))) } }}>
      {e.title}
    </Link>
  )
  const days = Array.from({ length: range.to - range.from + 1 }, (_, n) => toIso(range.from + n))

  return (
    <>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>{intro}</p>
      <ConflictNotice message={conflict} onReload={() => { setConflict(null); void page.reload() }} />
      <Card>
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <h2 style={{ margin: 0, fontSize: 17, flex: '1 1 200px' }}>{title.charAt(0).toUpperCase() + title.slice(1)}</h2>
          <Button small onClick={() => step(-1)} aria-label="Anterior">‹</Button>
          <Button small onClick={() => setAnchor(todayIso())}>Hoy</Button>
          <Button small onClick={() => step(1)} aria-label="Siguiente">›</Button>
          <div className="seg" role="group" aria-label="Vista">
            <button type="button" className={view === '2s' ? 'on' : ''} onClick={() => setView('2s')}>2 semanas</button>
            <button type="button" className={view === 'mes' ? 'on' : ''} onClick={() => setView('mes')}>Mes</button>
            <button type="button" className={view === 'agenda' ? 'on' : ''} onClick={() => setView('agenda')}>Agenda</button>
          </div>
        </div>
        <div className="cal-legend">
          {(Object.keys(KIND) as CalEvent['kind'][]).map((k) => (
            <label key={k} className="cal-filter"><input type="checkbox" checked={kinds.has(k)} onChange={() => setKinds((s) => { const n = new Set(s); if (n.has(k)) n.delete(k); else n.add(k); return n })} /> <i className={`ev-${k}`} /> {KIND[k]}</label>
          ))}
          <label className="cal-filter"><input type="checkbox" checked={openOnly} onChange={(e) => setOpenOnly(e.target.checked)} /> Solo pendientes</label>
          {people && people.length > 0 && (
            <select className="in" style={{ width: 'auto', padding: '3px 6px', fontSize: 12.5 }} aria-label="Persona" value={person} onChange={(e) => setPerson(e.target.value)}>
              <option value="">Todas las personas</option>
              {people.map((p) => <option key={p.user_id} value={p.user_id}>{p.name}</option>)}
            </select>
          )}
          {cal && <span><i className="cal-hol" /> Feriado o no hábil</span>}
        </div>
        {!data ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : view === 'agenda' ? (
          <div className="cal-agenda">
            {days.filter((iso) => (byDay.get(iso) ?? []).length || cal?.holidays[iso]).map((iso) => (
              <div key={iso} className={`cal-ag-day${iso === today ? ' today' : ''}`}>
                <div className="cal-ag-date"><b>{((s) => s.charAt(0).toUpperCase() + s.slice(1))(fmt(iso, { weekday: 'long', day: 'numeric', month: 'long' }))}</b>{cal?.holidays[iso] && <span className="muted"> · {cal.holidays[iso]}</span>}</div>
                <div className="cal-ag-evs">{(byDay.get(iso) ?? []).map(evLink)}</div>
              </div>
            ))}
            {events.length === 0 && <p className="muted" style={{ margin: 0 }}>Nada en estas fechas.</p>}
          </div>
        ) : (
          <div className="cal">
            {['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'].map((d) => <div key={d} className="cal-dow">{d}</div>)}
            {days.map((iso) => {
              const outside = view === 'mes' && new Date(iso + 'T12:00:00').getMonth() !== month.getUTCMonth()
              return (
                <div key={iso} className={`cal-day${iso === today ? ' today' : ''}${outside ? ' out' : ''}${nonWorking(iso) ? ' nw' : ''}${dragging ? ' droppable' : ''}`} title={cal?.holidays[iso]}
                  onDragOver={(ev) => { if (dragging) ev.preventDefault() }} onDrop={(ev) => { ev.preventDefault(); if (dragging) void dropOn(dragging, iso) }}>
                  <span className="cal-num">{+iso.slice(8, 10)}{cal?.holidays[iso] && <span className="cal-hol-name"> {cal.holidays[iso]}</span>}</span>
                  {(byDay.get(iso) ?? []).map(evLink)}
                </div>
              )
            })}
          </div>
        )}
        {data && view !== 'agenda' && events.length === 0 && <p className="muted" style={{ margin: 0 }}>Nada en estas fechas.</p>}
      </Card>
      {pending && (
        <Modal title="Esto mueve otras tareas" open onClose={() => setPending(null)} footer={<>
          <Button onClick={() => setPending(null)}>Cancelar</Button>
          <Button onClick={() => void saveMove(pending.ev, pending, false)}>Solo esta</Button>
          <Button variant="primary" onClick={() => void saveMove(pending.ev, pending, true)}>Mover las siguientes</Button>
        </>}>
          <p style={{ margin: 0 }}>Pasa al {fmt(pending.start_on, { day: 'numeric', month: 'long' })} – {fmt(pending.due_on, { day: 'numeric', month: 'long' })}. Se moverán {pending.moves.length} tarea(s):</p>
          <ul style={{ margin: 0, paddingLeft: 18, fontSize: 14 }}>{pending.moves.map((m) => <li key={m.id}><b>{m.key}</b> {m.title}: {fmt(m.to[0])} – {fmt(m.to[1])}</li>)}</ul>
        </Modal>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </>
  )
}

export function ProjectCalendarPage() {
  const { project } = useProject()
  const members = useMembers(project.key)
  return <ProjectShell title="Calendario"><CalendarView url={`/proyectos/${project.key}/calendario`} projectKey={project.key} people={members} intro="Vencimientos, entregas, fin de sprints y plazos de corrección de hallazgos. Arrastra una incidencia a otro día para moverla (mismas reglas que el Gantt)." /></ProjectShell>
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
