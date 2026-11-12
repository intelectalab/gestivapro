import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { DndContext, KeyboardSensor, PointerSensor, closestCenter, useSensor, useSensors, type DragEndEvent } from '@dnd-kit/core'
import { SortableContext, arrayMove, rectSortingStrategy, sortableKeyboardCoordinates, useSortable } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import { Burndown, Donut, HBars, VBars, type BurnPoint, type Datum } from '../../components/charts/Charts'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Kpi, KpiGrid } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { exportUrl, type Filters } from './exportUrl'
import './reports.css'

// ---------- Tipos ----------

type Template = { key: string; title: string; subtitle: string; security: boolean }
type Schedule = { id: number; report: string; title: string; frequency: 'semanal' | 'mensual'; filters: Filters; last_sent_at: string | null; last_error: string | null }
type Index = { templates: Template[]; coming: { title: string; subtitle: string; sprint: string }[]; projects: { key: string; name: string }[]; people: { id: number; name: string }[]; schedules: Schedule[] }
type Chart = { kind: 'bar' | 'donut'; unit?: string; max?: number; series: Datum[] } | null
type Report = { key: string; title: string; subtitle: string; how?: string[]; filters: Record<string, string>; columns: string[]; rows: (string | number | null)[][]; summary: { label: string; value: string | number }[]; chart: Chart }

// ---------- Apoyo ----------

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const FORMATS = [['pdf', 'PDF'], ['xlsx', 'Excel'], ['csv', 'CSV']] as const

/** Botones de descarga reutilizables (Lista, Hallazgos, Filtros). */
export function ExportButtons({ report, filters, formats = ['xlsx', 'pdf'] }: { report: string; filters: Filters; formats?: ('pdf' | 'xlsx' | 'csv')[] }) {
  return (
    <>
      {FORMATS.filter(([f]) => formats.includes(f)).map(([f, label]) => (
        <a key={f} className="btn s" href={exportUrl(report, f, filters)} download>
          {label}
        </a>
      ))}
    </>
  )
}

function period(kind: string): { from?: string; to?: string } {
  const t = new Date()
  if (kind === 'mes') return { from: iso(new Date(t.getFullYear(), t.getMonth(), 1)), to: iso(t) }
  if (kind === '3meses') return { from: iso(new Date(t.getFullYear(), t.getMonth() - 2, 1)), to: iso(t) }
  if (kind === 'anio') return { from: iso(new Date(t.getFullYear(), 0, 1)), to: iso(t) }
  return {}
}

function ReportChart({ chart, title }: { chart: Chart; title: string }) {
  if (!chart || !chart.series.length) return null
  if (chart.kind === 'donut') return <Donut data={chart.series} title={title} />
  return <HBars data={chart.series} unit={chart.unit} max={chart.max} title={title} />
}

// ---------- Reportes ----------

