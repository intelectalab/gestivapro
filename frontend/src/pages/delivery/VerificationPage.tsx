import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { ProjectShell } from '../projects/ProjectRoute'
import './verification.css'

type Kind = 'avance' | 'completa' | 'hallazgos'
type Opinion = 'real' | 'falso_positivo' | 'dudoso'
type Consensus = 'confirmada' | 'rechazada' | 'sin_revisar'
type Run = {
  id: number; kind: Kind; cross?: boolean; status: string; estimate_tokens: number; estimate_usd: number | null; parts_total: number; parts_done: number
  tokens_used: number; commit: string | null; error: string | null; by: string | null; created_at: string | null; finished_at: string | null
  summary: {
    verdicts: Record<string, number>; findings: Record<string, number>; part_errors: string[]; provider: string | null; model: string | null
    opinions?: Partial<Record<Opinion, number>>; consensus?: Partial<Record<Consensus, number>>; second?: { provider: string | null; model: string | null } | null
  }
}
type Criterion = { id?: number; text?: string; met?: boolean; status?: string; evidence: string; file: string | null; line?: number | null }
type Item = { id: number; verdict: string; criteria: Criterion[]; note: string | null; review: string; issue: { number: number; key: string; title: string; status: string | null; done: boolean } | null }
type Finding = {
  id: number; part: number; kind: string; severity: string; certainty: string; requirement: string | null; file: string | null; line: number | null; evidence: string; reproduction: string | null; suggested_test: string | null; status: string; decision_note: string | null; issue_id: number | null; case_id: number | null
  /** S38: en la revisión de hallazgos, el hallazgo revisado y lo que opinó cada IA. */
  finding_id?: number | null; ai_verdict?: Opinion | null; consensus?: Consensus | null
  second_opinion?: { provider: string | null; model: string | null; verdict: 'confirma' | 'rechaza' | 'no_se_puede'; evidence: string } | null
  finding?: { id: number; title: string; status: string; severity: string } | null
}
type Detail = Run & { items: Item[]; findings: Finding[]; job: { id: number; status: string; error: string | null; log: string[] } | null }
type Data = {
  runs: Run[]
  versions: { id: number; name: string; status: string }[]
  sprints: { id: number; name: string; status: string }[]
  assets: { id: number; name: string; kind: string }[]
  ai: { ready: boolean; provider: string | null; model: string | null; second?: Second }
  open_findings?: Partial<Record<Severity, number>>
  can: { progress: boolean; full: boolean; findings?: boolean; triage?: boolean }
}
type Second = { ready: boolean; provider: string | null; model: string | null }
type Severity = 'critica' | 'alta' | 'media' | 'baja'
type Estimate = { tokens: number; usd: number | null; month_used: number; month_cap: number; parts: number; issues?: number; with_code?: number; without_code?: number; files?: number; too_big?: boolean; folders?: { folder: string; parts: number }[]; findings?: number; cross?: boolean }

const VERDICT: Record<string, [string, ChipTone]> = {
  cumple: ['Cumple', 'ok'], parcial: ['Cumple en parte', 'media'], no_visto: ['No se ve en el código', 'crit'], sin_codigo: ['Sin código vinculado', 'gris'],
  error: ['No se pudo revisar', 'crit'], pendiente: ['Revisando…', 'gris'], cubierto: ['Cubierto', 'ok'], no_encontrado: ['No encontrado', 'crit'],
}
const STATUS: Record<string, [string, ChipTone]> = { en_cola: ['En cola', 'gris'], corriendo: ['Revisando', 'lila'], terminado: ['Terminada', 'ok'], fallo: ['Falló', 'crit'], cancelado: ['Detenida', 'gris'] }
const SEVERITY: Record<string, ChipTone> = { critica: 'crit', alta: 'alta', media: 'media', baja: 'baja' }
const SEVERITIES: [Severity, string][] = [['critica', 'Crítica'], ['alta', 'Alta'], ['media', 'Media'], ['baja', 'Baja']]
const SEV_LABEL: Record<string, string> = Object.fromEntries(SEVERITIES)
const KIND: Record<Kind, string> = { avance: 'Verificar avance', completa: 'Revisión completa', hallazgos: 'Revisión de hallazgos' }
const OPINION: Record<Opinion, [string, ChipTone]> = { real: ['Real', 'alta'], falso_positivo: ['Falso positivo', 'gris'], dudoso: ['Dudoso', 'media'] }
const OPINION_COUNT: [Opinion, string, string][] = [['real', 'real', 'reales'], ['falso_positivo', 'falso positivo', 'falsos positivos'], ['dudoso', 'dudoso', 'dudosos']]
const SECOND: Record<string, [string, ChipTone]> = { confirma: ['Confirma', 'alta'], rechaza: ['Rechaza', 'ok'], no_se_puede: ['No se puede saber', 'gris'] }
const CONSENSUS: Record<Consensus, [string, ChipTone]> = { confirmada: ['Confirmada por 2 IA', 'lila'], rechazada: ['La segunda IA la rechazó', 'media'], sin_revisar: ['Sin segunda opinión', 'gris'] }
const FINDING_STATUS: Record<string, string> = { nuevo: 'nuevo', en_correccion: 'en corrección', corregido: 'corregido', cerrado: 'cerrado', falso_positivo: 'falso positivo', riesgo_aceptado: 'riesgo aceptado' }
const who = (p: { provider: string | null; model: string | null } | null | undefined) => [p?.provider, p?.model].filter(Boolean).join(' · ')

