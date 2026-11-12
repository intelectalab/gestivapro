import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { Link, NavLink, useParams } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Table, type ChipTone, type Column } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { dateTime, useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from './ProjectRoute'

/** Ciclo de vida: vista general por proyecto y, dentro del proyecto, fases y puertas, entornos, trazabilidad, bitácora y orquestación. */

type GateRow = { id: number; kind: 'manual' | 'auto' | 'security'; check_key: string | null; name: string; state: 'cumple' | 'falla' | 'pendiente' | 'proximo' | 'aprobada'; detail: string }
type PhaseRow = { id: number; name: string; status: 'pendiente' | 'en_curso' | 'aprobada'; started_at: string | null; approved_at: string | null; approved_by: string | null; forced: boolean; gates: GateRow[]; blocking: GateRow[] }
type Cycle = {
  model: string
  model_name: string
  block: boolean
  phases: PhaseRow[]
  current: { id: number; name: string } | null
  gates_passed: number
  gates_total: number
  blocked_by: string | null
  can: { approve: boolean; manage: boolean }
  catalog: { models: Record<string, string>; checks: Record<string, string>; security: Record<string, { name: string; sprint: string }> }
}

const GATE: Record<GateRow['state'], [string, ChipTone]> = { cumple: ['cumple', 'ok'], falla: ['falla', 'crit'], pendiente: ['pendiente', 'media'], proximo: ['próximamente', 'gris'], aprobada: ['aprobada', 'ok'] }

// ---------- Vista general (menú «Ciclo de vida») ----------

type PortfolioRow = { key: string; name: string; model: string; phase: string | null; gates_passed: number; gates_total: number; blocked_by: string | null }

export function LifecyclePortfolioPage() {
  const { data, reload, error, loading } = useApi<PortfolioRow[]>('/ciclo-de-vida')
  const cols: Column<PortfolioRow>[] = [
    { key: 'p', title: 'Proyecto', render: (r) => <Link to={`/proyectos/${r.key}/ciclo`}>{r.name}</Link> },
    { key: 'm', title: 'Modelo', render: (r) => r.model },
    { key: 'f', title: 'Fase actual', render: (r) => r.phase ?? '—' },
    { key: 'g', title: 'Puertas', render: (r) => `${r.gates_passed} de ${r.gates_total}` },
    { key: 'b', title: 'Bloqueo', render: (r) => (r.blocked_by ? <Chip tone="alta">{r.blocked_by}</Chip> : '—') },
  ]
  return (
    <AppShell crumb="Proyectos" title="Ciclo de vida">
      <p className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>Fase de cada proyecto y sus puertas de calidad.</p>
      <Card title="Proyectos por fase">
        <Table columns={cols} rows={data ?? []} rowKey={(r) => r.key} empty={data ? 'No ves el ciclo de vida de ningún proyecto.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </AppShell>
  )
}

// ---------- Dentro del proyecto ----------

const TABS = [
  { slug: '', label: 'Resumen', title: 'Ciclo de vida', perm: 'code_view' },
  { slug: 'entornos', label: 'Entornos y despliegues', title: 'Entornos y despliegues', perm: 'view' },
  { slug: 'trazabilidad', label: 'Trazabilidad', title: 'Trazabilidad', perm: 'code_view' },
  { slug: 'bitacora', label: 'Bitácora', title: 'Bitácora', perm: 'code_view' },
  { slug: 'orquestacion', label: 'Orquestación', title: 'Orquestación', perm: 'manage' },
]

export function CycleRoute() {
  const { tab = '' } = useParams()
  const { can } = useProject()
  const meta = TABS.find((t) => t.slug === tab) ?? TABS[0]
  if (!can(meta.perm)) {
    return (
      <CycleShell slug={meta.slug}>
        <EmptyState title={meta.perm === 'manage' ? 'Solo quien administra el proyecto cambia el ciclo de vida' : 'Tu rol no ve el detalle del ciclo de vida'}>
          {can('view') && <p className="muted"><Link to="entornos">Ver en qué entorno está cada versión</Link></p>}
        </EmptyState>
      </CycleShell>
    )
  }
  switch (meta.slug) {
    case 'entornos': return <EnvironmentsTab />
    case 'trazabilidad': return <TraceTab />
    case 'bitacora': return <LogTab />
    case 'orquestacion': return <OrchestrationTab />
    default: return <SummaryTab />
  }
}

function CycleShell({ slug, intro, children }: { slug: string; intro?: string; children: ReactNode }) {
  const { project, can } = useProject()
  const meta = TABS.find((t) => t.slug === slug) ?? TABS[0]
  return (
    <ProjectShell
      title={meta.title}
      tabs={
        <nav className="tabs" aria-label="Pestañas">
          {TABS.filter((t) => can(t.perm) || t.slug === slug).map((t) => (
            <NavLink key={t.slug} end to={`/proyectos/${project.key}/ciclo${t.slug ? `/${t.slug}` : ''}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>
              {t.label}
            </NavLink>
          ))}
        </nav>
      }
    >
      {intro && <p className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>{intro}</p>}
      {children}
    </ProjectShell>
  )
}

const PHASE: Record<PhaseRow['status'], [string, ChipTone]> = { aprobada: ['Aprobada', 'ok'], en_curso: ['En curso', 'baja'], pendiente: ['Pendiente', 'gris'] }

function SummaryTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<Cycle>(`/proyectos/${project.key}/ciclo`)
  const [toast, setToast] = useState<string | null>(null)
  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await reload()
  }

  const intro = data ? `Modelo ${data.model_name}. ${data.block ? 'Una puerta que falla bloquea el avance.' : 'El bloqueo está apagado: se puede avanzar con puertas pendientes (queda anotado).'} Las puertas de seguridad y del Estándar mínimo llegan en S5.` : ''
  return (
    <CycleShell slug="" intro={intro}>
      {data?.phases.map((p) => {
        const current = p.status === 'en_curso'
        const blocked = current && p.blocking.length > 0
        const [label, tone] = blocked ? ['Bloqueada', 'crit' as ChipTone] : PHASE[p.status]
        return (
          <section key={p.id} className="card card-sec" aria-label={`Fase ${p.name}`}>
            <h2>
              {p.name} <Chip tone={tone}>{label}</Chip>
            </h2>
            {p.gates.length === 0 && <span className="muted" style={{ fontSize: 13 }}>Sin puertas en esta fase.</span>}
            {p.gates.map((g) => (
              <div key={g.id} style={{ fontSize: 14, display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <span>• {g.name}</span>
                <Chip tone={GATE[g.state][1]}>{GATE[g.state][0]}</Chip>
                {g.state !== 'aprobada' && <span className="muted" style={{ fontSize: 12.5 }}>{g.detail}</span>}
                {current && g.kind === 'manual' && data.can.approve && (
                  g.state === 'cumple'
                    ? <Button small onClick={() => void act(() => api.delete(`/proyectos/${project.key}/ciclo/puertas/${g.id}`))}>Quitar aprobación</Button>
                    : <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/ciclo/puertas/${g.id}`))}>Aprobar</Button>
                )}
              </div>
            ))}
            {p.status === 'aprobada' && p.approved_by && <span className="muted" style={{ fontSize: 12.5 }}>Aprobada por {p.approved_by} el {p.approved_at ? new Date(p.approved_at).toLocaleDateString('es-PE') : ''}{p.forced ? ' con puertas pendientes' : ''}.</span>}
            {current && data.can.approve && data.phases[data.phases.length - 1].id !== p.id && (
              <Button variant="primary" disabled={blocked && data.block} onClick={() => window.confirm(`¿Aprobar «${p.name}» y pasar a la siguiente fase?`) && void act(() => api.post(`/proyectos/${project.key}/ciclo/avanzar`))}>
                Aprobar fase y avanzar
              </Button>
            )}
          </section>
        )
      })}
      {!data && <LoadState loading={loading} error={error} onRetry={() => void reload()} />}
      <Link to={`/proyectos/${project.key}/entrega`} style={{ fontSize: 13 }}>Ir al Estándar mínimo</Link>
      <Toast message={toast} onDone={() => setToast(null)} />
    </CycleShell>
  )
}