/** Centro de reportes (S8-4): plantillas con descarga y envíos programados (S8-5). */
export function ReportsPage() {
  const { data, error, reload } = useApi<Index>('/reportes')
  const [toast, setToast] = useState<string | null>(null)
  const [scheduling, setScheduling] = useState(false)

  const remove = async (s: Schedule) => {
    if (!window.confirm(`¿Quitar el envío ${s.frequency} de «${s.title}»?`)) return
    try {
      const { data: r } = await api.delete(`/reportes-programados/${s.id}`)
      setToast(r.message)
      void reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  return (
    <AppShell crumb="Proyectos" title="Reportes" actions={data && <Button variant="primary" onClick={() => setScheduling(true)}>Programar envío</Button>}>
      <p className="muted" style={{ margin: 0 }}>Centro de reportes: elige una plantilla y descárgala en PDF, Excel o CSV. Solo incluye lo que puedes ver.</p>
      {error && <Notice>{error}</Notice>}
      {data && (
        <>
          <div className="rp-grid">
            {data.templates.map((t) => (
              <section key={t.key} className="card rp-card">
                <h2>{t.title}</h2>
                <p className="muted">{t.subtitle}</p>
                <div className="rp-actions">
                  <ExportButtons report={t.key} filters={{}} formats={['pdf', 'xlsx', 'csv']} />
                  <Link className="btn s p" to={`/reportes/${t.key}`}>Ver</Link>
                </div>
              </section>
            ))}
            {data.coming.map((c) => (
              <section key={c.title} className="card rp-card rp-off" aria-disabled="true">
                <h2>{c.title}</h2>
                <p className="muted">{c.subtitle}</p>
                <Chip>Llega en {c.sprint}</Chip>
              </section>
            ))}
          </div>
          <Card title="Mis envíos programados">
            {data.schedules.length === 0 ? (
              <p className="muted" style={{ margin: 0 }}>No tienes envíos programados. Con «Programar envío» te llega un reporte en PDF a tu correo cada lunes o el día 1 de cada mes.</p>
            ) : (
              <div className="t-wrap">
                <table className="t">
                  <thead><tr><th>Reporte</th><th>Frecuencia</th><th>Proyectos</th><th>Último envío</th><th /></tr></thead>
                  <tbody>
                    {data.schedules.map((s) => (
                      <tr key={s.id}>
                        <td>{s.title}{s.last_error && <div className="rp-err">{s.last_error}</div>}</td>
                        <td>{s.frequency === 'semanal' ? 'Cada lunes' : 'El día 1 de cada mes'}</td>
                        <td>{s.filters.projects?.length ? s.filters.projects.join(', ') : 'Todos'}</td>
                        <td>{s.last_sent_at ? new Date(s.last_sent_at).toLocaleDateString('es-PE') : '—'}</td>
                        <td><Button small onClick={() => void remove(s)}>Quitar</Button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
          <ScheduleModal open={scheduling} index={data} onClose={() => setScheduling(false)} onDone={(m) => { setScheduling(false); setToast(m); void reload() }} />
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function ScheduleModal({ open, index, onClose, onDone }: { open: boolean; index: Index; onClose: () => void; onDone: (m: string) => void }) {
  const [report, setReport] = useState(index.templates[0]?.key ?? 'avance')
  const [frequency, setFrequency] = useState<'semanal' | 'mensual'>('semanal')
  const [projects, setProjects] = useState<string[]>([])
  const [err, setErr] = useState<string | null>(null)
  const save = async () => {
    try {
      const { data } = await api.post('/reportes-programados', { report, frequency, filters: projects.length ? { projects } : {} })
      onDone(data.message)
    } catch (e) {
      setErr(readError(e).message)
    }
  }
  return (
    <Modal title="Programar envío" open={open} onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Programar</Button></>}>
      {err && <Notice>{err}</Notice>}
      <SelectField label="Reporte" value={report} onChange={(e) => setReport(e.target.value)}>
        {index.templates.map((t) => <option key={t.key} value={t.key}>{t.title}</option>)}
      </SelectField>
      <SelectField label="Frecuencia" value={frequency} onChange={(e) => setFrequency(e.target.value as 'semanal' | 'mensual')}>
        <option value="semanal">Semanal (cada lunes, con la semana anterior)</option>
        <option value="mensual">Mensual (el día 1, con el mes anterior)</option>
      </SelectField>
      <ProjectPicker projects={index.projects} value={projects} onChange={setProjects} />
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>Te llega a tu correo con el PDF adjunto. Solo se envía a ti.</p>
    </Modal>
  )
}

function ProjectPicker({ projects, value, onChange }: { projects: { key: string; name: string }[]; value: string[]; onChange: (v: string[]) => void }) {
  return (
    <fieldset className="rp-picker">
      <legend>Proyectos {value.length ? `(${value.length})` : '(todos)'}</legend>
      <div>
        {projects.map((p) => (
          <label key={p.key}>
            <input type="checkbox" checked={value.includes(p.key)} onChange={(e) => onChange(e.target.checked ? [...value, p.key] : value.filter((k) => k !== p.key))} />
            {p.name}
          </label>
        ))}
      </div>
    </fieldset>
  )
}

// ---------- Detalle de reporte ----------

const PAGE = 50
const CHART_TITLE: Record<string, string> = { avance: 'Avance por proyecto', horas: 'Horas registradas por proyecto', sprints: 'Velocidad por sprint cerrado', hallazgos: 'Hallazgos por prioridad', sla: 'Plazos de corrección', entregas: 'Semáforo de entregas' }

/** Un reporte con sus filtros, resumen, gráfico, tabla y descargas con los mismos filtros. */
export function ReportDetailPage() {
  const { key = '' } = useParams()
  const { data: index } = useApi<Index>('/reportes')
  const [filters, setFilters] = useState<Filters>({})
  const [periodKind, setPeriodKind] = useState('mes')
  const [report, setReport] = useState<Report | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [page, setPage] = useState(1)
  const usesPeriod = key === 'horas' || key === 'sla'
  const effective: Filters = useMemo(() => ({ ...filters, ...(usesPeriod && periodKind !== 'otro' ? period(periodKind) : {}) }), [filters, periodKind, usesPeriod])

  useEffect(() => {
    let alive = true
    api.get<{ data: Report }>(`/reportes/${key}`, { params: effective })
      .then(({ data }) => alive && (setReport(data.data), setError(null), setPage(1)))
      .catch((e) => alive && setError(readError(e).message))
    return () => {
      alive = false
    }
  }, [key, effective])

  const pages = Math.max(1, Math.ceil((report?.rows.length ?? 0) / PAGE))
  const set = (patch: Filters) => setFilters((f) => ({ ...f, ...patch }))

  return (
    <AppShell crumb="Proyectos › Reportes" title={report?.title ?? 'Reporte'} actions={<span className="rp-actions">{FORMATS.map(([f, label]) => <a key={f} className="btn" href={exportUrl(key, f, effective)} download>{label}</a>)}</span>}>
      <p className="muted" style={{ margin: 0 }}>{report?.subtitle ?? ''} · Solo incluye lo que puedes ver.</p>
      {report?.how && report.how.length > 0 && (
        <details className="rp-how">
          <summary>Cómo se calcula</summary>
          <ul style={{ margin: '6px 0 0', paddingLeft: 18, fontSize: 14 }}>{report.how.map((h) => <li key={h}>{h}</li>)}</ul>
        </details>
      )}
      {error && <Notice>{error}</Notice>}
      <Card title="Filtros">
        <div className="rp-filters">
          {index && <ProjectPicker projects={index.projects} value={filters.projects ?? []} onChange={(v) => set({ projects: v.length ? v : undefined })} />}
          <div className="rp-filter-col">
            {usesPeriod && (
              <SelectField label="Periodo" value={periodKind} onChange={(e) => setPeriodKind(e.target.value)}>
                <option value="mes">Este mes</option>
                <option value="3meses">Últimos 3 meses</option>
                <option value="anio">Este año</option>
                <option value="otro">Personalizado</option>
              </SelectField>
            )}
            {usesPeriod && periodKind === 'otro' && (
              <div className="rp-dates">
                <TextField label="Desde" type="date" value={filters.from ?? ''} onChange={(e) => set({ from: e.target.value || undefined })} />
                <TextField label="Hasta" type="date" value={filters.to ?? ''} onChange={(e) => set({ to: e.target.value || undefined })} />
              </div>
            )}
            {(key === 'horas' || key === 'incidencias') && index && (
              <SelectField label="Responsable" value={filters.assignee_id ?? ''} onChange={(e) => set({ assignee_id: e.target.value ? Number(e.target.value) : undefined })}>
                <option value="">Todos</option>
                {index.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </SelectField>
            )}
            {key === 'hallazgos' && (
              <>
                <SelectField label="Prioridad" value={filters.priority ?? ''} onChange={(e) => set({ priority: e.target.value || undefined })}>
                  <option value="">Todas</option><option value="critica">Crítica</option><option value="alta">Alta</option><option value="media">Media</option><option value="baja">Baja</option>
                </SelectField>
                <SelectField label="Estado" value={filters.state ?? 'abiertos'} onChange={(e) => set({ state: e.target.value })}>
                  <option value="abiertos">Abiertos</option><option value="todos">Todos</option>
                </SelectField>
              </>
            )}
          </div>
        </div>
      </Card>
      {report && (
        <>
          {report.summary.length > 0 && <KpiGrid>{report.summary.map((s) => <Kpi key={s.label} value={s.value} label={s.label} />)}</KpiGrid>}
          {report.chart && report.chart.series.length > 0 && <Card title={CHART_TITLE[report.key] ?? 'Gráfico'}><ReportChart chart={report.chart} title={report.title} /></Card>}
          <Card title={`Detalle (${report.rows.length} filas)`}>
            <div className="rp-applied">{Object.entries(report.filters).map(([k, v]) => <span key={k}><b>{k}:</b> {v}</span>)}</div>
            {report.rows.length === 0 ? (
              <EmptyState title="Sin datos con estos filtros" />
            ) : (
              <>
                <div className="t-wrap">
                  <table className="t">
                    <thead><tr>{report.columns.map((c) => <th key={c}>{c}</th>)}</tr></thead>
                    <tbody>{report.rows.slice((page - 1) * PAGE, page * PAGE).map((r, i) => <tr key={i}>{r.map((v, j) => <td key={j}>{v ?? '—'}</td>)}</tr>)}</tbody>
                  </table>
                </div>
                {pages > 1 && (
                  <div className="rp-pager">
                    <Button small disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</Button>
                    <span>Página {page} de {pages}</span>
                    <Button small disabled={page >= pages} onClick={() => setPage(page + 1)}>Siguiente</Button>
                  </div>
                )}
              </>
            )}
          </Card>
        </>
      )}
    </AppShell>
  )
}

// ---------- Mi dashboard ----------

type Widget = { type: string; projects: string[] }
type DashboardRow = { id: number; name: string; shared?: boolean; widgets: Widget[]; owner?: string }
type DashData = { mine: DashboardRow[]; shared: DashboardRow[]; widgets: { key: string; name: string }[]; coming: { name: string; sprint: string }[] }

/** Mi dashboard (S8-3): widgets configurables, varios dashboards, compartir en solo lectura. */
export function DashboardsPage() {
  const { data, error, reload } = useApi<DashData>('/dashboards')
  const [params, setParams] = useSearchParams()
  const [toast, setToast] = useState<string | null>(null)
  const [adding, setAdding] = useState(false)
  const [editing, setEditing] = useState<number | null>(null)
  const [projects, setProjects] = useState<{ key: string; name: string }[]>([])
  const navigate = useNavigate()

  useEffect(() => {
    api.get<{ data: Index }>('/reportes').then(({ data }) => setProjects(data.data.projects)).catch(() => undefined)
  }, [])

  const all = data ? [...data.mine, ...data.shared] : []
  const current = all.find((d) => String(d.id) === params.get('d')) ?? data?.mine[0]
  const own = !!current && !!data?.mine.some((d) => d.id === current.id)
  const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 6 } }), useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }))

  const save = async (patch: Partial<DashboardRow>, message?: string) => {
    if (!current) return
    try {
      await api.put(`/dashboards/${current.id}`, patch)
      if (message) setToast(message)
      void reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  const create = async () => {
    const name = window.prompt('Nombre del dashboard nuevo', 'Seguridad')
    if (!name) return
    try {
      const { data: r } = await api.post('/dashboards', { name, widgets: [] })
      await reload()
      setParams({ d: String(r.data.id) })
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  const rename = () => {
    const name = current && window.prompt('Nuevo nombre', current.name)
    if (name) void save({ name }, 'Dashboard guardado.')
  }
  const remove = async () => {
    if (!current || !window.confirm(`¿Quitar el dashboard «${current.name}»?`)) return
    try {
      await api.delete(`/dashboards/${current.id}`)
      navigate('/dashboards')
      void reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  const onDragEnd = (e: DragEndEvent) => {
    if (!current || !e.over || e.active.id === e.over.id) return
    const ids = current.widgets.map((_, i) => `w${i}`)
    void save({ widgets: arrayMove(current.widgets, ids.indexOf(String(e.active.id)), ids.indexOf(String(e.over.id))) })
  }

  return (
    <AppShell
      crumb="Proyectos › Dashboards"
      title={current?.name ?? 'Mi dashboard'}
      actions={own && (
        <span className="rp-actions">
          <Button variant="primary" onClick={() => setAdding(true)}>+ Agregar widget</Button>
          <label className="rp-share"><input type="checkbox" checked={!!current?.shared} onChange={(e) => void save({ shared: e.target.checked }, e.target.checked ? 'Compartido con la organización (solo lectura).' : 'Ya no está compartido.')} /> Compartir</label>
        </span>
      )}
    >
      <p className="muted" style={{ margin: 0 }}>Agrega, quita y ordena widgets arrastrándolos. Un dashboard compartido lo ve la organización en solo lectura, cada quien con sus propios datos.</p>
      {error && <Notice>{error}</Notice>}
      {data && (
        <div className="rp-dash-bar">
          <SelectField label="Dashboard" value={current?.id ?? ''} onChange={(e) => setParams({ d: e.target.value })}>
            <optgroup label="Mis dashboards">{data.mine.map((d) => <option key={d.id} value={d.id}>{d.name}{d.shared ? ' (compartido)' : ''}</option>)}</optgroup>
            {data.shared.length > 0 && <optgroup label="Compartidos conmigo">{data.shared.map((d) => <option key={d.id} value={d.id}>{d.name} · de {d.owner}</option>)}</optgroup>}
          </SelectField>
          <span className="rp-actions">
            <Button small onClick={() => void create()}>Nuevo dashboard</Button>
            {own && <Button small onClick={rename}>Renombrar</Button>}
            {own && data.mine.length > 1 && <Button small onClick={() => void remove()}>Quitar</Button>}
          </span>
        </div>
      )}
      {current && !own && <Notice tone="info">Dashboard de {current.owner}, en solo lectura. Ves tus propios datos: compartir no da acceso a proyectos que no ves.</Notice>}
      {current && current.widgets.length === 0 && <EmptyState title="Este dashboard no tiene widgets">{own ? 'Usa «+ Agregar widget».' : ''}</EmptyState>}
      {current && current.widgets.length > 0 && data && (
        <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={onDragEnd}>
          <SortableContext items={current.widgets.map((_, i) => `w${i}`)} strategy={rectSortingStrategy}>
            <div className="rp-widgets">
              {current.widgets.map((w, i) => (
                <WidgetCard key={`${current.id}-${i}-${w.type}`} id={`w${i}`} widget={w} name={data.widgets.find((x) => x.key === w.type)?.name ?? w.type} editable={own}
                  onRemove={() => void save({ widgets: current.widgets.filter((_, j) => j !== i) }, 'Widget quitado.')}
                  onConfigure={() => setEditing(i)} />
              ))}
            </div>
          </SortableContext>
        </DndContext>
      )}
      {data && current && own && (
        <WidgetModal open={adding} title="Agregar widget" catalog={data.widgets} coming={data.coming} projects={projects} onClose={() => setAdding(false)}
          onSave={(w) => { setAdding(false); void save({ widgets: [...current.widgets, w] }, 'Widget agregado.') }} />
      )}
      {data && current && own && editing !== null && current.widgets[editing] && (
        <WidgetModal open title="Configurar widget" catalog={data.widgets} coming={[]} projects={projects} initial={current.widgets[editing]} onClose={() => setEditing(null)}
          onSave={(w) => { const i = editing; setEditing(null); void save({ widgets: current.widgets.map((x, j) => (j === i ? w : x)) }, 'Widget guardado.') }} />
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function WidgetModal({ open, title, catalog, coming, projects, initial, onClose, onSave }: { open: boolean; title: string; catalog: { key: string; name: string }[]; coming: { name: string; sprint: string }[]; projects: { key: string; name: string }[]; initial?: Widget; onClose: () => void; onSave: (w: Widget) => void }) {
  const [type, setType] = useState(initial?.type ?? catalog[0]?.key ?? '')
  const [keys, setKeys] = useState<string[]>(initial?.projects ?? [])
  return (
    <Modal title={title} open={open} onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => onSave({ type, projects: keys })}>{initial ? 'Guardar' : 'Agregar'}</Button></>}>
      <SelectField label="Widget" value={type} onChange={(e) => setType(e.target.value)} disabled={!!initial}>
        {catalog.map((w) => <option key={w.key} value={w.key}>{w.name}</option>)}
        {coming.map((c) => <option key={c.name} disabled>{c.name} · llega en {c.sprint}</option>)}
      </SelectField>
      <ProjectPicker projects={projects} value={keys} onChange={setKeys} />
    </Modal>
  )
}

function WidgetCard({ id, widget, name, editable, onRemove, onConfigure }: { id: string; widget: Widget; name: string; editable: boolean; onRemove: () => void; onConfigure: () => void }) {
  const { attributes, listeners, setNodeRef, transform, transition } = useSortable({ id, disabled: !editable })
  const q = widget.projects.length ? `?projects=${encodeURIComponent(widget.projects.join(','))}` : ''
  const { data, error } = useApi<{ data: unknown; projects: number }>(`/widgets/${widget.type}${q}`)
  return (
    <section ref={setNodeRef} style={{ transform: CSS.Transform.toString(transform), transition }} className="card rp-widget">
      <header>
        {editable && <button className="drag" aria-label={`Mover ${name}`} {...attributes} {...listeners}>⠿</button>}
        <h2>{name}</h2>
      </header>
      <p className="muted rp-scope">{widget.projects.length ? widget.projects.join(', ') : 'Todos los proyectos que ves'}</p>
      {error && <Notice>{error}</Notice>}
      {!data && !error && <p className="muted rp-scope">Cargando…</p>}
      {data && <WidgetBody type={widget.type} data={data.data} name={name} />}
      {editable && (
        <span className="rp-widget-tools">
          <Button small onClick={onConfigure}>Configurar</Button>
          <Button small onClick={onRemove}>Quitar</Button>
        </span>
      )}
    </section>
  )
}

const TONE_FOR: Record<string, string> = { 'Por hacer': 'gris', 'En curso': 'baja', Terminadas: 'ok' }

function WidgetBody({ type, data, name }: { type: string; data: unknown; name: string }) {
  switch (type) {
    case 'issues_by_state':
      return <HBars data={(data as Datum[]).map((d) => ({ ...d, tone: TONE_FOR[d.label] }))} tones title={name} />
    case 'progress':
      return <HBars data={data as Datum[]} unit="%" max={100} title={name} />
    case 'workload':
      return <HBars data={data as Datum[]} unit="h" title={name} />
    case 'findings':
      return <Donut data={data as Datum[]} title={name} />
    case 'hours':
      return <div className="rp-big"><b>{String((data as { total: number }).total).replace('.', ',')} h</b><span>registradas esta semana</span></div>
    case 'sla': {
      const d = data as { overdue: number; soon: number }
      return <div className="rp-pair"><div className="rp-big"><b style={{ color: 'var(--viz-crit)' }}>{d.overdue}</b><span>vencidos</span></div><div className="rp-big"><b>{d.soon}</b><span>vencen en 7 días</span></div></div>
    }
    case 'deliveries': {
      const d = data as { rojo: number; ambar: number; verde: number }
      return (
        <div className="rp-pair rp-three">
          <div className="rp-big"><b><i className="rp-dot" style={{ background: 'var(--viz-crit)' }} />{d.rojo}</b><span>en rojo</span></div>
          <div className="rp-big"><b><i className="rp-dot" style={{ background: 'var(--viz-media)' }} />{d.ambar}</b><span>en ámbar</span></div>
          <div className="rp-big"><b><i className="rp-dot" style={{ background: 'var(--viz-ok)' }} />{d.verde}</b><span>en verde</span></div>
        </div>
      )
    }
    case 'ai_risk': {
      const rows = data as { label: string; value: number; level: string; key: string }[]
      return rows.length ? (
        <HBars data={rows.map((r) => ({ label: r.label, value: r.value, tone: r.level === 'alto' ? 'critica' : r.level === 'medio' ? 'media' : 'ok' }))} max={100} tones title={name} />
      ) : <p className="muted" style={{ margin: 0 }}>Ningún proyecto tiene un repositorio con datos todavía.</p>
    }
    case 'due_this_week': {
      const rows = data as { key: string; title: string; due_on: string }[]
      return rows.length ? (
        <ul className="rp-list">{rows.map((r) => <li key={r.key}><Link to={`/proyectos/${r.key.split('-')[0]}/incidencias/${r.key.split('-')[1]}`}>{r.key}</Link> {r.title} <span className="muted">· {r.due_on.slice(8, 10)}/{r.due_on.slice(5, 7)}</span></li>)}</ul>
      ) : <p className="muted" style={{ margin: 0 }}>Nada vence esta semana.</p>
    }
    case 'burndown': {
      const b = data as ({ sprint: string; project: string; exact: boolean; days: BurnPoint[]; total: number } | null)
      if (!b) return <p className="muted" style={{ margin: 0 }}>No hay un sprint activo.</p>
      return <>{!b.exact && <p className="muted rp-scope">Aproximado: calculado con las fechas de cierre.</p>}<p className="rp-scope">{b.project} · {b.sprint}</p><Burndown days={b.days} total={b.total} title={name} /></>
    }
  }
  return null
}

// ---------- Informes del proyecto ----------

type ProjectReport = {
  sprints: { id: number; name: string; status: string }[]
  sprint: { id: number; name: string; start_on: string | null; end_on: string | null } | null
  burndown: { exact: boolean; days: BurnPoint[]; total: number } | null
  velocity: Datum[]
  by_type: { type: string; open: number; closed: number }[]
  security: Datum[] | null
}

/** Proyecto · Informes (S8): burndown, velocidad, incidencias por tipo y hallazgos por prioridad. */
export function ProjectReportsBody({ projectKey }: { projectKey: string }) {
  const [sprintId, setSprintId] = useState<string>('')
  const { data, error } = useApi<ProjectReport>(`/proyectos/${projectKey}/informes${sprintId ? `?sprint_id=${sprintId}` : ''}`)
  return (
    <>
      <p className="muted" style={{ margin: 0 }}>Burndown, velocidad, distribución y seguridad del proyecto.</p>
      {error && <Notice>{error}</Notice>}
      {data && (
        <div className="rp-two">
          <Card title={`Burndown${data.sprint ? ` · ${data.sprint.name}` : ''}`}>
            {data.sprints.length > 0 && (
              <SelectField label="Sprint" value={sprintId || data.sprint?.id || ''} onChange={(e) => setSprintId(e.target.value)}>
                {data.sprints.map((s) => <option key={s.id} value={s.id}>{s.name} · {s.status}</option>)}
              </SelectField>
            )}
            {data.burndown ? (
              <>
                {!data.burndown.exact && <Notice tone="info">Aproximado: calculado con las fechas de cierre de las incidencias (las fotos diarias empiezan a guardarse desde ahora).</Notice>}
                <Burndown days={data.burndown.days} total={data.burndown.total} title={`Burndown ${data.sprint?.name ?? ''}`} />
              </>
            ) : <p className="muted" style={{ margin: 0 }}>{data.sprint ? 'El sprint no tiene fechas de inicio y fin.' : 'Este proyecto no usa sprints.'}</p>}
          </Card>
          <Card title="Velocidad por sprint">
            {data.velocity.length ? <VBars data={data.velocity} unit="pts" title="Velocidad por sprint" /> : <p className="muted" style={{ margin: 0 }}>Todavía no hay sprints cerrados.</p>}
          </Card>
          <Card title="Por tipo">
            <div className="t-wrap">
              <table className="t">
                <thead><tr><th>Tipo</th><th>Abiertas</th><th>Cerradas</th></tr></thead>
                <tbody>{data.by_type.map((r) => <tr key={r.type}><td>{r.type}</td><td>{r.open}</td><td>{r.closed}</td></tr>)}</tbody>
              </table>
            </div>
          </Card>
          {data.security && (
            <Card title="Seguridad">
              <Donut data={data.security} title="Hallazgos abiertos por prioridad" />
              <Link className="btn s" to={`/proyectos/${projectKey}/seguridad/hallazgos`}>Ver seguridad</Link>
            </Card>
          )}
        </div>
      )}
    </>
  )
}
