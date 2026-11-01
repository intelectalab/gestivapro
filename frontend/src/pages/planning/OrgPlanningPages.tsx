import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, EmptyState, Tabs } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { toCsv } from '../../lib/csv'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { LIGHT_SHORT, type Light } from '../delivery/shared'
import '../delivery/delivery.css'
import './planning.css'

// ---------- Fechas ----------

const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']
const DAYS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1)
const toDate = (iso: string) => new Date(iso.slice(0, 10) + 'T12:00:00')
const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const ddmm = (s: string) => `${s.slice(8, 10)}/${s.slice(5, 7)}`
const addDays = (s: string, n: number) => {
  const d = toDate(s)
  d.setDate(d.getDate() + n)
  return iso(d)
}
const mondayOf = (d: Date) => {
  const x = new Date(d)
  x.setHours(12, 0, 0, 0)
  x.setDate(x.getDate() - ((x.getDay() + 6) % 7))
  return iso(x)
}
const weekLabel = (from: string, to: string) => {
  const a = toDate(from)
  const b = toDate(to)
  return a.getMonth() === b.getMonth() ? `Semana del ${a.getDate()} al ${b.getDate()} de ${MONTHS[b.getMonth()]}` : `Semana del ${a.getDate()} de ${MONTHS[a.getMonth()]} al ${b.getDate()} de ${MONTHS[b.getMonth()]}`
}
const hoursText = (h: number) => String(Math.round(h * 100) / 100).replace('.', ',')

function WeekNav({ label, onPrev, onNext, onToday }: { label: string; onPrev: () => void; onNext: () => void; onToday?: () => void }) {
  return (
    <div className="pl-nav">
      <span className="pl-nav-btns">
        <Button small onClick={onPrev} aria-label="Anterior">‹</Button>
        <Button small onClick={onNext} aria-label="Siguiente">›</Button>
        {onToday && <Button small onClick={onToday}>Hoy</Button>}
      </span>
      <h2>{label}</h2>
    </div>
  )
}

// ---------- Hoja de ruta ----------

type RoadVersion = { id: number; name: string; release_on: string; status: string; late: boolean }
type Roadmap = { months: string[]; rows: { key: string; name: string; versions: RoadVersion[] }[] }

/** Hoja de ruta (S6): versiones de todos los proyectos por mes. */
export function RoadmapPage() {
  const [from, setFrom] = useState(() => iso(new Date()).slice(0, 7))
  const { data, error } = useApi<Roadmap>(`/hoja-de-ruta?from=${from}&months=3`)
  const shift = (n: number) => {
    const d = toDate(from + '-01')
    d.setMonth(d.getMonth() + n)
    setFrom(iso(d).slice(0, 7))
  }
  const months = data?.months ?? []
  const first = months[0]
  const last = months[months.length - 1]
  const name = (m: string) => MONTHS[Number(m.slice(5)) - 1]
  const title = !first ? 'Cargando…' : first.slice(0, 4) === last.slice(0, 4) ? `${cap(name(first))} a ${name(last)} de ${last.slice(0, 4)}` : `${cap(name(first))} de ${first.slice(0, 4)} a ${name(last)} de ${last.slice(0, 4)}`

  return (
    <AppShell crumb="Proyectos" title="Hoja de ruta" actions={<></>}>
      <p className="muted pl-intro">Versiones planificadas de todos los proyectos por mes.</p>
      {error && <EmptyState title={error} />}
      <section className="card pl-card">
        <WeekNav label={title} onPrev={() => shift(-1)} onNext={() => shift(1)} onToday={() => setFrom(iso(new Date()).slice(0, 7))} />
        <div className="pl-road-wrap">
          <div className="pl-road" style={{ gridTemplateColumns: `minmax(140px, 200px) repeat(${months.length || 3}, minmax(120px, 1fr))` }}>
            <b />
            {months.map((m) => <b key={m}>{cap(MONTHS[Number(m.slice(5)) - 1])}</b>)}
            {data?.rows.map((r) => (
              <RoadRow key={r.key} row={r} months={months} />
            ))}
          </div>
        </div>
        {data && data.rows.length === 0 && <p className="muted" style={{ margin: 0 }}>No hay versiones con fecha en estos meses. Ponles fecha en Versiones de cada proyecto.</p>}
        <p className="muted" style={{ margin: 0, fontSize: 12 }}>
          <span className="pl-ver liberada">liberada</span> <span className="pl-ver">planificada o en curso</span> <span className="pl-ver late">vencida sin liberar</span>
        </p>
      </section>
    </AppShell>
  )
}

