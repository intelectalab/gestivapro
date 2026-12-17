import { useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { toCsv } from '../../lib/csv'
import { dateTime, useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ExportButtons } from '../reports/ReportsPages'
import { ProposeFixButton } from './AiFixesPage'
import { SecurityShell } from './SecurityPages'

/** Proyecto · Seguridad · Hallazgos (S5): lista con filtros y acciones en lote, y ficha del hallazgo. */

type Status = 'nuevo' | 'en_correccion' | 'corregido' | 'cerrado' | 'falso_positivo' | 'riesgo_aceptado'
type Row = {
  id: number
  title: string
  where: string | null
  category: 'sast' | 'secreto' | 'sca' | 'dast' | 'licencia' | 'pentest' | 'sospecha' | 'datos' | 'movil' | 'nube' | 'llm' | 'servidor'
  priority: 'critica' | 'alta' | 'media' | 'baja'
  status: Status
  asset: string | null
  asset_id: number
  assignee: { id: number; name: string } | null
  due_on: string | null
  overdue: boolean
  issue: string | null
  cwe: string | null
  cve: string | null
  points?: string[]
}
type Person = { id: number; name: string }
type Can = { triage: boolean; accept: boolean; create_issue: boolean; export: boolean }
type ListData = { rows: Row[]; total: number; per_page: number; counts: Record<string, number>; assets: { id: number; name: string }[]; people: Person[]; can: Can }

const FINDING_STATUS: Record<Status, [string, ChipTone]> = {
  nuevo: ['Nuevo', 'baja'],
  en_correccion: ['En corrección', 'media'],
  corregido: ['Corregido · por verificar', 'lila'],
  cerrado: ['Cerrado', 'ok'],
  falso_positivo: ['Falso positivo', 'gris'],
  riesgo_aceptado: ['Riesgo aceptado', 'gris'],
}
const LEVEL: Record<Row['priority'], [string, ChipTone]> = { critica: ['Crítica', 'crit'], alta: ['Alta', 'alta'], media: ['Media', 'media'], baja: ['Baja', 'baja'] }
const CATEGORY: Record<Row['category'], string> = { sast: 'Código', secreto: 'Secretos', sca: 'Dependencias', dast: 'Web (DAST)', licencia: 'Licencias', pentest: 'Pentest', sospecha: 'Dependencia sospechosa', datos: 'Datos personales', movil: 'App móvil', nube: 'Nube', llm: 'Apps con IA', servidor: 'Servidor' }
const ENGINE: Record<string, string> = { opengrep: 'Opengrep', gitleaks: 'Gitleaks', trivy: 'Trivy', zap: 'ZAP', syft: 'Syft', osv: 'OSV', licencias: 'Política de licencias', pentest: 'Pentest manual', dependencias: 'Revisión de dependencias', mobsf: 'MobSF', prowler: 'Prowler', zap_api: 'ZAP de API', naabu: 'naabu (puertos)', nuclei: 'Nuclei', lynis: 'Lynis' }
const STATUS_FILTER: [string, string][] = [['abiertos', 'Abiertos'], ['todos', 'Todos'], ['nuevo', 'Nuevos'], ['en_correccion', 'En corrección'], ['corregido', 'Corregidos'], ['cerrado', 'Cerrados'], ['decididos', 'Falsos positivos y riesgos aceptados']]
const POINTS = Array.from({ length: 14 }, (_, i) => `S${i + 1}`).concat('F1')
const FILTERS = ['status', 'priority', 'category', 'asset_id', 'sla', 'point', 'q'] as const
/** Hallazgos por página: la API acepta de 5 a 200 y por defecto manda 50. */
const PER_PAGE = ['20', '50', '100']
const DEFAULT_PER_PAGE = '50'

/** Días hasta la fecha (negativo si ya pasó). */
function daysTo(iso: string): number {
  const d = new Date(iso + 'T12:00:00')
  const t = new Date()
  t.setHours(12, 0, 0, 0)
  return Math.round((d.getTime() - t.getTime()) / 86_400_000)
}

/** «Vence en 2 días», «Vence hoy», «Venció hace 3 días», con su color. */
function slaInfo(due: string | null, open: boolean): [string, ChipTone] {
  if (!due) return ['Sin plazo', 'gris']
  if (!open) return [new Date(due + 'T12:00:00').toLocaleDateString('es-PE'), 'gris']
  const n = daysTo(due)
  if (n < 0) return [`Venció hace ${-n} ${-n === 1 ? 'día' : 'días'}`, 'crit']
  if (n === 0) return ['Vence hoy', 'crit']
  return [`Vence en ${n} ${n === 1 ? 'día' : 'días'}`, n <= 7 ? 'alta' : 'gris']
}

const dayFromNow = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10)
const isOpen = (s: Status) => s === 'nuevo' || s === 'en_correccion' || s === 'corregido'