// ---------- Entornos y despliegues ----------

type EnvRow = { id: number; name: string; kind: string; current: null | { version: string; at: string; by: string; source: string } }
type DeployRow = { id: number; environment: string; environment_kind: string; version: string; version_name: string | null; commit: string | null; artifact_sha256: string | null; source: string; status: 'correcto' | 'fallido' | 'revertido'; notes: string | null; by: string; at: string; mfa: boolean; signature_ok: boolean }
type Envs = { environments: EnvRow[]; history: DeployRow[]; versions: { id: number; name: string }[]; can: { deploy: boolean; deploy_prod: boolean; manage: boolean }; mfa_enabled: boolean }

const DEPLOY: Record<DeployRow['status'], [string, ChipTone]> = { correcto: ['Correcto', 'ok'], fallido: ['Fallido', 'crit'], revertido: ['Revertido', 'alta'] }

function EnvironmentsTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<Envs>(`/proyectos/${project.key}/entornos`)
  const [open, setOpen] = useState(false)
  const [envOpen, setEnvOpen] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  const envCols: Column<EnvRow>[] = [
    { key: 'e', title: 'Entorno', render: (e) => e.name },
    { key: 'v', title: 'Versión', render: (e) => e.current?.version ?? <span className="muted">Sin desplegar</span> },
    { key: 'f', title: 'Fecha', render: (e) => (e.current ? when(e.current.at) : '—') },
    { key: 'p', title: 'Por', render: (e) => e.current?.by ?? '—' },
    ...(data?.can.manage ? [{ key: 'x', title: '', render: (e: EnvRow) => !e.current && <Button small onClick={() => window.confirm(`¿Quitar el entorno ${e.name}?`) && void api.delete<{ message: string }>(`/proyectos/${project.key}/entornos/${e.id}`).then((r) => { setToast(r.data.message); void reload() }).catch((err) => setToast(readError(err).message))}>Quitar</Button> }] : []),
  ]
  const canChange = (d: DeployRow) => (d.environment_kind === 'produccion' ? data?.can.deploy_prod : data?.can.deploy)
  const histCols: Column<DeployRow>[] = [
    { key: 'w', title: 'Cuándo', render: (d) => <span style={{ whiteSpace: 'nowrap' }}>{dateTime(d.at)}</span> },
    { key: 'e', title: 'Entorno', render: (d) => d.environment },
    { key: 'v', title: 'Versión', render: (d) => <>{d.version}{d.commit && <div className="muted" style={{ fontSize: 12 }}><code>{d.commit}</code></div>}</> },
    { key: 'p', title: 'Por', render: (d) => <>{d.by}{d.mfa && <div className="muted" style={{ fontSize: 12 }}>con segundo factor</div>}</> },
    {
      key: 's',
      title: 'Estado',
      render: (d) =>
        canChange(d) ? (
          <select className="in" style={{ padding: '4px 8px' }} aria-label={`Estado del despliegue ${d.version} en ${d.environment}`} value={d.status} onChange={async (e) => { try { setToast((await api.patch<{ message: string }>(`/proyectos/${project.key}/despliegues/${d.id}`, { status: e.target.value })).data.message); await reload() } catch (err) { setToast(readError(err).message) } }}>
            <option value="correcto">Correcto</option><option value="fallido">Fallido</option><option value="revertido">Revertido</option>
          </select>
        ) : <Chip tone={DEPLOY[d.status][1]}>{DEPLOY[d.status][0]}</Chip>,
    },
    { key: 'f', title: 'Firma', render: (d) => (d.signature_ok ? <Chip tone="ok">Íntegra</Chip> : <Chip tone="crit">No coincide</Chip>) },
  ]

  return (
    <CycleShell slug="entornos" intro="Qué versión está en cada entorno. GestivaPro registra los despliegues; no instala nada en los servidores.">
      <Card title="Entornos">
        <Table columns={envCols} rows={data?.environments ?? []} rowKey={(e) => e.id} empty={data ? 'Sin entornos.' : 'Cargando…'} state={{ loading, error, reload }} />
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          {(data?.can.deploy || data?.can.deploy_prod) && <Button variant="primary" onClick={() => setOpen(true)}>Registrar despliegue</Button>}
          {data?.can.manage && <Button onClick={() => setEnvOpen(true)}>+ Agregar entorno</Button>}
        </div>
      </Card>
      <Card title="Historial de despliegues">
        <Table columns={histCols} rows={data?.history ?? []} rowKey={(d) => d.id} empty={data ? 'Todavía no hay despliegues registrados.' : 'Cargando…'} state={{ loading, error, reload }} />
        <span className="muted" style={{ fontSize: 12.5 }}>Cada registro va firmado: si alguien lo cambiara por fuera del sistema, la firma deja de coincidir. Solo se puede cambiar su estado.</span>
      </Card>
      {data && open && <DeployModal envs={data} onClose={() => setOpen(false)} onDone={(m) => { setOpen(false); setToast(m); void reload() }} />}
      {envOpen && <EnvironmentModal onClose={() => setEnvOpen(false)} onDone={(m) => { setEnvOpen(false); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </CycleShell>
  )
}

function DeployModal({ envs, onClose, onDone }: { envs: Envs; onClose: () => void; onDone: (message: string) => void }) {
  const { project } = useProject()
  const allowed = envs.environments.filter((e) => (e.kind === 'produccion' ? envs.can.deploy_prod : envs.can.deploy))
  const [v, setV] = useState({ environment_id: allowed[0]?.id ?? 0, version_id: String(envs.versions[0]?.id ?? ''), version_label: '', commit_sha: '', artifact_sha256: '', notes: '', code: '' })
  const form = useSubmit()
  const env = envs.environments.find((e) => e.id === v.environment_id)
  const prod = env?.kind === 'produccion'

  return (
    <Modal
      title="Registrar despliegue"
      open
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || (prod && !envs.mfa_enabled)} onClick={() => form.run(async () => {
            const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/despliegues`, {
              environment_id: v.environment_id,
              version_id: v.version_id ? Number(v.version_id) : null,
              version_label: v.version_label.trim() || null,
              commit_sha: v.commit_sha.trim() || null,
              artifact_sha256: v.artifact_sha256.trim() || null,
              notes: v.notes.trim() || null,
              code: prod ? v.code.trim() : null,
            })
            onDone(data.message)
          })}>
            Registrar
          </Button>
        </>
      }
    >
      <SelectField label="Entorno" value={v.environment_id} onChange={(e) => setV({ ...v, environment_id: Number(e.target.value) })} error={form.field('environment_id')}>
        {allowed.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}
      </SelectField>
      <SelectField label="Versión del proyecto" value={v.version_id} onChange={(e) => setV({ ...v, version_id: e.target.value })} error={form.field('version_id')}>
        <option value="">Otra (escríbela abajo)</option>
        {envs.versions.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
      </SelectField>
      <TextField label="Qué se instaló exactamente" placeholder="por ejemplo 2.4-rc1 (opcional si elegiste la versión)" value={v.version_label} onChange={(e) => setV({ ...v, version_label: e.target.value })} error={form.field('version_label')} />
      <TextField label="Commit (opcional)" placeholder="a1f9c2e" value={v.commit_sha} onChange={(e) => setV({ ...v, commit_sha: e.target.value })} error={form.field('commit_sha')} />
      <TextField label="Huella SHA-256 del artefacto (opcional)" value={v.artifact_sha256} onChange={(e) => setV({ ...v, artifact_sha256: e.target.value })} error={form.field('artifact_sha256')} hint="Sirve para comprobar después que se instaló exactamente ese archivo." />
      <label className="fl">Notas<textarea className="in" rows={2} maxLength={500} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} /></label>
      {prod && (envs.mfa_enabled
        ? <TextField label="Código del segundo factor" inputMode="numeric" autoComplete="one-time-code" value={v.code} onChange={(e) => setV({ ...v, code: e.target.value })} error={form.field('code')} hint="Producción pide confirmar con tu app autenticadora." />
        : <Notice>Para registrar un despliegue a Producción activa el segundo factor en <Link to="/mi-cuenta">Mi cuenta</Link>.</Notice>)}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

function EnvironmentModal({ onClose, onDone }: { onClose: () => void; onDone: (message: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ name: '', kind: 'otro' })
  const form = useSubmit()
  return (
    <Modal title="Agregar entorno" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !v.name} onClick={() => form.run(async () => onDone((await api.post<{ message: string }>(`/proyectos/${project.key}/entornos`, v)).data.message))}>Agregar</Button></>}>
      <TextField label="Nombre" placeholder="por ejemplo Capacitación" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
      <SelectField label="Tipo" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value })}>
        <option value="desarrollo">Desarrollo</option><option value="staging">Staging (pruebas)</option><option value="produccion">Producción</option><option value="otro">Otro</option>
      </SelectField>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

// ---------- Trazabilidad ----------

type TraceRow = { key: string; number: number; title: string; done: boolean; issues: { key: string; number: number }[]; pull_requests: { number: number; state: string }[]; criteria_done: number; criteria_total: number; deployed: string | null }

function TraceTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<TraceRow[]>(`/proyectos/${project.key}/ciclo/trazabilidad`)
  const cols: Column<TraceRow>[] = [
    { key: 'r', title: 'Requisito', render: (r) => <Link to={`/proyectos/${project.key}/incidencias/${r.number}`}>{r.key} {r.title.replace(/^Requisito:\s*/i, '')}</Link> },
    { key: 'i', title: 'Incidencias', render: (r) => (r.issues.length ? r.issues.map((i, n) => <span key={i.key}>{n > 0 && ', '}<Link to={`/proyectos/${project.key}/incidencias/${i.number}`}>{i.key}</Link></span>) : <span className="muted">Ninguna</span>) },
    { key: 'p', title: 'PR', render: (r) => (r.pull_requests.length ? r.pull_requests.map((p) => `#${p.number}`).join(', ') : '—') },
    { key: 't', title: 'Pruebas', render: (r) => (r.criteria_total ? <Chip tone={r.criteria_done === r.criteria_total ? 'ok' : 'media'}>{r.criteria_done} de {r.criteria_total}</Chip> : '—') },
    { key: 'd', title: 'Desplegado', render: (r) => r.deployed ?? '—' },
  ]
  return (
    <CycleShell slug="trazabilidad" intro="Requisito → incidencia → PR → prueba → despliegue. Las pruebas cuentan los criterios de aceptación cumplidos; los resultados del CI llegan en S4.">
      <Card title="Matriz de trazabilidad">
        <Table columns={cols} rows={data ?? []} rowKey={(r) => r.key} empty={data ? 'Todavía no hay requisitos. Crea una incidencia de tipo «Requisito» y, en cada incidencia, marca qué requisito cubre.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </CycleShell>
  )
}

// ---------- Bitácora ----------

type LogRow = { id: number; at: string; user: string; summary: string; action: string }

function LogTab() {
  const { project } = useProject()
  const [rows, setRows] = useState<LogRow[]>([])
  const [meta, setMeta] = useState({ page: 0, pages: 1 })
  const load = useCallback(async (page: number) => {
    const { data } = await api.get<{ data: LogRow[]; meta: { page: number; pages: number } }>(`/proyectos/${project.key}/ciclo/bitacora`, { params: { page } })
    setRows((r) => (page === 1 ? data.data : [...r, ...data.data]))
    setMeta(data.meta)
  }, [project.key])
  useEffect(() => {
    let alive = true
    api.get<{ data: LogRow[]; meta: { page: number; pages: number } }>(`/proyectos/${project.key}/ciclo/bitacora`, { params: { page: 1 } }).then(({ data }) => {
      if (!alive) return
      setRows(data.data)
      setMeta(data.meta)
    })
    return () => {
      alive = false
    }
  }, [project.key])

  return (
    <CycleShell slug="bitacora" intro="Cambios de fase, aprobaciones de puertas, versiones, releases y despliegues.">
      <Card title="Bitácora">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Fecha</th><th>Evento</th><th>Por</th></tr></thead>
            <tbody>
              {rows.map((a) => <tr key={a.id}><td style={{ whiteSpace: 'nowrap' }}>{dateTime(a.at)}</td><td>{a.summary}</td><td>{a.user}</td></tr>)}
              {meta.page > 0 && rows.length === 0 && <tr><td colSpan={3} className="muted">Sin eventos todavía.</td></tr>}
            </tbody>
          </table>
        </div>
        {meta.page < meta.pages && <div><Button small onClick={() => void load(meta.page + 1)}>Ver más</Button></div>}
      </Card>
    </CycleShell>
  )
}

// ---------- Orquestación ----------

type EditGate = { id: number | null; kind: GateRow['kind']; check_key: string | null; name: string }
type EditPhase = { id: number | null; name: string; status: PhaseRow['status'] | 'nueva'; gates: EditGate[] }

function OrchestrationTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<Cycle>(`/proyectos/${project.key}/ciclo`)
  if (!data) return <CycleShell slug="orquestacion"><LoadState loading={loading} error={error} onRetry={() => void reload()} /></CycleShell>
  return <OrchestrationEditor key={JSON.stringify(data.phases.map((p) => [p.id, p.name, p.gates.length])) + data.model + data.block} data={data} reload={reload} />
}

function OrchestrationEditor({ data, reload }: { data: Cycle; reload: () => Promise<void> }) {
  const { project, reload: reloadProject } = useProject()
  const [model, setModel] = useState(data.model)
  const [block, setBlock] = useState(data.block)
  const [phases, setPhases] = useState<EditPhase[]>(data.phases.map((p) => ({ id: p.id, name: p.name, status: p.status, gates: p.gates.map((g) => ({ id: g.id, kind: g.kind, check_key: g.check_key, name: g.name })) })))
  const [adding, setAdding] = useState<number | null>(null)
  const form = useSubmit()

  const setPhase = (i: number, change: Partial<EditPhase>) => setPhases((ps) => ps.map((p, n) => (n === i ? { ...p, ...change } : p)))
  const move = (i: number, d: -1 | 1) => setPhases((ps) => { const c = [...ps]; const j = i + d; if (j < 0 || j >= c.length) return ps; [c[i], c[j]] = [c[j], c[i]]; return c })

  const save = () =>
    form.run(async () => {
      const body: Record<string, unknown> = { block }
      if (model !== data.model) {
        if (!window.confirm(`Cambiar el modelo a ${data.catalog.models[model]} reinicia las fases y sus aprobaciones. ¿Seguir?`)) return
        body.model = model
      } else {
        body.phases = phases.map((p) => ({ id: p.id, name: p.name, gates: p.gates.map((g) => ({ id: g.id, kind: g.kind, check_key: g.check_key, name: g.name })) }))
      }
      const { data: res } = await api.put<{ message: string }>(`/proyectos/${project.key}/ciclo`, body)
      await reloadProject()
      await reload()
      return res.message
    })

  return (
    <CycleShell slug="orquestacion" intro="Modelo del ciclo de vida, fases y puertas configurables.">
      <Card title="Modelo">
        <div className="grid-form">
          <SelectField label="Modelo" value={model} onChange={(e) => setModel(e.target.value)}>
            {Object.entries(data.catalog.models).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </SelectField>
          <label className="check" style={{ alignSelf: 'end' }}><input type="checkbox" checked={block} onChange={(e) => setBlock(e.target.checked)} /> Bloquear el avance si una puerta falla</label>
        </div>
        <label className="check"><input type="checkbox" checked disabled /> Puertas de seguridad del Estándar mínimo <span className="muted" style={{ fontWeight: 400 }}>(se muestran; bloquean desde S5)</span></label>
        {model !== data.model && <Notice tone="info">Al guardar, las fases vuelven a empezar con las de {data.catalog.models[model]}.</Notice>}
      </Card>
      {model === data.model && (
        <Card title="Fases y puertas">
          {phases.map((p, i) => (
            <div key={p.id ?? `n${i}`} style={{ border: '1px solid var(--border)', borderRadius: 10, padding: 12, display: 'flex', flexDirection: 'column', gap: 8 }}>
              <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <input className="in" style={{ flex: '1 1 200px' }} aria-label={`Nombre de la fase ${i + 1}`} value={p.name} maxLength={80} onChange={(e) => setPhase(i, { name: e.target.value })} />
                {p.status !== 'nueva' && <Chip tone={PHASE[p.status as PhaseRow['status']][1]}>{PHASE[p.status as PhaseRow['status']][0]}</Chip>}
                <Button small aria-label="Subir" disabled={i === 0} onClick={() => move(i, -1)}>↑</Button>
                <Button small aria-label="Bajar" disabled={i === phases.length - 1} onClick={() => move(i, 1)}>↓</Button>
                <Button small disabled={phases.length === 1} onClick={() => setPhases((ps) => ps.filter((_, n) => n !== i))}>Quitar fase</Button>
              </div>
              {p.gates.map((g, j) => (
                <div key={g.id ?? `g${j}`} style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', fontSize: 14, paddingLeft: 6 }}>
                  <span>• {g.kind === 'manual' ? 'Manual' : g.kind === 'auto' ? 'Automática' : 'Seguridad'}:</span>
                  {g.kind === 'manual'
                    ? <input className="in" style={{ flex: '1 1 200px', padding: '5px 8px' }} aria-label="Nombre de la puerta" value={g.name} maxLength={120} onChange={(e) => setPhase(i, { gates: p.gates.map((x, n) => (n === j ? { ...x, name: e.target.value } : x)) })} />
                    : <span>{g.name}</span>}
                  <Button small onClick={() => setPhase(i, { gates: p.gates.filter((_, n) => n !== j) })}>Quitar</Button>
                </div>
              ))}
              {adding === i ? (
                <AddGate catalog={data.catalog} onAdd={(g) => { setPhase(i, { gates: [...p.gates, g] }); setAdding(null) }} onCancel={() => setAdding(null)} />
              ) : (
                <div><Button small onClick={() => setAdding(i)}>+ Puerta</Button></div>
              )}
            </div>
          ))}
          <div><Button small onClick={() => setPhases((ps) => [...ps, { id: null, name: 'Nueva fase', status: 'nueva', gates: [] }])}>+ Fase</Button></div>
        </Card>
      )}
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error ? form.error.message : null}</Notice>
      <div><Button variant="primary" disabled={form.busy} onClick={() => void save()}>Guardar</Button></div>
    </CycleShell>
  )
}

function AddGate({ catalog, onAdd, onCancel }: { catalog: Cycle['catalog']; onAdd: (g: EditGate) => void; onCancel: () => void }) {
  const [kind, setKind] = useState<EditGate['kind']>('manual')
  const [check, setCheck] = useState(Object.keys(catalog.checks)[0])
  const [sec, setSec] = useState(Object.keys(catalog.security)[0])
  const [name, setName] = useState('')
  return (
    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', paddingLeft: 6 }}>
      <select className="in" style={{ padding: '5px 8px' }} aria-label="Tipo de puerta" value={kind} onChange={(e) => setKind(e.target.value as EditGate['kind'])}>
        <option value="manual">Manual (la aprueba una persona)</option><option value="auto">Automática</option><option value="security">Seguridad</option>
      </select>
      {kind === 'manual' && <input className="in" style={{ padding: '5px 8px' }} aria-label="Nombre de la puerta nueva" placeholder="por ejemplo Diseño revisado" value={name} onChange={(e) => setName(e.target.value)} />}
      {kind === 'auto' && <select className="in" style={{ padding: '5px 8px' }} aria-label="Comprobación" value={check} onChange={(e) => setCheck(e.target.value)}>{Object.entries(catalog.checks).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select>}
      {kind === 'security' && <select className="in" style={{ padding: '5px 8px' }} aria-label="Puerta de seguridad" value={sec} onChange={(e) => setSec(e.target.value)}>{Object.entries(catalog.security).map(([k, v]) => <option key={k} value={k}>{v.name} ({v.sprint})</option>)}</select>}
      <Button small variant="primary" disabled={kind === 'manual' && !name.trim()} onClick={() => onAdd(kind === 'manual' ? { id: null, kind, check_key: null, name: name.trim() } : kind === 'auto' ? { id: null, kind, check_key: check, name: catalog.checks[check] } : { id: null, kind, check_key: sec, name: catalog.security[sec].name })}>Agregar</Button>
      <Button small onClick={onCancel}>Cancelar</Button>
    </div>
  )
}
