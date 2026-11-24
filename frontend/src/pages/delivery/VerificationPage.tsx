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

type Run = {
  id: number; kind: 'avance' | 'completa'; status: string; estimate_tokens: number; estimate_usd: number | null; parts_total: number; parts_done: number
  tokens_used: number; commit: string | null; error: string | null; by: string | null; created_at: string | null; finished_at: string | null
  summary: { verdicts: Record<string, number>; findings: Record<string, number>; part_errors: string[]; provider: string | null; model: string | null }
}
type Criterion = { id?: number; text?: string; met?: boolean; status?: string; evidence: string; file: string | null; line?: number | null }
type Item = { id: number; verdict: string; criteria: Criterion[]; note: string | null; review: string; issue: { number: number; key: string; title: string; status: string | null; done: boolean } | null }
type Finding = { id: number; part: number; kind: string; severity: string; certainty: string; requirement: string | null; file: string | null; line: number | null; evidence: string; reproduction: string | null; suggested_test: string | null; status: string; decision_note: string | null; issue_id: number | null; case_id: number | null }
type Detail = Run & { items: Item[]; findings: Finding[]; job: { id: number; status: string; error: string | null; log: string[] } | null }
type Data = {
  runs: Run[]
  versions: { id: number; name: string; status: string }[]
  sprints: { id: number; name: string; status: string }[]
  assets: { id: number; name: string; kind: string }[]
  ai: { ready: boolean; provider: string | null; model: string | null }
  can: { progress: boolean; full: boolean }
}
type Estimate = { tokens: number; usd: number | null; month_used: number; month_cap: number; parts: number; issues?: number; with_code?: number; without_code?: number; files?: number; too_big?: boolean; folders?: { folder: string; parts: number }[] }

const VERDICT: Record<string, [string, ChipTone]> = {
  cumple: ['Cumple', 'ok'], parcial: ['Cumple en parte', 'media'], no_visto: ['No se ve en el código', 'crit'], sin_codigo: ['Sin código vinculado', 'gris'],
  error: ['No se pudo revisar', 'crit'], pendiente: ['Revisando…', 'gris'], cubierto: ['Cubierto', 'ok'], no_encontrado: ['No encontrado', 'crit'],
}
const STATUS: Record<string, [string, ChipTone]> = { en_cola: ['En cola', 'gris'], corriendo: ['Revisando', 'lila'], terminado: ['Terminada', 'ok'], fallo: ['Falló', 'crit'], cancelado: ['Detenida', 'gris'] }
const SEVERITY: Record<string, ChipTone> = { critica: 'crit', alta: 'alta', media: 'media', baja: 'baja' }
const n = (v: number) => v.toLocaleString('es-PE')
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '')