// ---------- Lista ----------

export function FindingsTab() {
  const { project } = useProject()
  const [params, setParams] = useSearchParams()
  const page = Number(params.get('page') ?? 1) || 1
  const query = new URLSearchParams()
  for (const f of FILTERS) if (params.get(f)) query.set(f, params.get(f)!)
  const perPage = PER_PAGE.includes(params.get('per_page') ?? '') ? params.get('per_page')! : DEFAULT_PER_PAGE
  if (perPage !== DEFAULT_PER_PAGE) query.set('per_page', perPage)
  if (page > 1) query.set('page', String(page))
  const base = `/proyectos/${project.key}/seguridad/hallazgos`
  const { data, error, reload } = useApi<ListData>(`${base}${query.toString() ? `?${query}` : ''}`)
  const [sel, setSel] = useState<number[]>([])
  const [toast, setToast] = useState<string | null>(null)
  const [bulk, setBulk] = useState<null | 'assign' | 'status'>(null)
  const [search, setSearch] = useState(params.get('q') ?? '')

  const setFilter = (key: string, value: string) => {
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    next.delete('page')
    setParams(next, { replace: true })
    setSel([])
  }

  const runBulk = async (body: Record<string, unknown>) => {
    try {
      const { data: r } = await api.post<{ message: string }>(`${base}/lote`, { ids: sel, ...body })
      setToast(r.message)
      setSel([])
      setBulk(null)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const exportCsv = async () => {
    try {
      const q = new URLSearchParams(query)
      q.set('all', '1')
      q.delete('page')
      const { data: r } = await api.get<{ data: ListData }>(`${base}?${q}`)
      const head = ['#', 'Hallazgo', 'Dónde', 'Categoría', 'Prioridad', 'Estado', 'Activo', 'Responsable', 'Plazo', 'Puntos', 'Incidencia', 'CWE', 'CVE']
      const body = r.data.rows.map((x) => [x.id, x.title, x.where, CATEGORY[x.category], LEVEL[x.priority][0], FINDING_STATUS[x.status][0], x.asset, x.assignee?.name ?? '', x.due_on, (x.points ?? []).join(' '), x.issue, x.cwe, x.cve])
      const blob = new Blob([toCsv([head, ...body])], { type: 'text/csv;charset=utf-8' })
      const a = document.createElement('a')
      a.href = URL.createObjectURL(blob)
      a.download = `${project.key}-hallazgos.csv`
      a.click()
      URL.revokeObjectURL(a.href)
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const rows = data?.rows ?? []
  const allSel = rows.length > 0 && rows.every((r) => sel.includes(r.id))
  const status = params.get('status') ?? 'abiertos'
  const pages = data ? Math.max(1, Math.ceil(data.total / data.per_page)) : 1
  const goPage = (p: number) => {
    const next = new URLSearchParams(params)
    if (p > 1) next.set('page', String(p))
    else next.delete('page')
    setParams(next)
    setSel([])
  }

  // Rediseño «sello»: filtros rápidos de un toque sobre los mismos parámetros de la dirección.
  const only = (changes: Record<string, string>) => {
    const next = new URLSearchParams()
    Object.entries(changes).forEach(([k, v]) => v && next.set(k, v))
    setParams(next, { replace: true })
    setSel([])
  }
  const priority = params.get('priority') ?? ''
  const sla = params.get('sla') ?? ''
  const plain = FILTERS.every((k) => k === 'status' || !params.get(k))
  const quick = [
    { label: 'Abiertos', count: data?.counts.abiertos, on: status === 'abiertos' && plain, go: () => only({}) },
    { label: 'Críticos', on: status === 'abiertos' && priority === 'critica' && !sla, go: () => only({ priority: 'critica' }) },
    { label: 'Fuera de plazo', on: status === 'abiertos' && sla === 'vencidos' && !priority, go: () => only({ sla: 'vencidos' }) },
    { label: 'Vencen en 7 días', on: status === 'abiertos' && sla === '7dias' && !priority, go: () => only({ sla: '7dias' }) },
    { label: 'Por verificar', count: data?.counts.corregido, on: status === 'corregido' && FILTERS.every((k) => k === 'status' || !params.get(k)), go: () => only({ status: 'corregido' }) },
  ]

  return (
    <SecurityShell slug="hallazgos" intro="Lo que encontraron los escaneos, consolidado por activo. Un hallazgo solo se cierra cuando el escaneo ya no lo encuentra.">
      <div className="quick-filters" role="group" aria-label="Filtros rápidos">
        {quick.map((q) => (
          <button key={q.label} type="button" className={`qf${q.on ? ' on' : ''}`} aria-pressed={q.on} onClick={q.go}>
            {q.label}{q.count !== undefined ? ` (${q.count})` : ''}
          </button>
        ))}
      </div>
      <section className="card" style={{ display: 'flex', flexWrap: 'wrap', gap: 10, alignItems: 'center', padding: '14px 16px' }}>
        <select className="in" aria-label="Estado" value={status} onChange={(e) => setFilter('status', e.target.value === 'abiertos' ? '' : e.target.value)} style={{ width: 'auto', maxWidth: 260 }}>
          {STATUS_FILTER.map(([k, l]) => (
            <option key={k} value={k}>{l}{data ? ` (${k === 'todos' ? Object.entries(data.counts).filter(([s]) => s !== 'abiertos').reduce((a, [, n]) => a + n, 0) : k === 'decididos' ? (data.counts.falso_positivo ?? 0) + (data.counts.riesgo_aceptado ?? 0) : data.counts[k] ?? 0})` : ''}</option>
          ))}
        </select>
        <select className="in" aria-label="Prioridad" value={params.get('priority') ?? ''} onChange={(e) => setFilter('priority', e.target.value)} style={{ width: 'auto' }}>
          <option value="">Toda prioridad</option>
          {Object.entries(LEVEL).map(([k, [l]]) => <option key={k} value={k}>{l}</option>)}
        </select>
        <select className="in" aria-label="Categoría" value={params.get('category') ?? ''} onChange={(e) => setFilter('category', e.target.value)} style={{ width: 'auto' }}>
          <option value="">Toda categoría</option>
          {Object.entries(CATEGORY).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </select>
        <select className="in" aria-label="Activo" value={params.get('asset_id') ?? ''} onChange={(e) => setFilter('asset_id', e.target.value)} style={{ width: 'auto', maxWidth: 220 }}>
          <option value="">Todos los activos</option>
          {data?.assets.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </select>
        <select className="in" aria-label="Plazo" value={params.get('sla') ?? ''} onChange={(e) => setFilter('sla', e.target.value)} style={{ width: 'auto' }}>
          <option value="">Cualquier SLA</option>
          <option value="vencidos">Vencidos</option>
          <option value="7dias">Vencen en 7 días</option>
        </select>
        <select className="in" aria-label="Punto del Estándar" value={params.get('point') ?? ''} onChange={(e) => setFilter('point', e.target.value)} style={{ width: 'auto' }}>
          <option value="">Cualquier punto</option>
          {POINTS.map((p) => <option key={p} value={p}>{p}</option>)}
        </select>
        <form onSubmit={(e) => { e.preventDefault(); setFilter('q', search.trim()) }} style={{ flex: '1 1 180px' }}>
          <input className="in" type="search" aria-label="Buscar hallazgos" placeholder="Buscar por título, archivo, CVE…" value={search} onChange={(e) => setSearch(e.target.value)} />
        </form>
        {data?.can.export && <Button onClick={() => void exportCsv()}>Exportar CSV</Button>}
        {data?.can.export && <ExportButtons report="hallazgos" filters={{ projects: [project.key], priority: params.get('priority') ?? undefined, state: status === 'abiertos' ? 'abiertos' : 'todos' }} />}
      </section>

      {sel.length > 0 && data?.can.triage && (
        <div className="sel-bar" role="region" aria-label="Acciones en lote">
          <b>{sel.length} seleccionados</b>
          <span style={{ flex: 1 }} />
          <Button onClick={() => setBulk('assign')}>Asignar</Button>
          {data.can.create_issue && <Button onClick={() => { if (window.confirm(`¿Crear una incidencia por cada uno de los ${sel.length} hallazgos?`)) void runBulk({ action: 'issue' }) }}>Crear incidencia</Button>}
          <Button onClick={() => setBulk('status')}>Cambiar estado</Button>
          <Button onClick={() => setSel([])}>Quitar selección</Button>
        </div>
      )}

      {error && <Notice>{error}</Notice>}
      <section className="card" style={{ padding: 0 }}>
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                <th scope="col" style={{ width: 40 }}>{data?.can.triage && <input type="checkbox" aria-label="Seleccionar todos" checked={allSel} onChange={() => setSel(allSel ? [] : rows.map((r) => r.id))} />}</th>
                <th scope="col">Hallazgo</th>
                <th scope="col">Prioridad</th>
                <th scope="col">Estado</th>
                <th scope="col">Activo</th>
                <th scope="col">Responsable</th>
                <th scope="col">SLA</th>
                <th scope="col">Punto</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 ? (
                <tr><td colSpan={8} className="muted">{data ? 'No hay hallazgos con estos filtros.' : 'Cargando…'}</td></tr>
              ) : (
                rows.map((r) => {
                  const [slaText, slaTone] = slaInfo(r.due_on, isOpen(r.status))
                  return (
                    <tr key={r.id} className={`row-${r.priority === 'critica' ? 'crit' : r.priority}`}>
                      <td>{data?.can.triage && <input type="checkbox" aria-label={`Seleccionar hallazgo ${r.id}`} checked={sel.includes(r.id)} onChange={() => setSel(sel.includes(r.id) ? sel.filter((x) => x !== r.id) : [...sel, r.id])} />}</td>
                      <td style={{ minWidth: 240 }}>
                        <Link to={`${r.id}`} style={{ fontWeight: 600 }}>{r.title}</Link>
                        <div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>
                          {[r.where, CATEGORY[r.category], r.cwe ?? r.cve, r.issue].filter(Boolean).join(' · ')}
                        </div>
                      </td>
                      <td><Chip tone={LEVEL[r.priority][1]}>{LEVEL[r.priority][0]}</Chip></td>
                      <td style={{ whiteSpace: 'nowrap' }}>{FINDING_STATUS[r.status][0]}</td>
                      <td style={{ overflowWrap: 'anywhere', maxWidth: 200 }}>{r.asset}</td>
                      <td>{r.assignee?.name ?? '—'}</td>
                      <td><Chip tone={slaTone}>{slaText}</Chip></td>
                      <td>{r.points?.length ? r.points.join(', ') : '—'}</td>
                    </tr>
                  )
                })
              )}
            </tbody>
          </table>
        </div>
        <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '12px 16px', fontSize: 13.5, flexWrap: 'wrap' }} className="muted">
          {data && (
            <span style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span>Mostrando {rows.length} de {data.total}</span>
              <span aria-hidden="true">·</span>
              <label style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                Por página
                <select
                  className="in"
                  style={{ width: 'auto', padding: '2px 8px', fontSize: 13 }}
                  value={perPage}
                  onChange={(e) => {
                    const next = new URLSearchParams(params)
                    if (e.target.value === DEFAULT_PER_PAGE) next.delete('per_page')
                    else next.set('per_page', e.target.value)
                    next.delete('page')
                    setParams(next)
                    setSel([])
                  }}
                >
                  {PER_PAGE.map((n) => <option key={n} value={n}>{n}</option>)}
                </select>
              </label>
            </span>
          )}
          {pages > 1 && (
            <span style={{ marginLeft: 'auto', display: 'flex', gap: 6 }}>
              <Button small disabled={page <= 1} onClick={() => goPage(page - 1)}>Anterior</Button>
              <span style={{ alignSelf: 'center' }}>Página {page} de {pages}</span>
              <Button small disabled={page >= pages} onClick={() => goPage(page + 1)}>Siguiente</Button>
            </span>
          )}
        </div>
      </section>

      {bulk === 'assign' && data && <BulkAssign people={data.people} count={sel.length} onClose={() => setBulk(null)} onPick={(id) => void runBulk({ action: 'assign', assignee_id: id })} />}
      {bulk === 'status' && <BulkStatus count={sel.length} onClose={() => setBulk(null)} onPick={(s) => void runBulk({ action: 'status', status: s })} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

function BulkAssign({ people, count, onClose, onPick }: { people: Person[]; count: number; onClose: () => void; onPick: (id: number | null) => void }) {
  const [value, setValue] = useState('')
  return (
    <Modal title={`Asignar ${count} hallazgos`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => onPick(value ? Number(value) : null)}>Asignar</Button></>}>
      <SelectField label="Responsable" value={value} onChange={(e) => setValue(e.target.value)}>
        <option value="">Sin responsable</option>
        {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
      </SelectField>
      <p className="muted" style={{ fontSize: 13 }}>Los hallazgos nuevos pasan a «En corrección» al asignarlos.</p>
    </Modal>
  )
}

function BulkStatus({ count, onClose, onPick }: { count: number; onClose: () => void; onPick: (s: Status) => void }) {
  const [value, setValue] = useState<Status>('en_correccion')
  return (
    <Modal title={`Cambiar el estado de ${count} hallazgos`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => onPick(value)}>Cambiar</Button></>}>
      <SelectField label="Estado" value={value} onChange={(e) => setValue(e.target.value as Status)}>
        <option value="nuevo">Nuevo</option>
        <option value="en_correccion">En corrección</option>
        <option value="corregido">Corregido (por verificar)</option>
      </SelectField>
      <p className="muted" style={{ fontSize: 13 }}>«Cerrado» no se pone a mano: lo pone el escaneo cuando el motor ya no encuentra el hallazgo.</p>
    </Modal>
  )
}

// ---------- Ficha ----------

type Detail = Row & {
  severity: string
  priority_reason: string | null
  engine: string
  rule_id: string | null
  cvss: number | null
  package: string | null
  package_version: string | null
  fixed_version: string | null
  file: string | null
  line: number | null
  location: string | null
  snippet: string | null
  snippet_purged_at?: string | null
  description: string | null
  asset: string | null
  first_seen_at: string | null
  last_seen_at: string | null
  seen_count: number
  reopened_count: number
  explanation: { name: string; what: string; fix: string } | null
  decision: { reason: string | null; expires_on: string | null; by: string | null; at: string } | null
  issue_detail: { key: string; title: string; status: string | null } | null
  events: { at: string; text: string; by: string | null }[]
  occurrences: { job_id: number; engine: string; at: string | null }[]
  people: Person[]
  can: Can
}
type Delivery = { items: { code: string; findings: number[] }[] }

export function FindingDetailPage() {
  const { project, can: projectCan } = useProject()
  const { id = '' } = useParams()
  const url = `/proyectos/${project.key}/seguridad/hallazgos/${id}`
  const { data, error, reload } = useApi<Detail>(url)
  const delivery = useApi<Delivery>(`/proyectos/${project.key}/entrega`)
  const [toast, setToast] = useState<string | null>(null)
  const [deciding, setDeciding] = useState(false)

  if (!projectCan('sec_view')) {
    return <SecurityShell slug="hallazgos" title="Hallazgo"><EmptyState title="Tu rol no ve la seguridad del proyecto" /></SecurityShell>
  }
  if (error && !data) {
    return <SecurityShell slug="hallazgos" title="Hallazgo"><Notice>{error}</Notice><Link to={`/proyectos/${project.key}/seguridad/hallazgos`}>Volver a los hallazgos</Link></SecurityShell>
  }

  const act = async (fn: () => Promise<{ data: { message: string; data?: { key?: string } } }>) => {
    try {
      const { data: r } = await fn()
      setToast(r.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const blocks = data ? (delivery.data?.items ?? []).filter((i) => i.findings.includes(data.id)).map((i) => i.code) : []
  const open = data ? isOpen(data.status) : false
  const [slaText, slaTone] = data ? slaInfo(data.due_on, open) : ['', 'gris' as ChipTone]
  const where = data?.file ? `${data.file}${data.line ? `, línea ${data.line}` : ''}` : (data?.location ?? (data?.package ? `${data.package}${data.package_version ? ` ${data.package_version}` : ''}` : null))

  return (
    <SecurityShell slug="hallazgos" title={`Hallazgo #${id}`} intro={<Link to={`/proyectos/${project.key}/seguridad/hallazgos`}>← Volver a los hallazgos</Link>}>
      {!data ? (
        <p className="muted">Cargando…</p>
      ) : (
        <>
          <section className="card card-sec">
            <h2 style={{ margin: 0, fontSize: 22, overflowWrap: 'anywhere' }}>{data.title}</h2>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }}>
              <Chip tone={LEVEL[data.priority][1]}>Prioridad {LEVEL[data.priority][0].toLowerCase()}</Chip>
              <Chip tone={FINDING_STATUS[data.status][1]}>{FINDING_STATUS[data.status][0]}</Chip>
              {data.due_on && <Chip tone={slaTone}>SLA: {new Date(data.due_on + 'T12:00:00').toLocaleDateString('es-PE')}{open ? ` · ${slaText.toLowerCase()}` : ''}</Chip>}
              {data.asset && <Chip tone="gris">{data.asset}</Chip>}
              {open && blocks.length > 0 && <Chip tone="baja">Bloquea {blocks.join(', ')} del Estándar mínimo</Chip>}
            </div>
          </section>

          <div className="finding-grid">
            <div style={{ display: 'grid', gap: 16, minWidth: 0 }}>
              <section className="card card-sec">
                <dl className="kv">
                  <dt>Motor y regla</dt>
                  <dd>{ENGINE[data.engine] ?? data.engine}{data.rule_id ? ` · ${data.rule_id}` : ''}</dd>
                  {(data.cwe || data.cve) && (
                    <>
                      <dt>Tipo de debilidad</dt>
                      <dd>{[data.cwe && `${data.cwe}${data.explanation ? ` ${data.explanation.name}` : ''}`, data.cve && `${data.cve}${data.cvss ? ` (CVSS ${String(data.cvss).replace('.', ',')})` : ''}`].filter(Boolean).join(' · ')}</dd>
                    </>
                  )}
                  {!data.cwe && data.explanation && (<><dt>Qué es</dt><dd>{data.explanation.name}</dd></>)}
                  {where && (<><dt>Ubicación</dt><dd style={{ overflowWrap: 'anywhere' }}>{where}</dd></>)}
                  {data.fixed_version && (<><dt>Versión corregida</dt><dd>{data.fixed_version}</dd></>)}
                  <dt>Por qué esta prioridad</dt>
                  <dd>{data.priority_reason ?? '—'}</dd>
                  <dt>Primera vez visto</dt>
                  <dd>{data.first_seen_at ? new Date(data.first_seen_at).toLocaleDateString('es-PE') : '—'} · visto en {data.seen_count} {data.seen_count === 1 ? 'escaneo' : 'escaneos'}{data.reopened_count > 0 ? ` · reabierto ${data.reopened_count} ${data.reopened_count === 1 ? 'vez' : 'veces'}` : ''}</dd>
                </dl>
                {data.snippet && <pre className="code-block" aria-label="Fragmento de código">{data.snippet}</pre>}
                {!data.snippet && data.snippet_purged_at && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Fragmento borrado por retención el {new Date(data.snippet_purged_at).toLocaleDateString('es-PE')} (el hallazgo llevaba cerrado más tiempo que el fijado en Configuración › Seguridad y entrega).</p>}
                {(data.explanation || data.description) && (
                  <div className="notice notice-info" style={{ display: 'grid', gap: 6 }}>
                    <b>Recomendación</b>
                    {data.explanation && <span>{data.explanation.what}</span>}
                    {data.explanation && <span><b>Cómo corregirlo:</b> {data.explanation.fix}</span>}
                    {data.description && <span style={{ overflowWrap: 'anywhere' }}>{data.description}</span>}
                  </div>
                )}
              </section>
              {data.can.triage && <AssistantCard url={url} projectKey={project.key} onToast={setToast} />}
              <Card title="Historial">
                {data.events.length === 0 ? <span className="muted">Sin movimientos.</span> : (
                  <div>
                    {data.events.map((e, i) => (
                      <div key={i} className="ev-row">
                        <span className="muted" style={{ minWidth: 110 }}>{dateTime(e.at)}</span>
                        <span>{e.by ? <b>{e.by}: </b> : null}{e.text}</span>
                      </div>
                    ))}
                  </div>
                )}
              </Card>
            </div>

            <div style={{ display: 'grid', gap: 16, alignContent: 'start', minWidth: 0 }}>
              <Card title="Acciones">
                {data.can.triage ? (
                  <>
                    <SelectField label="Responsable" value={data.assignee?.id ?? ''} disabled={!open} onChange={(e) => void act(() => api.patch(url, { assignee_id: e.target.value ? Number(e.target.value) : null }))}>
                      <option value="">Sin asignar</option>
                      {data.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </SelectField>
                    {data.can.create_issue && !data.issue && <Button variant="primary" onClick={() => void act(() => api.post(`${url}/incidencia`))}>Crear incidencia</Button>}
                    {open && data.status !== 'corregido' && <Button onClick={() => void act(() => api.patch(url, { status: 'corregido' }))}>Marcar corregido</Button>}
                    {data.status === 'corregido' && <Button onClick={() => void act(() => api.patch(url, { status: 'en_correccion' }))}>No estaba corregido</Button>}
                  </>
                ) : (
                  <span className="muted" style={{ fontSize: 13.5 }}>Responsable: {data.assignee?.name ?? 'sin asignar'}. Tu rol solo consulta.</span>
                )}
                {data.can.accept && open && <Button onClick={() => setDeciding(true)}>Falso positivo o riesgo aceptado</Button>}
                {/* S50 (COR-01): corrección con IA como pull request; una clave expuesta no se corrige, se rota. */}
                {open && data.status !== 'corregido' && data.file && projectCan('ai_fix_request') && ['sast', 'dast', 'datos'].includes(data.category) && (
                  <ProposeFixButton projectKey={project.key} sourceKind="hallazgo" sourceId={data.id} onDone={(m) => { setToast(m); void reload() }} />
                )}
                {open && data.category === 'secreto' && projectCan('ai_fix_request') && <span className="muted" style={{ fontSize: 13 }}>Una clave expuesta no se corrige con IA: hay que cambiarla (rotarla) y luego quitarla del código.</span>}
                {data.decision && (data.status === 'falso_positivo' || data.status === 'riesgo_aceptado') && (
                  <div className="notice notice-info" style={{ display: 'grid', gap: 4 }}>
                    <b>{FINDING_STATUS[data.status][0]}</b>
                    <span>{data.decision.reason}</span>
                    <small>Decidió {data.decision.by ?? 'alguien'} el {new Date(data.decision.at).toLocaleDateString('es-PE')}{data.decision.expires_on ? ` · vence el ${new Date(data.decision.expires_on + 'T12:00:00').toLocaleDateString('es-PE')}` : ''}</small>
                    {data.can.accept && <Button small onClick={() => { if (window.confirm('¿Quitar la decisión? El hallazgo vuelve a estar abierto.')) void act(() => api.delete(`${url}/decision`)) }}>Quitar decisión</Button>}
                  </div>
                )}
              </Card>
              <Card title="Incidencia vinculada">
                {data.issue_detail ? (
                  <span style={{ fontSize: 14 }}>
                    <Link to={`/proyectos/${project.key}/incidencias/${data.issue_detail.key.split('-').pop()}`}><b>{data.issue_detail.key}</b></Link> · {data.issue_detail.title}{data.issue_detail.status ? ` · ${data.issue_detail.status}` : ''}
                  </span>
                ) : <span className="muted">Ninguna todavía.</span>}
              </Card>
              <Card title="Ocurrencias">
                {data.occurrences.length === 0 ? <span className="muted">—</span> : data.occurrences.map((o) => (
                  <div key={`${o.job_id}-${o.engine}`} style={{ fontSize: 13.5 }}>{ENGINE[o.engine] ?? o.engine} · escaneo {o.job_id} · {when(o.at)}</div>
                ))}
                <Link to={`/proyectos/${project.key}/seguridad/escaneos`} style={{ fontSize: 13 }}>Ver escaneos</Link>
              </Card>
            </div>
          </div>
          {deciding && <DecisionModal url={url} onClose={() => setDeciding(false)} onDone={(m) => { setDeciding(false); setToast(m); void reload() }} />}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

function DecisionModal({ url, onClose, onDone }: { url: string; onClose: () => void; onDone: (m: string) => void }) {
  const [decision, setDecision] = useState<'riesgo_aceptado' | 'falso_positivo'>('riesgo_aceptado')
  const [reason, setReason] = useState('')
  const [{ min, max }] = useState(() => ({ min: dayFromNow(1), max: dayFromNow(365) }))
  const [expires, setExpires] = useState(() => dayFromNow(90))
  const { busy, error, run, field } = useSubmit()

  const save = () =>
    void run(async () => {
      const { data } = await api.post<{ message: string }>(`${url}/decision`, { decision, reason, expires_on: decision === 'riesgo_aceptado' ? expires : null })
      onDone(data.message)
    })

  return (
    <Modal title="Falso positivo o riesgo aceptado" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy} onClick={save}>Guardar decisión</Button></>}>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <SelectField label="Decisión" value={decision} onChange={(e) => setDecision(e.target.value as typeof decision)}>
        <option value="riesgo_aceptado">Riesgo aceptado</option>
        <option value="falso_positivo">Falso positivo</option>
      </SelectField>
      <label className="fl">
        Justificación (obligatoria)
        <textarea className="in" rows={3} maxLength={2000} value={reason} onChange={(e) => setReason(e.target.value)} placeholder={decision === 'riesgo_aceptado' ? 'Solo accesible en red interna hasta la versión 2.5.' : 'Es código de prueba que no llega a producción.'} />
        {field('reason') && <span className="field-error">{field('reason')}</span>}
      </label>
      {decision === 'riesgo_aceptado' && <TextField label="Vence el (máximo 365 días)" type="date" min={min} max={max} value={expires} onChange={(e) => setExpires(e.target.value)} error={field('expires_on')} />}
      <p className="muted" style={{ fontSize: 13 }}>
        {decision === 'riesgo_aceptado' ? 'Requiere el permiso «Aceptar riesgos». Al vencer, el hallazgo vuelve a abrirse.' : 'El hallazgo queda silenciado para esta huella: si el motor lo vuelve a ver, no se reabre. Se puede quitar la decisión cuando quieras.'}
      </p>
    </Modal>
  )
}

type Suggestion = { text: string; provider: string; model: string; label: string; issue: { number: number; key: string } | null }

/** S12-5: sugerencia del asistente con IA. Solo propone; copiarla a la incidencia lo decide la persona. */
function AssistantCard({ url, projectKey, onToast }: { url: string; projectKey: string; onToast: (m: string) => void }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [s, setS] = useState<Suggestion | null>(null)

  async function ask() {
    setBusy(true)
    setError(null)
    try {
      setS((await api.post<{ data: Suggestion }>(`${url}/asistente`)).data.data)
    } catch (e) {
      setError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  async function copy() {
    if (!s?.issue) return
    try {
      await api.post(`/proyectos/${projectKey}/incidencias/${s.issue.number}/comentarios`, { body: `Sugerencia del asistente (${s.label}):\n\n${s.text}` })
      onToast(`Copiado a ${s.issue.key} como comentario. El hallazgo sigue en su estado; lo cierra la verificación.`)
      setS(null)
    } catch (e) {
      setError(readError(e).message)
    }
  }

  return (
    <Card title="Asistente con IA">
      {!s && <Button onClick={() => void ask()} disabled={busy}>{busy ? 'Pidiendo sugerencia…' : 'Pedir sugerencia al asistente'}</Button>}
      {error && <div className="notice notice-info" role="status">{error}</div>}
      {s && (
        <div className="ai-suggest">
          <span className="ai-tag">{s.label}</span>
          <div className="ai-text">{s.text}</div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {s.issue ? <Button variant="primary" onClick={() => void copy()}>Copiar a la incidencia</Button> : <span className="muted" style={{ fontSize: 13 }}>Crea una incidencia para poder copiarla.</span>}
            <Button onClick={() => setS(null)}>Descartar</Button>
          </div>
        </div>
      )}
      <span className="muted" style={{ fontSize: 12.5 }}>Se envía solo el título, la descripción y unas líneas del fragmento. Nunca claves ni el repositorio.</span>
    </Card>
  )
}