function RoadRow({ row, months }: { row: Roadmap['rows'][number]; months: string[] }) {
  return (
    <>
      <Link to={`/proyectos/${row.key}/versiones`} className="pl-road-name">{row.name}</Link>
      {months.map((m) => (
        <span key={m} className="pl-road-cell">
          {row.versions.filter((v) => v.release_on.startsWith(m)).map((v) => (
            <Link key={v.id} to={`/proyectos/${row.key}/entrega?version_id=${v.id}`} className={`pl-ver${v.status === 'liberada' ? ' liberada' : v.late ? ' late' : ''}`} title={`Versión ${v.name} · ${v.status}`}>
              v{v.name} · {ddmm(v.release_on)}
            </Link>
          ))}
        </span>
      ))}
    </>
  )
}

// ---------- Objetivos ----------

type KR = { id: number; title: string; kind: 'manual' | 'auto'; metric: string | null; target: number; current: number; unit: string; value: number | null; progress: number | null }
type Objective = { id: number; title: string; description: string | null; period: string; owner: { id: number; name: string } | null; progress: number | null; key_results: KR[]; projects: { key: string; name: string }[] }
type ObjectivesData = { period: string; periods: string[]; objectives: Objective[]; metrics: { key: string; label: string }[]; projects: { id: number; key: string; name: string }[]; people: { id: number; name: string }[]; can_manage: boolean }

const barColor = (p: number | null) => (p === null ? '#94A3B8' : p >= 100 ? '#22A55A' : p >= 50 ? '#2F80D1' : p > 0 ? '#F4B400' : '#94A3B8')
const periodLabel = (p: string) => `${p.slice(6)}.º trimestre de ${p.slice(0, 4)}`