/** S37 · Proyecto › Verificación IA: ¿lo terminado está en el código? (B) y revisión completa del repositorio (A). */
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
      <p className="muted vf-intro">La IA compara lo programado con el código. Solo observa: nada cambia el estado de una incidencia hasta que una persona lo decide. Antes de correr se muestra cuánto costará.</p>
      <LoadState loading={!d && !page.error} error={page.error} onRetry={() => void page.reload()} />
      {d && (
        <>
          {!d.ai.ready && (
            <Notice tone="info">La IA del supervisor no está activa o falta aceptar su política de datos. La activa el Administrador en <Link to="/configuracion/asistente-ia">Configuración › IA</Link>.</Notice>
          )}
          <div className="vf-grid">
            <ProgressCard data={d} onStarted={async (m, id) => { setToast(m); await page.reload(); setOpen(id) }} />
            <FullCard data={d} onStarted={async (m, id) => { setToast(m); await page.reload(); setOpen(id) }} />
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
                        <td>{r.kind === 'avance' ? 'Verificar avance' : 'Revisión completa'}</td>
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
          {open && <RunDetail id={open} canProgress={d.can.progress} canFull={d.can.full} onChanged={(m) => { setToast(m); void page.reload() }} />}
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
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const disabled = !data.can.full || !data.ai.ready || !asset || busy

  async function calc(chosen = folders) {
    setBusy(true); setError(null)
    try { setEstimate((await api.post<{ data: Estimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'completa', scope: { asset_id: Number(asset), folders: chosen } })).data.data) } catch (e) { setError(readError(e).message); setEstimate(null) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'completa', scope: { asset_id: Number(asset), folders }, confirm: true })).data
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
      {estimate && (
        <>
          <EstimateBox e={estimate} what={`${n(estimate.files ?? 0)} archivos de código en ${estimate.parts} partes${folders.length ? ` (carpetas: ${folders.join(', ')})` : ''}.`} />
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

function RunDetail({ id, canProgress, canFull, onChanged }: { id: number; canProgress: boolean; canFull: boolean; onChanged: (m: string) => void }) {
  const { project } = useProject()
  const page = useApi<Detail>(`/proyectos/${project.key}/verificacion-ia/${id}`)
  const [deciding, setDeciding] = useState<{ finding: Finding; action: 'confirmar' | 'descartar' } | null>(null)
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
  const canManage = d.kind === 'avance' ? canProgress : canFull
  const counts = Object.entries(d.summary.verdicts)
  return (
    <Card title={`Resultado · ${d.kind === 'avance' ? 'Verificar avance' : 'Revisión completa'} del ${when(d.created_at)}`}>
      <div className="vf-summary">
        <Chip tone={STATUS[d.status]?.[1] ?? 'gris'}>{STATUS[d.status]?.[0] ?? d.status}</Chip>
        {counts.map(([v, c]) => <Chip key={v} tone={VERDICT[v]?.[1] ?? 'gris'}>{c} · {VERDICT[v]?.[0] ?? v}</Chip>)}
        {d.findings.length > 0 && <Chip tone="alta">{d.findings.length} observaciones</Chip>}
        <span className="muted">{d.summary.provider ? `IA: ${d.summary.provider} ${d.summary.model ?? ''}` : ''}{d.commit ? ` · commit ${d.commit}` : ''} · {n(d.tokens_used)} tokens</span>
        {live && canManage && <Button small onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/${d.id}/detener`)}>Detener</Button>}
      </div>
      <p className="muted vf-note">Los veredictos y las observaciones son lo que dice la IA: revísalos antes de decidir. Un código preparado para engañarla podría hacer que algo parezca cumplido.</p>
      {d.error && <Notice>{d.error}</Notice>}
      {d.summary.part_errors.length > 0 && <Notice tone="info">{d.summary.part_errors.join(' · ')}</Notice>}
      {error && <Notice>{error}</Notice>}
      {live && d.kind === 'completa' && d.job && (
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
          {d.findings.length === 0 ? <p className="muted">{live ? 'Todavía no hay observaciones.' : 'La IA no encontró observaciones.'}</p> : d.findings.map((f) => (
            <article key={f.id} className="vf-item">
              <header>
                <span><Chip tone={SEVERITY[f.severity] ?? 'gris'}>{f.severity}</Chip> {f.requirement ?? (f.kind === 'sospecha' ? 'Sospecha' : 'Mejora')}{f.file ? <span className="muted"> · {f.file}{f.line ? `:${f.line}` : ''}</span> : null}</span>
                <span className="muted">certeza {f.certainty}</span>
              </header>
              <p>{f.evidence}</p>
              {f.reproduction && <p className="muted"><b>Cómo comprobarlo:</b> {f.reproduction}</p>}
              {f.suggested_test && <p className="muted"><b>Prueba sugerida:</b> {f.suggested_test}</p>}
              <footer>
                {f.status !== 'por_verificar' ? <Chip tone={f.status === 'confirmada' ? 'alta' : 'gris'}>{f.status === 'confirmada' ? 'Confirmada' : 'Descartada'}{f.decision_note ? `: ${f.decision_note}` : ''}</Chip>
                  : canFull && <><Button small onClick={() => setDeciding({ finding: f, action: 'confirmar' })}>Confirmar</Button><Button small onClick={() => setDeciding({ finding: f, action: 'descartar' })}>Descartar</Button></>}
                {canFull && !f.issue_id && <Button small onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/observaciones/${f.id}/incidencia`)}>Crear incidencia</Button>}
                {f.issue_id && <Chip tone="lila">Con incidencia</Chip>}
                {canFull && !f.case_id && <Button small onClick={() => void act(`/proyectos/${project.key}/verificacion-ia/observaciones/${f.id}/caso`)}>Crear caso de prueba</Button>}
              </footer>
            </article>
          ))}
        </>
      )}
      {deciding && <DecideModal deciding={deciding} onClose={() => setDeciding(null)} onDone={async (m) => { setDeciding(null); onChanged(m); await page.reload() }} />}
    </Card>
  )
}

function DecideModal({ deciding, onClose, onDone }: { deciding: { finding: Finding; action: 'confirmar' | 'descartar' }; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  const confirm = deciding.action === 'confirmar'
  return (
    <Modal title={confirm ? 'Confirmar observación' : 'Descartar observación'} open onClose={onClose} footer={<>
      <Button onClick={onClose}>Cancelar</Button>
      <Button variant="primary" disabled={note.trim().length < 5} onClick={async () => { try { const r = await api.post<{ message: string }>(`/proyectos/${project.key}/verificacion-ia/observaciones/${deciding.finding.id}/decision`, { action: deciding.action, note }); await onDone(r.data.message) } catch (e) { setError(readError(e).message) } }}>{confirm ? 'Confirmar' : 'Descartar'}</Button>
    </>}>
      <p className="muted">{deciding.finding.evidence}</p>
      <TextField label={confirm ? 'Nota (qué se va a hacer)' : 'Motivo'} value={note} onChange={(e) => setNote(e.target.value)} hint="Mínimo 5 caracteres. Queda en la bitácora." />
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