/** «3 reales · 1 falso positivo · 2 confirmadas por 2 IA» para la lista de corridas. */
function runSummary(r: Run): string {
  const parts: string[] = []
  for (const [k, one, many] of OPINION_COUNT) {
    const c = r.summary.opinions?.[k]
    if (c) parts.push(`${c} ${c === 1 ? one : many}`)
  }
  const c = r.summary.consensus
  if (c?.confirmada) parts.push(`${c.confirmada} confirmada${c.confirmada === 1 ? '' : 's'} por 2 IA`)
  if (c?.rechazada) parts.push(`${c.rechazada} rechazada${c.rechazada === 1 ? '' : 's'} por la segunda IA`)
  return parts.join(' · ')
}
const n = (v: number) => v.toLocaleString('es-PE')
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '')

/**
 * S37 · Proyecto › Verificación IA: ¿lo terminado está en el código? (B) y revisión completa del repositorio (A).
 * S38: revisión de los hallazgos abiertos y verificación cruzada con un segundo revisor (otra IA).
 */
export function VerificationPage() {
  const { project, can } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/verificacion-ia`)
  const [open, setOpen] = useState<number | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const d = page.data
  const reload = page.reload
  const running = d?.runs.some((r) => r.status === 'en_cola' || r.status === 'corriendo')

  useEffect(() => {
    if (!running) return
    const t = setInterval(() => void reload(), 6000)
    return () => clearInterval(t)
  }, [running, reload])

  if (!can('code_view')) {
    return <ProjectShell title="Verificación IA"><EmptyState title="Tu rol no ve el código del proyecto">La verificación con IA cita código: la ven quienes tienen «Ver código y ciclo».</EmptyState></ProjectShell>
  }

  return (
    <ProjectShell title="Verificación IA">
      <p className="muted vf-intro">La IA compara lo programado con el código y revisa los hallazgos abiertos. Solo observa: nada cambia el estado de una incidencia hasta que una persona lo decide. Antes de correr se muestra cuánto costará.</p>
      <LoadState loading={!d && !page.error} error={page.error} onRetry={() => void page.reload()} />
      {d && (
        <>
          {!d.ai.ready && (
            <Notice tone="info">La IA del supervisor no está activa o falta aceptar su política de datos. La activa el Administrador en <Link to="/configuracion/asistente-ia">Configuración › IA</Link>.</Notice>
          )}
          <div className="vf-grid">
            <ProgressCard data={d} onStarted={async (m, id) => { setToast(m); await page.reload(); setOpen(id) }} />
            <FullCard data={d} onStarted={async (m, id) => { setToast(m); await page.reload(); setOpen(id) }} />
            {d.can.findings && <FindingsCard data={d} onStarted={async (m, id) => { setToast(m); await page.reload(); setOpen(id) }} />}
          </div>
          <Card title="Corridas">
            {d.runs.length === 0 ? <p className="muted">Todavía no se corrió ninguna verificación.</p> : (
              <div className="tf-table-wrap">
                <table className="t">
                  <thead><tr><th>Fecha</th><th>Tipo</th><th>Estado</th><th>Avance</th><th>Tokens</th><th>Pedida por</th><th /></tr></thead>
                  <tbody>
                    {d.runs.map((r) => (
                      <tr key={r.id} className={open === r.id ? 'vf-selected' : ''}>
                        <td>{when(r.created_at)}</td>
                        <td>
                          {KIND[r.kind] ?? r.kind}{r.cross ? <span className="muted"> · con segundo revisor</span> : null}
                          {r.kind === 'hallazgos' && runSummary(r) && <div className="muted vf-run-sum">{runSummary(r)}</div>}
                        </td>
                        <td><Chip tone={STATUS[r.status]?.[1] ?? 'gris'}>{STATUS[r.status]?.[0] ?? r.status}</Chip></td>
                        <td>{r.parts_total ? `${r.parts_done} de ${r.parts_total}` : '—'}</td>
                        <td>{n(r.tokens_used)} <span className="muted">/ {n(r.estimate_tokens)} est.</span></td>
                        <td>{r.by ?? '—'}</td>
                        <td><Button small onClick={() => setOpen(open === r.id ? null : r.id)}>{open === r.id ? 'Ocultar' : 'Ver resultado'}</Button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
          {open && <RunDetail id={open} can={d.can} onChanged={(m) => { setToast(m); void page.reload() }} />}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function EstimateBox({ e, what }: { e: Estimate; what: string }) {
  const after = e.month_used + e.tokens
  return (
    <div className="vf-estimate" role="status">
      <b>{what}</b>
      <span>Unos <b>{n(e.tokens)}</b> tokens{e.usd !== null ? <> · cerca de <b>US$ {e.usd.toFixed(2)}</b></> : null}.</span>
      {e.month_cap > 0 && <span className="muted">Este mes van {n(e.month_used)} de {n(e.month_cap)} tokens; con esta corrida quedarían {n(after)} ({Math.round((100 * after) / e.month_cap)} %).</span>}
      {e.usd === null && <span className="muted">Para ver el costo en dólares, el Administrador puede poner el precio de su proveedor en Configuración › IA.</span>}
    </div>
  )
}

/** S38: casilla del segundo revisor, en la revisión completa y en la de hallazgos. */
function CrossCheck({ second, checked, onChange }: { second: Second | undefined; checked: boolean; onChange: (v: boolean) => void }) {
  const ready = !!second?.ready
  return (
    <div className="vf-cross">
      <label className="check"><input type="checkbox" checked={ready && checked} disabled={!ready} onChange={(e) => onChange(e.target.checked)} /> Con segundo revisor (verificación cruzada)</label>
      <span className="muted vf-help">
        {ready ? `Otra IA (${who(second)}) revisa cada observación con el mismo código y dice si la confirma o la rechaza. Gasta más tokens: el cálculo ya lo incluye.` : 'La activa el Administrador en Configuración › IA › Segundo revisor.'}
      </span>
    </div>
  )
}

function ProgressCard({ data, onStarted }: { data: Data; onStarted: (message: string, id: number) => Promise<void> }) {
  const { project } = useProject()
  const current = data.versions.find((v) => v.status === 'en_curso')
  const [target, setTarget] = useState(current ? `v:${current.id}` : data.versions[0] ? `v:${data.versions[0].id}` : data.sprints[0] ? `s:${data.sprints[0].id}` : '')
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const scope = target.startsWith('s:') ? { sprint_id: Number(target.slice(2)) } : { version_id: Number(target.slice(2)) }
  const disabled = !data.can.progress || !data.ai.ready || !target || busy

  async function calc() {
    setBusy(true); setError(null); setEstimate(null)
    try { setEstimate((await api.post<{ data: Estimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'avance', scope })).data.data) } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'avance', scope, confirm: true })).data
      setEstimate(null)
      await onStarted(r.message, r.data.id)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }

  return (
    <Card title="Verificar avance">
      <p className="muted vf-help">¿Lo marcado como terminado está en el código? Revisa las incidencias terminadas de una versión o un sprint (hasta 50) contra el código de sus commits y pull requests. Las que no tienen código vinculado se marcan sin gastar IA.</p>
      <SelectField label="Versión o sprint" value={target} onChange={(e) => { setTarget(e.target.value); setEstimate(null) }}>
        {data.versions.length === 0 && data.sprints.length === 0 && <option value="">El proyecto no tiene versiones ni sprints</option>}
        {data.versions.length > 0 && <optgroup label="Versiones">{data.versions.map((v) => <option key={v.id} value={`v:${v.id}`}>{v.name}{v.status === 'en_curso' ? ' (en curso)' : ''}</option>)}</optgroup>}
        {data.sprints.length > 0 && <optgroup label="Sprints">{data.sprints.map((s) => <option key={s.id} value={`s:${s.id}`}>{s.name}</option>)}</optgroup>}
      </SelectField>
      {estimate && (
        <EstimateBox e={estimate} what={`${estimate.issues} terminadas: ${estimate.with_code} con código, ${estimate.without_code} sin código vinculado.`} />
      )}
      {error && <Notice>{error}</Notice>}
      {!data.can.progress && <p className="muted vf-help">La corren el líder, QA, Seguridad o quien aprueba entregas.</p>}
      <div className="vf-actions">
        {!estimate ? <Button disabled={disabled} onClick={() => void calc()}>Calcular costo</Button>
          : <><Button onClick={() => setEstimate(null)}>Cancelar</Button><Button variant="primary" disabled={disabled || estimate.issues === 0} onClick={() => void start()}>Correr verificación</Button></>}
      </div>
    </Card>
  )
}

function FullCard({ data, onStarted }: { data: Data; onStarted: (message: string, id: number) => Promise<void> }) {
  const { project } = useProject()
  const [asset, setAsset] = useState(data.assets[0] ? String(data.assets[0].id) : '')
  const [folders, setFolders] = useState<string[]>([])
  const [cross, setCross] = useState(false)
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const disabled = !data.can.full || !data.ai.ready || !asset || busy
  const withCross = cross && !!data.ai.second?.ready

  async function calc(chosen = folders) {
    setBusy(true); setError(null)
    try { setEstimate((await api.post<{ data: Estimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'completa', scope: { asset_id: Number(asset), folders: chosen, cross: withCross } })).data.data) } catch (e) { setError(readError(e).message); setEstimate(null) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'completa', scope: { asset_id: Number(asset), folders, cross: withCross }, confirm: true })).data
      setEstimate(null); setFolders([])
      await onStarted(r.message, r.data.id)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  function toggle(folder: string) {
    const next = folders.includes(folder) ? folders.filter((f) => f !== folder) : [...folders, folder]
    setFolders(next)
    void calc(next)
  }

  return (
    <Card title="Revisión completa">
      <p className="muted vf-help">Revisa todo el código por partes contra los requisitos del proyecto y las reglas de seguridad. La hace un runner de código; la clave de IA no sale de GestivaPro y el código no se guarda. Máximo 40 partes.</p>
      <SelectField label="Repositorio o ZIP" value={asset} onChange={(e) => { setAsset(e.target.value); setEstimate(null); setFolders([]) }}>
        {data.assets.length === 0 && <option value="">Registra el repositorio o un ZIP en Seguridad › Activos</option>}
        {data.assets.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.kind === 'repo' ? 'repositorio' : 'ZIP'})</option>)}
      </SelectField>
      <CrossCheck second={data.ai.second} checked={cross} onChange={(v) => { setCross(v); setEstimate(null); setFolders([]) }} />
      {estimate && (
        <>
          <EstimateBox e={estimate} what={`${n(estimate.files ?? 0)} archivos de código en ${estimate.parts} partes${folders.length ? ` (carpetas: ${folders.join(', ')})` : ''}${estimate.cross ? ', con segundo revisor' : ''}.`} />
          {(estimate.too_big || folders.length > 0) && estimate.folders && (
            <fieldset className="vf-folders">
              <legend>{estimate.too_big ? `Son más de 40 partes: elige solo algunas carpetas.` : 'Carpetas elegidas'}</legend>
              {estimate.folders.map((f) => (
                <label key={f.folder}><input type="checkbox" checked={folders.includes(f.folder)} onChange={() => toggle(f.folder)} /> {f.folder} <span className="muted">({f.parts} {f.parts === 1 ? 'parte' : 'partes'})</span></label>
              ))}
            </fieldset>
          )}
        </>
      )}
      {error && <Notice>{error}</Notice>}
      {!data.can.full && <p className="muted vf-help">La pide solo quien lidera el proyecto, porque es la que más cuesta.</p>}
      <div className="vf-actions">
        {!estimate ? <Button disabled={disabled} onClick={() => void calc()}>Calcular costo</Button>
          : <><Button onClick={() => { setEstimate(null); setFolders([]) }}>Cancelar</Button><Button variant="primary" disabled={disabled || estimate.too_big || estimate.parts === 0} onClick={() => void start()}>Correr revisión</Button></>}
      </div>
    </Card>
  )
}

/** S38 · Revisar hallazgos: la IA opina si cada hallazgo abierto es real, con el código donde aparece. */
function FindingsCard({ data, onStarted }: { data: Data; onStarted: (message: string, id: number) => Promise<void> }) {
  const { project } = useProject()
  const [severities, setSeverities] = useState<Severity[]>(['critica', 'alta'])
  const [cross, setCross] = useState(false)
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const disabled = !data.can.findings || !data.ai.ready || severities.length === 0 || busy
  const scope = { severities, cross: cross && !!data.ai.second?.ready }
  const open = data.open_findings ?? {}

  async function calc() {
    setBusy(true); setError(null); setEstimate(null)
    try { setEstimate((await api.post<{ data: Estimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'hallazgos', scope })).data.data) } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'hallazgos', scope, confirm: true })).data
      setEstimate(null)
      await onStarted(r.message, r.data.id)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  function toggle(s: Severity) {
    setSeverities(severities.includes(s) ? severities.filter((x) => x !== s) : [...severities, s])
    setEstimate(null)
  }

  return (
    <Card title="Revisar hallazgos">
      <p className="muted vf-help">¿Los hallazgos abiertos de los escaneos son reales? La IA lee el código donde aparece cada uno y dice si es real, un falso positivo o si no está segura, y cómo corregirlo. El hallazgo no cambia: lo decide una persona en Hallazgos.</p>
      <fieldset className="vf-folders">
        <legend>Prioridades a revisar</legend>
        {SEVERITIES.map(([k, label]) => (
          <label key={k}><input type="checkbox" checked={severities.includes(k)} onChange={() => toggle(k)} /> {label} <span className="muted">({open[k] ?? 0} {(open[k] ?? 0) === 1 ? 'abierto' : 'abiertos'})</span></label>
        ))}
      </fieldset>
      <CrossCheck second={data.ai.second} checked={cross} onChange={(v) => { setCross(v); setEstimate(null) }} />
      {estimate && (
        <EstimateBox e={estimate} what={`${n(estimate.findings ?? 0)} hallazgos abiertos en ${estimate.parts} ${estimate.parts === 1 ? 'grupo' : 'grupos'}${estimate.cross ? ', con segundo revisor' : ''}.`} />
      )}
      {error && <Notice>{error}</Notice>}
      <div className="vf-actions">
        {!estimate ? <Button disabled={disabled} onClick={() => void calc()}>Calcular costo</Button>
          : <><Button onClick={() => setEstimate(null)}>Cancelar</Button><Button variant="primary" disabled={disabled || !estimate.findings} onClick={() => void start()}>Correr revisión</Button></>}
      </div>
    </Card>
  )
}

function RunDetail({ id, can, onChanged }: { id: number; can: Data['can']; onChanged: (m: string) => void }) {
  const { project } = useProject()
  const page = useApi<Detail>(`/proyectos/${project.key}/verificacion-ia/${id}`)
  const [deciding, setDeciding] = useState<{ finding: Finding; action: 'confirmar' | 'descartar'; kind: Kind } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const d = page.data
  const reload = page.reload
  const live = d && (d.status === 'en_cola' || d.status === 'corriendo')

  useEffect(() => {
    if (!live) return
    const t = setInterval(() => void reload(), 6000)
    return () => clearInterval(t)
  }, [live, reload])

  async function act(url: string, body: object = {}) {
    setError(null)
    try { const r = await api.post<{ message: string }>(url, body); onChanged(r.data.message); await page.reload() } catch (e) { setError(readError(e).message) }
  }

  if (!d) return <Card title="Resultado"><LoadState loading={!page.error} error={page.error} onRetry={() => void page.reload()} /></Card>
  // En la revisión de hallazgos decide quien clasifica hallazgos; en la completa, quien la puede pedir.
  const canManage = d.kind === 'avance' ? can.progress : d.kind === 'hallazgos' ? !!can.triage : can.full
  const counts = Object.entries(d.summary.verdicts ?? {})
  const opinions = Object.entries(d.summary.opinions ?? {}).filter(([, c]) => c) as [Opinion, number][]
  const consensus = Object.entries(d.summary.consensus ?? {}).filter(([, c]) => c) as [Consensus, number][]
  const second = d.summary.second ? who(d.summary.second) : ''
  const observation = (f: Finding) => (
    <Observation key={f.id} f={f} kind={d.kind} canManage={canManage} onDecide={(action) => setDeciding({ finding: f, action, kind: d.kind })} onAct={(url) => void act(url)} />
  )
  return (
    <Card title={`Resultado · ${KIND[d.kind] ?? d.kind} del ${when(d.created_at)}`}>
      <div className="vf-summary">
        <Chip tone={STATUS[d.status]?.[1] ?? 'gris'}>{STATUS[d.status]?.[0] ?? d.status}</Chip>
        {counts.map(([v, c]) => <Chip key={v} tone={VERDICT[v]?.[1] ?? 'gris'}>{c} · {VERDICT[v]?.[0] ?? v}</Chip>)}
        {opinions.map(([k, c]) => <Chip key={k} tone={OPINION[k]?.[1] ?? 'gris'}>{c} · {OPINION[k]?.[0] ?? k}</Chip>)}
        {consensus.map(([k, c]) => <Chip key={k} tone={CONSENSUS[k]?.[1] ?? 'gris'}>{c} · {CONSENSUS[k]?.[0] ?? k}</Chip>)}
        {d.kind !== 'hallazgos' && d.findings.length > 0 && <Chip tone="alta">{d.findings.length} observaciones</Chip>}
        <span className="muted">{d.summary.provider ? `IA: ${d.summary.provider} ${d.summary.model ?? ''}` : ''}{second ? ` · segundo revisor: ${second}` : ''}{d.commit ? ` · commit ${d.commit}` : ''} · {n(d.tokens_used)} tokens</span>
        {live && canManage && <Button small onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/${d.id}/detener`)}>Detener</Button>}
      </div>
      {d.kind === 'hallazgos' ? (
        <p className="muted vf-note">Las opiniones son lo que dice la IA: revísalas antes de decidir. El hallazgo no cambia; su estado lo decide una persona en <Link to={`/proyectos/${project.key}/seguridad/hallazgos`}>Hallazgos</Link>. Un código preparado para engañarla podría hacer que un problema real parezca un falso positivo.</p>
      ) : (
        <p className="muted vf-note">Los veredictos y las observaciones son lo que dice la IA: revísalos antes de decidir. Un código preparado para engañarla podría hacer que algo parezca cumplido.</p>
      )}
      {d.error && <Notice>{d.error}</Notice>}
      {d.summary.part_errors.length > 0 && <Notice tone="info">{d.summary.part_errors.join(' · ')}</Notice>}
      {error && <Notice>{error}</Notice>}
      {live && d.kind !== 'avance' && d.job && (
        <details className="vf-log"><summary>Registro del runner (trabajo {d.job.id}, {d.job.status})</summary><pre>{d.job.log.join('\n')}</pre></details>
      )}

      {d.kind === 'avance' ? (
        <div className="vf-items">
          {d.items.map((i) => (
            <article key={i.id} className="vf-item">
              <header>
                <span>{i.issue ? <Link to={`/proyectos/${project.key}/incidencias/${i.issue.number}`}>{i.issue.key} · {i.issue.title}</Link> : 'Incidencia borrada'}</span>
                <Chip tone={VERDICT[i.verdict]?.[1] ?? 'gris'}>{VERDICT[i.verdict]?.[0] ?? i.verdict}</Chip>
              </header>
              {i.criteria.length > 0 && (
                <ul className="vf-criteria">
                  {i.criteria.map((c, k) => (
                    <li key={c.id ?? k} className={c.met ? 'ok' : 'no'}>
                      <span aria-hidden="true">{c.met ? '✓' : '✗'}</span>
                      <div><b>{c.text}</b><span className="muted">{c.evidence}{c.file ? ` (${c.file}${c.line ? `:${c.line}` : ''})` : ''}</span></div>
                    </li>
                  ))}
                </ul>
              )}
              {i.note && <p className="muted vf-note">{i.note}</p>}
              <footer>
                {i.review !== 'pendiente' ? <Chip tone={i.review === 'reabierta' ? 'media' : 'ok'}>{i.review === 'reabierta' ? 'Reabierta' : 'Revisada'}</Chip>
                  : canManage && !['pendiente'].includes(i.verdict) && i.issue && (
                    <>
                      <Button small onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/items/${i.id}/revision`, { action: 'revisado' })}>Revisado, está bien</Button>
                      {i.issue.done && i.verdict !== 'cumple' && <Button small variant="primary" onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/items/${i.id}/revision`, { action: 'reabrir' })}>Reabrir</Button>}
                    </>
                  )}
              </footer>
            </article>
          ))}
        </div>
      ) : d.kind === 'hallazgos' ? (
        <>
          <h3 className="vf-sub">Hallazgos revisados</h3>
          {d.findings.length === 0 ? <p className="muted">{live ? 'Se completa a medida que se revisan los grupos.' : 'No hubo hallazgos para revisar.'}</p> : <div className="vf-items">{d.findings.map(observation)}</div>}
        </>
      ) : (
        <>
          <h3 className="vf-sub">Requisitos</h3>
          {d.items.length === 0 ? <p className="muted">{live ? 'Se completa a medida que se revisan las partes.' : 'El proyecto no tiene incidencias de tipo «requisito».'}</p> : (
            <ul className="vf-reqs">
              {d.items.map((i) => (
                <li key={i.id}>
                  <span>{i.issue ? <Link to={`/proyectos/${project.key}/incidencias/${i.issue.number}`}>{i.issue.key} · {i.issue.title}</Link> : 'Requisito borrado'}</span>
                  <Chip tone={VERDICT[i.verdict]?.[1] ?? 'gris'}>{VERDICT[i.verdict]?.[0] ?? i.verdict}</Chip>
                  {i.criteria[0] && <span className="muted vf-req-ev">{i.criteria[i.criteria.length - 1].evidence}{i.criteria[i.criteria.length - 1].file ? ` (${i.criteria[i.criteria.length - 1].file})` : ''}</span>}
                </li>
              ))}
            </ul>
          )}
          <h3 className="vf-sub">Observaciones de calidad y seguridad</h3>
          {d.findings.length === 0 ? <p className="muted">{live ? 'Todavía no hay observaciones.' : 'La IA no encontró observaciones.'}</p> : d.findings.map(observation)}
        </>
      )}
      {deciding && <DecideModal deciding={deciding} onClose={() => setDeciding(null)} onDone={async (m) => { setDeciding(null); onChanged(m); await page.reload() }} />}
    </Card>
  )
}