/** Objetivos (S6): objetivos del trimestre con resultados clave manuales o automáticos. */
export function ObjectivesPage() {
  const [period, setPeriod] = useState<string | null>(null)
  const { data, error, reload } = useApi<ObjectivesData>(`/objetivos${period ? `?period=${period}` : ''}`)
  const [editing, setEditing] = useState<Objective | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  return (
    <AppShell crumb="Proyectos" title="Objetivos" actions={data?.can_manage ? <Button variant="accent" onClick={() => setEditing('new')}>+ Nuevo objetivo</Button> : <></>}>
      <div className="pl-head">
        <p className="muted pl-intro">Objetivos del trimestre y sus resultados clave, vinculados a proyectos.</p>
        {data && (
          <label className="pl-inline">
            Trimestre{' '}
            <select className="in" value={data.period} onChange={(e) => setPeriod(e.target.value)} aria-label="Trimestre">
              {data.periods.map((p) => <option key={p} value={p}>{periodLabel(p)}</option>)}
            </select>
          </label>
        )}
      </div>
      {error && <EmptyState title={error} />}
      {data && data.objectives.length === 0 && <EmptyState title="Todavía no hay objetivos en este trimestre.">{data.can_manage && <p className="muted">Crea uno con «+ Nuevo objetivo».</p>}</EmptyState>}
      {data?.objectives.map((o) => (
        <section key={o.id} className="card pl-card" aria-label={o.title}>
          <div className="pl-obj-head">
            <div style={{ flex: '1 1 260px', minWidth: 0 }}>
              <h2>{o.title}</h2>
              {o.description && <p className="muted" style={{ margin: '4px 0 0', fontSize: 13 }}>{o.description}</p>}
              <p className="muted" style={{ margin: '4px 0 0', fontSize: 12 }}>
                {o.owner ? `Responsable: ${o.owner.name}` : 'Sin responsable'}
                {o.projects.length > 0 && <> · {o.projects.map((p, i) => <span key={p.key}>{i > 0 && ', '}<Link to={`/proyectos/${p.key}/resumen`}>{p.name}</Link></span>)}</>}
              </p>
            </div>
            <b className="pl-obj-pct">{o.progress === null ? '—' : `${o.progress}%`}</b>
            {data.can_manage && <Button small onClick={() => setEditing(o)}>Editar</Button>}
          </div>
          {o.key_results.map((kr) => (
            <KeyResultRow key={kr.id} kr={kr} metrics={data.metrics} canUpdate={data.can_manage} onSaved={(m) => (setToast(m), reload())} />
          ))}
        </section>
      ))}
      {editing && data && <ObjectiveModal value={editing === 'new' ? null : editing} data={data} onClose={() => setEditing(null)} onSaved={(m) => (setEditing(null), setToast(m), reload())} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function KeyResultRow({ kr, metrics, canUpdate, onSaved }: { kr: KR; metrics: ObjectivesData['metrics']; canUpdate: boolean; onSaved: (m: string) => void }) {
  const [value, setValue] = useState(String(kr.current))
  const { busy, error, run } = useSubmit()
  const p = kr.progress
  const save = () => run(async () => {
    const { data } = await api.patch(`/resultados-clave/${kr.id}`, { current: Number(value) })
    onSaved(data.message)
  })
  return (
    <div className="pl-kr">
      <span className="pl-kr-title">
        {kr.title}
        <span className="muted">
          {kr.kind === 'auto' ? `Se calcula solo: ${metrics.find((m) => m.key === kr.metric)?.label.toLowerCase() ?? kr.metric}` : `${hoursText(kr.current)} de ${hoursText(kr.target)} ${kr.unit}`}
          {kr.kind === 'auto' && kr.value === null && ' · sin datos todavía'}
        </span>
      </span>
      <div className="bar" style={{ minWidth: 120, flex: '1 1 160px' }} role="progressbar" aria-valuenow={p ?? 0} aria-valuemin={0} aria-valuemax={100} aria-label={kr.title}>
        <i style={{ width: `${Math.max(p ?? 0, 1)}%`, background: barColor(p) }} />
      </div>
      <b className="pl-kr-pct">{p === null ? '—' : `${p}%`}</b>
      {kr.kind === 'manual' && canUpdate && (
        <span className="pl-kr-edit">
          <input className="in" type="number" min={0} step="any" value={value} onChange={(e) => setValue(e.target.value)} aria-label={`Valor de ${kr.title}`} style={{ width: 90 }} />
          <Button small onClick={save} disabled={busy || value === String(kr.current)}>Actualizar</Button>
          {error && <span className="field-error" style={{ fontSize: 12 }}>{error.fields.current ?? error.message}</span>}
        </span>
      )}
    </div>
  )
}

type KRDraft = { id?: number; title: string; kind: 'manual' | 'auto'; metric: string; target: string; current: string; unit: string }

function ObjectiveModal({ value, data, onClose, onSaved }: { value: Objective | null; data: ObjectivesData; onClose: () => void; onSaved: (m: string) => void }) {
  const [title, setTitle] = useState(value?.title ?? '')
  const [description, setDescription] = useState(value?.description ?? '')
  const [period, setPeriod] = useState(value?.period ?? data.period)
  const [owner, setOwner] = useState(value?.owner ? String(value.owner.id) : '')
  const [projects, setProjects] = useState<number[]>(() => data.projects.filter((p) => value?.projects.some((x) => x.key === p.key)).map((p) => p.id))
  const [krs, setKrs] = useState<KRDraft[]>(() =>
    value?.key_results.map((k) => ({ id: k.id, title: k.title, kind: k.kind, metric: k.metric ?? 'issues_done', target: String(k.target), current: String(k.current), unit: k.unit })) ?? [{ title: '', kind: 'auto', metric: 'deliveries_green', target: '100', current: '0', unit: '%' }],
  )
  const [confirmDelete, setConfirmDelete] = useState(false)
  const { busy, error, run, field } = useSubmit()
  const setKr = (i: number, patch: Partial<KRDraft>) => setKrs((all) => all.map((k, j) => (j === i ? { ...k, ...patch } : k)))
  const [y] = useState(() => new Date().getFullYear())
  const quarters = useMemo(() => {
    return Array.from(new Set([...data.periods, ...[y, y + 1].flatMap((yy) => [1, 2, 3, 4].map((q) => `${yy}-T${q}`))])).sort()
  }, [data.periods, y])

  const save = () => run(async () => {
    const body = {
      title, description: description || null, period, owner_id: owner ? Number(owner) : null, project_ids: projects,
      key_results: krs.map((k) => ({ id: k.id, title: k.title, kind: k.kind, metric: k.kind === 'auto' ? k.metric : null, target: Number(k.target), current: k.kind === 'manual' ? Number(k.current || 0) : null, unit: k.kind === 'auto' ? '%' : k.unit || '%' })),
    }
    const res = value ? await api.put(`/objetivos/${value.id}`, body) : await api.post('/objetivos', body)
    onSaved(res.data.message)
  })
  const remove = () => run(async () => {
    const res = await api.delete(`/objetivos/${value!.id}`)
    onSaved(res.data.message)
  })

  return (
    <Modal title={value ? 'Editar objetivo' : 'Nuevo objetivo'} open onClose={onClose} footer={
      <>
        {value && (confirmDelete ? <Button onClick={remove} disabled={busy}>Sí, quitar</Button> : <Button onClick={() => setConfirmDelete(true)}>Quitar</Button>)}
        <Button onClick={onClose}>Cancelar</Button>
        <Button variant="primary" onClick={save} disabled={busy}>Guardar</Button>
      </>
    }>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <TextField label="Título" value={title} onChange={(e) => setTitle(e.target.value)} error={field('title')} />
      <TextField label="Descripción (opcional)" value={description} onChange={(e) => setDescription(e.target.value)} error={field('description')} />
      <div className="pl-2col">
        <SelectField label="Trimestre" value={period} onChange={(e) => setPeriod(e.target.value)} error={field('period')}>
          {quarters.map((q) => <option key={q} value={q}>{periodLabel(q)}</option>)}
        </SelectField>
        <SelectField label="Responsable" value={owner} onChange={(e) => setOwner(e.target.value)} error={field('owner_id')}>
          <option value="">Sin responsable</option>
          {data.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </SelectField>
      </div>
      <fieldset className="pl-fs">
        <legend>Proyectos vinculados (para los resultados automáticos)</legend>
        <div className="pl-checks">
          {data.projects.map((p) => (
            <label key={p.id}>
              <input type="checkbox" checked={projects.includes(p.id)} onChange={(e) => setProjects((all) => (e.target.checked ? [...all, p.id] : all.filter((x) => x !== p.id)))} /> {p.name}
            </label>
          ))}
        </div>
      </fieldset>
      <fieldset className="pl-fs">
        <legend>Resultados clave</legend>
        {field('key_results') && <span className="field-error">{field('key_results')}</span>}
        {krs.map((k, i) => (
          <div key={i} className="pl-kr-draft">
            <TextField label={`Resultado ${i + 1}`} value={k.title} onChange={(e) => setKr(i, { title: e.target.value })} error={field(`key_results.${i}.title`)} />
            <div className="pl-2col">
              <SelectField label="Cómo se mide" value={k.kind} onChange={(e) => setKr(i, { kind: e.target.value as KRDraft['kind'] })}>
                <option value="auto">Automático (se calcula solo)</option>
                <option value="manual">Manual (alguien escribe el valor)</option>
              </SelectField>
              {k.kind === 'auto' ? (
                <SelectField label="Medida" value={k.metric} onChange={(e) => setKr(i, { metric: e.target.value })} error={field(`key_results.${i}.metric`)}>
                  {data.metrics.map((m) => <option key={m.key} value={m.key}>{m.label}</option>)}
                </SelectField>
              ) : (
                <TextField label="Unidad" value={k.unit} onChange={(e) => setKr(i, { unit: e.target.value })} placeholder="clientes, %, informes" />
              )}
            </div>
            <div className="pl-2col">
              <TextField label={k.kind === 'auto' ? 'Meta (%)' : 'Meta'} type="number" min={0} step="any" value={k.target} onChange={(e) => setKr(i, { target: e.target.value })} error={field(`key_results.${i}.target`)} />
              {k.kind === 'manual' && <TextField label="Valor actual" type="number" min={0} step="any" value={k.current} onChange={(e) => setKr(i, { current: e.target.value })} />}
            </div>
            {krs.length > 1 && <Button small onClick={() => setKrs((all) => all.filter((_, j) => j !== i))}>Quitar este resultado</Button>}
          </div>
        ))}
        {krs.length < 8 && <Button small onClick={() => setKrs((all) => [...all, { title: '', kind: 'manual', metric: 'issues_done', target: '100', current: '0', unit: '%' }])}>+ Agregar resultado clave</Button>}
      </fieldset>
    </Modal>
  )
}

// ---------- Portafolios ----------

type Portfolio = { id: number; name: string; description: string | null; projects: { id: number; key: string; name: string; light: Light | null }[]; pct: number; red: number }
type PortfoliosData = { portfolios: Portfolio[]; projects: { id: number; key: string; name: string }[]; can_manage: boolean }

/** Portafolios (S6): grupos de proyectos con su salud general. */
export function PortfoliosPage() {
  const { data, error, reload } = useApi<PortfoliosData>('/portafolios')
  const [open, setOpen] = useState<number[]>([])
  const [editing, setEditing] = useState<Portfolio | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  return (
    <AppShell crumb="Proyectos" title="Portafolios" actions={data?.can_manage ? <Button variant="accent" onClick={() => setEditing('new')}>+ Nuevo portafolio</Button> : <></>}>
      <p className="muted pl-intro">Grupos de proyectos con su salud general.</p>
      {error && <EmptyState title={error} />}
      {data && data.portfolios.length === 0 && <EmptyState title="Todavía no hay portafolios.">{data.can_manage && <p className="muted">Agrupa proyectos con «+ Nuevo portafolio».</p>}</EmptyState>}
      <div className="pl-grid">
        {data?.portfolios.map((pf) => {
          const shown = open.includes(pf.id)
          return (
            <section key={pf.id} className="card pl-card" aria-label={pf.name}>
              <h2>{pf.name}</h2>
              <span className="muted" style={{ fontSize: 13 }}>{pf.projects.length ? pf.projects.map((p) => p.name).join(', ') : 'Sin proyectos que puedas ver'}</span>
              <div className="bar" role="progressbar" aria-valuenow={pf.pct} aria-valuemin={0} aria-valuemax={100}><i style={{ width: `${Math.max(pf.pct, 1)}%` }} /></div>
              <span style={{ fontSize: 13 }}>{pf.pct}% de avance · {pf.red === 1 ? '1 entrega en rojo' : `${pf.red} entregas en rojo`}</span>
              {pf.description && <span className="muted" style={{ fontSize: 12 }}>{pf.description}</span>}
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                <Button small onClick={() => setOpen((all) => (shown ? all.filter((x) => x !== pf.id) : [...all, pf.id]))} aria-expanded={shown}>{shown ? 'Ocultar proyectos' : 'Ver proyectos'}</Button>
                {data.can_manage && <Button small onClick={() => setEditing(pf)}>Editar</Button>}
              </div>
              {shown && (
                <ul className="pl-plist">
                  {pf.projects.map((p) => (
                    <li key={p.id}>
                      {p.light ? <span className={`dl-dot ${p.light}`} title={LIGHT_SHORT[p.light]} /> : <span className="dl-dot gris" title="Sin Estándar mínimo" />}
                      <Link to={`/proyectos/${p.key}/resumen`}>{p.name}</Link>
                      {p.light && <Link to={`/proyectos/${p.key}/entrega`} className="muted" style={{ fontSize: 12 }}>{LIGHT_SHORT[p.light]}</Link>}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )
        })}
      </div>
      {editing && data && <PortfolioModal value={editing === 'new' ? null : editing} projects={data.projects} onClose={() => setEditing(null)} onSaved={(m) => (setEditing(null), setToast(m), reload())} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function PortfolioModal({ value, projects, onClose, onSaved }: { value: Portfolio | null; projects: PortfoliosData['projects']; onClose: () => void; onSaved: (m: string) => void }) {
  const [name, setName] = useState(value?.name ?? '')
  const [description, setDescription] = useState(value?.description ?? '')
  const [ids, setIds] = useState<number[]>(value?.projects.map((p) => p.id) ?? [])
  const [confirmDelete, setConfirmDelete] = useState(false)
  const { busy, error, run, field } = useSubmit()
  const save = () => run(async () => {
    const body = { name, description: description || null, project_ids: ids }
    const res = value ? await api.put(`/portafolios/${value.id}`, body) : await api.post('/portafolios', body)
    onSaved(res.data.message)
  })
  const remove = () => run(async () => onSaved((await api.delete(`/portafolios/${value!.id}`)).data.message))

  return (
    <Modal title={value ? 'Editar portafolio' : 'Nuevo portafolio'} open onClose={onClose} footer={
      <>
        {value && (confirmDelete ? <Button onClick={remove} disabled={busy}>Sí, quitar</Button> : <Button onClick={() => setConfirmDelete(true)}>Quitar</Button>)}
        <Button onClick={onClose}>Cancelar</Button>
        <Button variant="primary" onClick={save} disabled={busy}>Guardar</Button>
      </>
    }>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} error={field('name')} />
      <TextField label="Descripción (opcional)" value={description} onChange={(e) => setDescription(e.target.value)} error={field('description')} />
      <fieldset className="pl-fs">
        <legend>Proyectos (un proyecto puede estar en varios portafolios)</legend>
        <div className="pl-checks">
          {projects.map((p) => (
            <label key={p.id}>
              <input type="checkbox" checked={ids.includes(p.id)} onChange={(e) => setIds((all) => (e.target.checked ? [...all, p.id] : all.filter((x) => x !== p.id)))} /> {p.name}
            </label>
          ))}
        </div>
      </fieldset>
    </Modal>
  )
}

// ---------- Tiempo ----------

type TimeRow = { id: number; worked_on: string; user: { id: number; name: string } | null; project: { key: string; name: string } | null; issue: { number: number; key: string; title: string } | null; hours: number; note: string | null; source: string; can_edit: boolean }
type TimeData = { from: string; to: string; rows: TimeRow[]; total_hours: number; projects: { key: string; name: string }[]; can_see_team: boolean; timer: { issue: { key: string; title: string; project: string; number: number }; started_at: string } | null }

const dayLabel = (s: string) => `${DAYS[toDate(s).getDay()]} ${toDate(s).getDate()}`

/** Tiempo (S6): registro de horas de la semana, temporizador y horas del equipo. */
export function TimePage() {
  const [week, setWeek] = useState(() => mondayOf(new Date()))
  const [scope, setScope] = useState<'mias' | 'equipo'>('mias')
  const [person, setPerson] = useState('')
  const url = `/tiempo?from=${week}&to=${addDays(week, 6)}&scope=${scope}${scope === 'equipo' && person ? `&user_id=${person}` : ''}`
  const { data, error, reload } = useApi<TimeData>(url)
  const [toast, setToast] = useState<string | null>(null)
  const [editing, setEditing] = useState<TimeRow | null>(null)
  const people = useMemo(() => {
    const m = new Map<number, string>()
    data?.rows.forEach((r) => r.user && m.set(r.user.id, r.user.name))
    return [...m.entries()].sort((a, b) => a[1].localeCompare(b[1]))
  }, [data])
  const done = (m: string) => (setToast(m), reload())

  const exportCsv = () => {
    if (!data) return
    const head = ['Día', 'Persona', 'Proyecto', 'Incidencia', 'Horas', 'Nota', 'Origen']
    const body = data.rows.map((r) => [r.worked_on, r.user?.name ?? '', r.project?.name ?? '', r.issue?.key ?? '', r.hours, r.note ?? '', r.source])
    const blob = new Blob([toCsv([head, ...body])], { type: 'text/csv;charset=utf-8' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `horas-${week}.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  }

  return (
    <AppShell crumb="Proyectos" title="Tiempo" actions={<Button onClick={exportCsv} disabled={!data?.rows.length}>Exportar CSV</Button>}>
      <p className="muted pl-intro">Registro de horas de la semana. Puedes corregir tus horas hasta 7 días después; luego solo el líder del proyecto.</p>
      {error && <EmptyState title={error} />}
      {data?.timer && <TimerBanner timer={data.timer} onStopped={done} />}
      {data?.can_see_team && (
        <Tabs items={[{ key: 'mias', label: 'Mis horas' }, { key: 'equipo', label: 'Equipo' }]} current={scope} onChange={(k) => setScope(k as 'mias' | 'equipo')} />
      )}
      <section className="card pl-card">
        <WeekNav label={weekLabel(week, addDays(week, 6))} onPrev={() => setWeek(addDays(week, -7))} onNext={() => setWeek(addDays(week, 7))} onToday={() => setWeek(mondayOf(new Date()))} />
        <div className="pl-head" style={{ alignItems: 'center' }}>
          <h2 style={{ fontSize: 16, margin: 0 }}>{scope === 'mias' ? 'Mis horas' : 'Horas del equipo'}</h2>
          {scope === 'equipo' && (
            <label className="pl-inline">
              Persona{' '}
              <select className="in" value={person} onChange={(e) => setPerson(e.target.value)} aria-label="Persona">
                <option value="">Todas</option>
                {people.map(([id, name]) => <option key={id} value={id}>{name}</option>)}
              </select>
            </label>
          )}
        </div>
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                <th scope="col">Día</th>
                {scope === 'equipo' && <th scope="col">Persona</th>}
                <th scope="col">Proyecto</th>
                <th scope="col">Incidencia</th>
                <th scope="col">Horas</th>
                <th scope="col">Nota</th>
                <th scope="col" aria-label="Acciones" />
              </tr>
            </thead>
            <tbody>
              {data && data.rows.length === 0 && <tr><td colSpan={7} className="muted">No hay horas registradas esta semana.</td></tr>}
              {data?.rows.map((r) => (
                <tr key={r.id}>
                  <td style={{ whiteSpace: 'nowrap' }}>{dayLabel(r.worked_on)}</td>
                  {scope === 'equipo' && <td>{r.user?.name}</td>}
                  <td>{r.project?.name}</td>
                  <td>{r.issue ? <Link to={`/proyectos/${r.project?.key}/incidencias/${r.issue.number}`} title={r.issue.title}>{r.issue.key}</Link> : <span className="muted">—</span>}</td>
                  <td>{hoursText(r.hours)}</td>
                  <td>{r.note}{r.source === 'temporizador' && <span className="muted" style={{ fontSize: 12 }}> · temporizador</span>}</td>
                  <td style={{ whiteSpace: 'nowrap' }}>{r.can_edit && <Button small onClick={() => setEditing(r)}>Corregir</Button>}</td>
                </tr>
              ))}
            </tbody>
            {data && data.rows.length > 0 && (
              <tfoot>
                <tr><td colSpan={scope === 'equipo' ? 4 : 3} style={{ fontWeight: 600 }}>Total</td><td style={{ fontWeight: 700 }}>{hoursText(data.total_hours)} h</td><td colSpan={2} /></tr>
              </tfoot>
            )}
          </table>
        </div>
        {scope === 'mias' && data && <LogForm projects={data.projects} onSaved={done} />}
      </section>
      {editing && <EditEntryModal row={editing} onClose={() => setEditing(null)} onSaved={(m) => (setEditing(null), done(m))} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function TimerBanner({ timer, onStopped }: { timer: NonNullable<TimeData['timer']>; onStopped: (m: string) => void }) {
  const { busy, run } = useSubmit()
  const since = new Date(timer.started_at)
  return (
    <section className="card pl-timer" aria-label="Temporizador en marcha">
      <span className="pl-pulse" aria-hidden />
      <span style={{ flex: 1, minWidth: 0 }}>
        Temporizador en marcha en <Link to={`/proyectos/${timer.issue.project}/incidencias/${timer.issue.number}`}>{timer.issue.key}</Link> · {timer.issue.title}
        <span className="muted"> · desde las {since.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' })}</span>
      </span>
      <Button variant="primary" small disabled={busy} onClick={() => run(async () => onStopped((await api.delete('/tiempo/temporizador')).data.message))}>Detener</Button>
    </section>
  )
}

function LogForm({ projects, onSaved }: { projects: TimeData['projects']; onSaved: (m: string) => void }) {
  const [project, setProject] = useState(projects[0]?.key ?? '')
  const [issue, setIssue] = useState('')
  const [today] = useState(() => iso(new Date()))
  const [day, setDay] = useState(today)
  const [hours, setHours] = useState('1')
  const [note, setNote] = useState('')
  const { busy, error, run, field } = useSubmit()
  if (!projects.length) return <p className="muted" style={{ margin: 0 }}>No participas en proyectos donde puedas registrar horas.</p>
  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    run(async () => {
      const { data } = await api.post('/tiempo', { project, issue: issue ? Number(issue.replace(/\D/g, '')) : null, worked_on: day, hours: Number(hours), note: note || null })
      setNote('')
      setIssue('')
      onSaved(data.message)
    })
  }
  return (
    <form className="pl-log" onSubmit={submit} aria-label="Registrar horas">
      <select className="in" value={project} onChange={(e) => setProject(e.target.value)} aria-label="Proyecto">
        {projects.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}
      </select>
      <input className="in" value={issue} onChange={(e) => setIssue(e.target.value)} aria-label="Número de incidencia (opcional)" placeholder="Nº incidencia" style={{ width: 120 }} inputMode="numeric" />
      <input className="in" type="date" value={day} max={today} onChange={(e) => setDay(e.target.value)} aria-label="Día" />
      <input className="in" type="number" min={0.25} max={24} step="any" value={hours} onChange={(e) => setHours(e.target.value)} aria-label="Horas" style={{ width: 90 }} />
      <input className="in" value={note} onChange={(e) => setNote(e.target.value)} aria-label="Nota" placeholder="Nota" style={{ flex: '1 1 200px' }} maxLength={255} />
      <Button variant="primary" type="submit" disabled={busy}>Registrar</Button>
      {error && <span className="field-error" style={{ flexBasis: '100%', fontSize: 13 }}>{field('worked_on') ?? field('hours') ?? field('issue') ?? error.message}</span>}
    </form>
  )
}

function EditEntryModal({ row, onClose, onSaved }: { row: TimeRow; onClose: () => void; onSaved: (m: string) => void }) {
  const [today] = useState(() => iso(new Date()))
  const [day, setDay] = useState(row.worked_on)
  const [hours, setHours] = useState(String(row.hours))
  const [note, setNote] = useState(row.note ?? '')
  const [confirm, setConfirm] = useState(false)
  const { busy, error, run, field } = useSubmit()
  const save = () => run(async () => onSaved((await api.patch(`/tiempo/${row.id}`, { worked_on: day, hours: Number(hours), note: note || null })).data.message))
  const remove = () => run(async () => onSaved((await api.delete(`/tiempo/${row.id}`)).data.message))
  return (
    <Modal title={`Corregir horas · ${row.project?.name ?? ''}${row.issue ? ` · ${row.issue.key}` : ''}`} open onClose={onClose} footer={
      <>
        {confirm ? <Button onClick={remove} disabled={busy}>Sí, borrar</Button> : <Button onClick={() => setConfirm(true)}>Borrar</Button>}
        <Button onClick={onClose}>Cancelar</Button>
        <Button variant="primary" onClick={save} disabled={busy}>Guardar</Button>
      </>
    }>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <div className="pl-2col">
        <TextField label="Día" type="date" value={day} max={today} onChange={(e) => setDay(e.target.value)} error={field('worked_on')} />
        <TextField label="Horas" type="number" min={0.25} max={24} step="any" value={hours} onChange={(e) => setHours(e.target.value)} error={field('hours')} />
      </div>
      <TextField label="Nota" value={note} onChange={(e) => setNote(e.target.value)} error={field('note')} maxLength={255} />
      <p className="muted" style={{ margin: 0, fontSize: 12 }}>El cambio queda en la bitácora con el valor anterior.</p>
    </Modal>
  )
}

// ---------- Carga de trabajo ----------

type LoadRow = { user_id: number; name: string; capacity: number; assigned: number; issues: number; without_estimate: number; logged: number; pct: number }
type LoadData = { week_start: string; week_end: string; rows: LoadRow[]; can_edit_capacity: boolean }

const loadColor = (pct: number) => (pct > 100 ? '#E5484D' : pct >= 80 ? '#F4B400' : '#2F80D1')

/** Carga de trabajo (S6): horas estimadas de lo asignado esta semana frente a la capacidad de cada persona. */
export function WorkloadPage() {
  const [week, setWeek] = useState(() => mondayOf(new Date()))
  const { data, error, reload } = useApi<LoadData>(`/carga?week=${week}`)
  const [editing, setEditing] = useState<LoadRow | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const navigate = useNavigate()
  const missing = data?.rows.reduce((s, r) => s + r.without_estimate, 0) ?? 0

  return (
    <AppShell crumb="Proyectos" title="Carga de trabajo" actions={<></>}>
      <p className="muted pl-intro">Horas asignadas por persona esta semana frente a su capacidad. Se cuentan las horas estimadas de las incidencias abiertas que vencen en la semana.</p>
      {error && <EmptyState title={error} />}
      <section className="card pl-card">
        <WeekNav label={data ? weekLabel(data.week_start, data.week_end) : 'Cargando…'} onPrev={() => setWeek(addDays(week, -7))} onNext={() => setWeek(addDays(week, 7))} onToday={() => setWeek(mondayOf(new Date()))} />
        {data && data.rows.length === 0 && <p className="muted" style={{ margin: 0 }}>No hay personas en los proyectos que ves.</p>}
        {data?.rows.map((r) => (
          <div key={r.user_id} className="pl-load" aria-label={r.name}>
            <Link to={`/personas/${r.user_id}`} className="pl-load-name person-link">{r.name}</Link>
            <div className="bar" style={{ flex: '1 1 160px', minWidth: 120 }} role="progressbar" aria-valuenow={r.pct} aria-valuemin={0} aria-valuemax={100} aria-label={`Carga de ${r.name}`}>
              <i style={{ width: `${Math.max(1, Math.min(100, r.pct))}%`, background: loadColor(r.pct) }} />
            </div>
            <b className="pl-load-h" style={{ color: r.pct > 100 ? 'var(--chip-crit)' : undefined }}>{hoursText(r.assigned)} h / {r.capacity} h</b>
            <span className="muted pl-load-extra">
              {r.issues === 1 ? '1 incidencia' : `${r.issues} incidencias`}
              {r.without_estimate > 0 && <span className="pl-warn"> · {r.without_estimate} sin estimar</span>}
              {' · '}llevas {hoursText(r.logged)} h registradas
            </span>
            {data.can_edit_capacity && <Button small onClick={() => setEditing(r)} aria-label={`Cambiar capacidad de ${r.name}`}>Capacidad</Button>}
          </div>
        ))}
        {missing > 0 && <Notice tone="info">{missing === 1 ? 'Una incidencia' : `${missing} incidencias`} de esta semana no tienen horas estimadas y no suman a la carga. Ponles la estimación en su ficha.</Notice>}
        <p className="muted" style={{ margin: 0, fontSize: 12 }}>
          Azul: con espacio · Ámbar: 80 % o más · Rojo: más de lo que cabe. La carga por sprint de cada proyecto está en su menú «Carga de trabajo».{' '}
          <button type="button" className="linklike" onClick={() => navigate('/tiempo')}>Ver horas registradas</button>
        </p>
      </section>
      {editing && <CapacityModal row={editing} onClose={() => setEditing(null)} onSaved={(m) => (setEditing(null), setToast(m), reload())} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function CapacityModal({ row, onClose, onSaved }: { row: LoadRow; onClose: () => void; onSaved: (m: string) => void }) {
  const [value, setValue] = useState(String(row.capacity))
  const { busy, error, run, field } = useSubmit()
  const save = () => run(async () => onSaved((await api.put(`/carga/${row.user_id}`, { capacity_hours: Number(value) })).data.message))
  return (
    <Modal title={`Capacidad semanal de ${row.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={save} disabled={busy}>Guardar</Button></>}>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <TextField label="Horas por semana" type="number" min={0} max={80} value={value} onChange={(e) => setValue(e.target.value)} error={field('capacity_hours')} hint="De fábrica son 40 h. Para medio tiempo, 20 h." />
    </Modal>
  )
}