/** Una observación de la revisión completa o un hallazgo revisado (S38), con la segunda opinión si la hay. */
function Observation({ f, kind, canManage, onDecide, onAct }: { f: Finding; kind: Kind; canManage: boolean; onDecide: (action: 'confirmar' | 'descartar') => void; onAct: (url: string) => void }) {
  const { project } = useProject()
  const findingId = f.finding?.id ?? f.finding_id ?? null
  const base = `/proyectos/${project.key}/verificacion-ia/observaciones/${f.id}`
  const severity = f.finding?.severity ?? f.severity
  const so = f.second_opinion
  return (
    <article className="vf-item">
      <header>
        {kind === 'hallazgos' ? (
          <span>
            <Chip tone={SEVERITY[severity] ?? 'gris'}>{SEV_LABEL[severity] ?? severity}</Chip>{' '}
            {findingId ? <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${findingId}`}>{f.finding?.title ?? `Hallazgo #${findingId}`}</Link> : f.finding?.title ?? 'Hallazgo borrado'}
            {f.file ? <span className="muted"> · {f.file}{f.line ? `:${f.line}` : ''}</span> : null}
            {f.finding && <span className="muted"> · en Hallazgos: {FINDING_STATUS[f.finding.status] ?? f.finding.status}</span>}
          </span>
        ) : (
          <span><Chip tone={SEVERITY[f.severity] ?? 'gris'}>{SEV_LABEL[f.severity] ?? f.severity}</Chip> {f.requirement ?? (f.kind === 'sospecha' ? 'Sospecha' : 'Mejora')}{f.file ? <span className="muted"> · {f.file}{f.line ? `:${f.line}` : ''}</span> : null}</span>
        )}
        <span className="vf-tags">
          {f.ai_verdict && <Chip tone={OPINION[f.ai_verdict]?.[1] ?? 'gris'}>La IA dice: {OPINION[f.ai_verdict]?.[0] ?? f.ai_verdict}</Chip>}
          {f.consensus && <Chip tone={CONSENSUS[f.consensus]?.[1] ?? 'gris'}>{CONSENSUS[f.consensus]?.[0] ?? f.consensus}</Chip>}
          <span className="muted">certeza {f.certainty}</span>
        </span>
      </header>
      <p>{kind === 'hallazgos' && <b>Explicación: </b>}{f.evidence}</p>
      {f.reproduction && <p className="muted"><b>{kind === 'hallazgos' ? 'Cómo corregirlo:' : 'Cómo comprobarlo:'}</b> {f.reproduction}</p>}
      {f.suggested_test && <p className="muted"><b>Prueba sugerida:</b> {f.suggested_test}</p>}
      {so && (
        <div className="vf-second">
          <span><b>Segundo revisor{who(so) ? ` (${who(so)})` : ''}:</b> <Chip tone={SECOND[so.verdict]?.[1] ?? 'gris'}>{SECOND[so.verdict]?.[0] ?? so.verdict}</Chip></span>
          {so.evidence && <p className="muted">{so.evidence}</p>}
        </div>
      )}
      <footer>
        {f.status !== 'por_verificar' ? <Chip tone={f.status === 'confirmada' ? 'alta' : 'gris'}>{f.status === 'confirmada' ? 'Confirmada' : 'Descartada'}{f.decision_note ? `: ${f.decision_note}` : ''}</Chip>
          : canManage && <><Button small onClick={() => onDecide('confirmar')}>Confirmar</Button><Button small onClick={() => onDecide('descartar')}>Descartar</Button></>}
        {canManage && !f.issue_id && <Button small onClick={() => onAct(`${base}/incidencia`)}>Crear incidencia</Button>}
        {f.issue_id && <Chip tone="lila">Con incidencia</Chip>}
        {canManage && !f.case_id && <Button small onClick={() => onAct(`${base}/caso`)}>Crear caso de prueba</Button>}
      </footer>
    </article>
  )
}

function DecideModal({ deciding, onClose, onDone }: { deciding: { finding: Finding; action: 'confirmar' | 'descartar'; kind: Kind }; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  const confirm = deciding.action === 'confirmar'
  return (
    <Modal title={confirm ? 'Confirmar observación' : 'Descartar observación'} open onClose={onClose} footer={<>
      <Button onClick={onClose}>Cancelar</Button>
      <Button variant="primary" disabled={note.trim().length < 5} onClick={async () => { try { const r = await api.post<{ message: string }>(`/proyectos/${project.key}/verificacion-ia/observaciones/${deciding.finding.id}/decision`, { action: deciding.action, note }); await onDone(r.data.message) } catch (e) { setError(readError(e).message) } }}>{confirm ? 'Confirmar' : 'Descartar'}</Button>
    </>}>
      <p className="muted">{deciding.finding.finding?.title ? <><b>{deciding.finding.finding.title}.</b> </> : null}{deciding.finding.evidence}</p>
      {deciding.kind === 'hallazgos' && <Notice tone="info">Queda tu decisión sobre lo que dijo la IA. El hallazgo no cambia: su estado se decide en Hallazgos.</Notice>}
      <TextField label={confirm ? 'Nota (qué se va a hacer)' : 'Motivo'} value={note} onChange={(e) => setNote(e.target.value)} hint="Mínimo 5 caracteres. Queda en la bitácora." />
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
