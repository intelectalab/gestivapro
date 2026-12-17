import { useState } from 'react'
import { ProposeFixButton } from '../projects/AiFixesPage'
import { Link, useParams, useSearchParams } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type ChipTone, type Column } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from '../projects/ProjectRoute'

/**
 * S28 · Entregas (kit 1.8, ENT-01 y ENT-02): un expediente por cada pull request, con sus controles por nivel de
 * riesgo y la compuerta. Todo lo que se revisa y aprueba queda atado al commit vigente.
 */

export type DeliveryRow = {
  id: number; label: string; pr: number | null; title: string | null; source_branch: string | null; target_branch: string | null
  head: string | null; head_sha: string | null; tested_sha: string | null; authors: string[]; state: string; state_label: string
  gate: 'pass' | 'fail' | 'pending'; block_reason: string | null; merged_without_approval: boolean; merged_at: string | null; tasks_count: number | null; updated_at: string | null
}
type Control = { control: string; label: string; automatic: boolean; required: boolean; result: string; detail: string | null; reason: string | null; decided_by: string | null; at: string | null; evidence: Record<string, unknown> | null }
type Detail = DeliveryRow & {
  asset: { id: number; name: string; ref: string; branch: string | null } | null
  controls: Control[]
  commits: { head_sha: string; tested_sha: string | null; source: string; at: string | null; current: boolean }[]
  tasks: { key: string; number: number; title: string; linked_by: string }[]
  scans: { id: number; commit: string | null; status: string; at: string | null }[]
  policy: { gate_enabled: boolean; risk_level: string }
  approvals: { decision: string; by: string | null; commit: string; reason: string | null; hash: string | null; revoked: string | null; at: string | null }[]
  exceptions: { id: number; control: string; reason: string; owner: string | null; risk: string; expires_on: string; status: string }[]
  manual_cases: { id: number; title: string; status: string; steps: string | null; expected: string | null; last: null | { result: string; note: string | null; evidence: boolean } }[]
  people: { id: number; name: string | null }[]
  design_review: null | { id: number; threats: string; data: string; permissions: string; migration: string; rollback: string; status: 'pendiente' | 'aprobada' | 'rechazada'; decision_note: string | null; by: string | null; decided_by: string | null; mine: boolean }
  contract: null | { breaking: number; changes: { id: string; text: string; level: number; operation: string; path: string }[] }
  can: { policy: boolean; security: boolean; link: boolean; approve?: boolean; exception?: boolean; test?: boolean; supervisor?: boolean }
}

const LEVEL: Record<string, string> = { bajo: 'Bajo', medio: 'Medio', alto: 'Alto', critico: 'Crítico' }
export const GATE: Record<string, [string, ChipTone]> = { pass: ['Compuerta abierta', 'ok'], fail: ['Compuerta cerrada · falla', 'crit'], pending: ['Compuerta pendiente', 'media'] }
const RESULT: Record<string, [string, ChipTone]> = {
  pass: ['Pasa', 'ok'], fail: ['Falla', 'crit'], pending: ['Pendiente', 'media'], cancelled: ['Cancelado', 'gris'], skipped: ['Omitido', 'gris'], na: ['No aplica', 'gris'], exception: ['Excepción', 'lila'],
}
export function stateTone(state: string): ChipTone {
  return ({ correccion: 'crit', rechazado: 'crit', bloqueado: 'gris', aprobado: 'ok', fusionado: 'ok', liberado: 'ok', aprobacion: 'lila', qa: 'lila', seguridad: 'lila' } as Record<string, ChipTone>)[state] ?? 'media'
}

/** Proyecto › Entregas: los expedientes del proyecto y la política (compuerta y nivel de riesgo). */
export function ProjectDeliveriesPage() {
  const { project } = useProject()
  const list = useApi<{ deliveries: DeliveryRow[]; policy: { gate_enabled: boolean; risk_level: string }; states: Record<string, string>; can: { policy: boolean } }>(`/proyectos/${project.key}/entregas`)
  // S47 (IAJ-01): el aviso «una IA no registrada firma los commits» llega con ?ia=proveedor y abre la política.
  const [params] = useSearchParams()
  const suggested = params.get('ia')
  const [policyOpen, setPolicyOpen] = useState(!!suggested)
  const [toast, setToast] = useState<string | null>(null)

  const cols: Column<DeliveryRow>[] = [
    { key: 'e', title: 'Expediente', render: (d) => <><Link to={`/proyectos/${project.key}/entregas/${d.id}`}><b>{d.label}</b></Link>{d.title && <div style={{ fontSize: 13 }}>{d.title}</div>}<div className="muted" style={{ fontSize: 12 }}>{[d.source_branch && d.target_branch ? `${d.source_branch} → ${d.target_branch}` : d.source_branch, d.head && `commit ${d.head}`].filter(Boolean).join(' · ')}</div></> },
    { key: 's', title: 'Estado', render: (d) => <><Chip tone={stateTone(d.state)}>{d.state_label}</Chip>{d.merged_without_approval && <div><Chip tone="crit">Fusionado sin aprobación</Chip></div>}</> },
    { key: 'g', title: 'Compuerta', render: (d) => <Chip tone={GATE[d.gate][1]}>{GATE[d.gate][0]}</Chip> },
    { key: 't', title: 'Incidencias', render: (d) => d.tasks_count ?? 0 },
    { key: 'u', title: 'Último cambio', render: (d) => when(d.updated_at) },
  ]

  return (
    <ProjectShell title="Entregas">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Cada pull request tiene su expediente: escaneos, pruebas, revisión y aprobación del commit vigente. Se abre solo cuando llega el primer resultado del CI o al sincronizar el PR desde GitHub.
      </p>
      {list.data && (
        <Card title="Política de entregas">
          <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap', fontSize: 14 }}>
            <Chip tone={list.data.policy.gate_enabled ? 'ok' : 'gris'}>{list.data.policy.gate_enabled ? 'Compuerta encendida' : 'Compuerta apagada'}</Chip>
            <span>Nivel de riesgo: <b>{LEVEL[list.data.policy.risk_level]}</b></span>
            <Button small onClick={() => setPolicyOpen(true)}>{list.data.can.policy ? 'Cambiar' : 'Ver controles'}</Button>
          </div>
          <span className="muted" style={{ fontSize: 13 }}>{list.data.policy.gate_enabled ? 'Un control obligatorio sin datos, pendiente o que falla bloquea la entrega.' : 'Con la compuerta apagada los expedientes se registran igual, pero no bloquean.'}</span>
        </Card>
      )}
      <Card title="Expedientes">
        <Table columns={cols} rows={list.data?.deliveries ?? []} rowKey={(d) => d.id} empty="Todavía no hay expedientes: llegan con el CI de los pull requests (Seguridad › Conectar CI)." state={list} />
      </Card>
      {policyOpen && <PolicyModal canEdit={!!list.data?.can.policy} suggested={suggested} onClose={() => setPolicyOpen(false)} onDone={(m) => { setPolicyOpen(false); setToast(m); void list.reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

type Policy = { gate_enabled: boolean; risk_level: string; generator_providers: string[] }

function PolicyModal({ canEdit, suggested, onClose, onDone }: { canEdit: boolean; suggested?: string | null; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const { data } = useApi<{ gate_enabled: boolean; risk_level: string; generator_providers: string[]; generator_note: string | null; providers: { key: string; label: string }[]; sensitive_paths: { id: number; path_glob: string; reason: string }[]; levels: Record<string, string>; controls: { control: string; label: string; automatic: boolean; levels: string[] }[] }>(`/proyectos/${project.key}/entregas/politica`)
  const [paths, setPaths] = useState<{ path_glob: string; reason: string }[] | null>(null)
  const curPaths = paths ?? data?.sensitive_paths.map((p) => ({ path_glob: p.path_glob, reason: p.reason })) ?? []
  const [v, setV] = useState<Policy | null>(null)
  const form = useSubmit()
  const cur = v ?? (data ? { gate_enabled: data.gate_enabled, risk_level: data.risk_level, generator_providers: data.generator_providers } : null)
  const suggestedLabel = suggested ? data?.providers.find((p) => p.key === suggested)?.label : undefined
  const toggleAi = (key: string, on: boolean) => cur && setV({ ...cur, generator_providers: on ? [...cur.generator_providers, key] : cur.generator_providers.filter((k) => k !== key) })

  return (
    <Modal title="Política de entregas" open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button>{canEdit && cur && <Button variant="primary" disabled={form.busy} onClick={() => void form.run(async () => { const m = (await api.put<{ message: string }>(`/proyectos/${project.key}/entregas/politica`, cur)).data.message; if (paths) await api.put(`/proyectos/${project.key}/entregas/rutas-sensibles`, { paths: paths.filter((p) => p.path_glob.trim()) }); onDone(m); return m })}>Guardar</Button>}</>}>
      {!data || !cur ? <LoadState loading /> : (
        <>
          <label style={{ display: 'flex', gap: 8, alignItems: 'flex-start', fontSize: 14 }}>
            <input type="checkbox" disabled={!canEdit} checked={cur.gate_enabled} onChange={(e) => setV({ ...cur, gate_enabled: e.target.checked })} />
            <span>Encender la compuerta de entrega<span className="muted" style={{ display: 'block', fontSize: 13 }}>Viene apagada. Encendida, un control obligatorio sin datos o que falla bloquea el expediente. El CI puede consultarla con el paso «Compuerta GestivaPro».</span></span>
          </label>
          <SelectField label="Nivel de riesgo del proyecto" disabled={!canEdit} value={cur.risk_level} onChange={(e) => setV({ ...cur, risk_level: e.target.value })}>
            {Object.entries(data.levels).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
          </SelectField>
          <fieldset className="ai-generators" style={{ border: 0, padding: 0, margin: 0, display: 'grid', gap: 6 }}>
            <legend style={{ fontWeight: 600, fontSize: 14, marginBottom: 4 }}>Con qué IA programa el equipo</legend>
            <span className="muted" style={{ fontSize: 12.5 }}>Esas IA nunca revisan el código de este proyecto: ni el supervisor de pull requests ni los análisis con IA. Si no queda ninguna independiente, el resultado dice «Revisión no independiente».</span>
            {data.generator_note && <Notice tone="info">Antes estaba escrito «{data.generator_note}» y no se reconoció ningún proveedor: marca a mano los que correspondan.</Notice>}
            {suggestedLabel && !cur.generator_providers.includes(suggested!) && (
              <Notice tone="info">
                Los commits de este proyecto los firma {suggestedLabel} como coautora, pero no está marcada.{' '}
                {canEdit && <Button small onClick={() => toggleAi(suggested!, true)}>Agregar {suggestedLabel}</Button>}
              </Notice>
            )}
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(190px, 1fr))', gap: 4 }}>
              {data.providers.map((p) => (
                <label key={p.key} style={{ display: 'flex', gap: 6, alignItems: 'center', fontSize: 13.5 }}>
                  <input type="checkbox" disabled={!canEdit} checked={cur.generator_providers.includes(p.key)} onChange={(e) => toggleAi(p.key, e.target.checked)} /> {p.label}
                </label>
              ))}
            </div>
          </fieldset>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th scope="col">Control</th>{Object.entries(data.levels).map(([k, l]) => <th key={k} scope="col">{l}</th>)}</tr></thead>
              <tbody>
                {data.controls.map((c) => (
                  <tr key={c.control}><td>{c.label}<div className="muted" style={{ fontSize: 12 }}>{c.automatic ? 'Automático' : 'Paso manual'}</div></td>{Object.keys(data.levels).map((l) => <td key={l} aria-label={c.levels.includes(l) ? 'Obligatorio' : 'No obligatorio'}>{c.levels.includes(l) ? '✔' : '—'}</td>)}</tr>
                ))}
              </tbody>
            </table>
          </div>
          <span className="muted" style={{ fontSize: 12.5 }}>Los controles por nivel se cambian para toda la organización en Configuración › Seguridad y entrega.</span>
          <div style={{ display: 'grid', gap: 6 }}>
            <b style={{ fontSize: 14 }}>Rutas sensibles</b>
            <span className="muted" style={{ fontSize: 12.5 }}>Si un PR toca una de estas rutas, necesita una revisión de diseño aprobada (amenazas, datos, permisos, migración y vuelta atrás). «**» es cualquier carpeta; «*», cualquier nombre. Por ejemplo app/Http/Controllers/Auth/** o database/migrations/*.</span>
            {curPaths.map((p, i) => (
              <div key={i} style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                <input className="in" style={{ flex: '1 1 220px' }} aria-label="Ruta" disabled={!canEdit} value={p.path_glob} onChange={(e) => setPaths(curPaths.map((x, k) => (k === i ? { ...x, path_glob: e.target.value } : x)))} />
                <input className="in" style={{ flex: '1 1 180px' }} aria-label="Motivo" placeholder="Motivo" disabled={!canEdit} value={p.reason} onChange={(e) => setPaths(curPaths.map((x, k) => (k === i ? { ...x, reason: e.target.value } : x)))} />
                {canEdit && <Button small aria-label="Quitar ruta" onClick={() => setPaths(curPaths.filter((_, k) => k !== i))}>✕</Button>}
              </div>
            ))}
            {canEdit && <div><Button small onClick={() => setPaths([...curPaths, { path_glob: '', reason: '' }])}>Agregar ruta sensible</Button></div>}
          </div>
          <Notice>{form.error?.message ?? null}</Notice>
        </>
      )}
    </Modal>
  )
}

/** Proyecto › Entregas › Expediente: controles del commit vigente, commits, incidencias y escaneos. */
export function DeliveryRecordPage() {
  const { project } = useProject()
  const { id = '' } = useParams()
  const page = useApi<Detail>(`/proyectos/${project.key}/entregas/${id}`)
  const d = page.data
  const [toast, setToast] = useState<string | null>(null)
  const [decide, setDecide] = useState<null | { control: Control; result: 'pass' | 'fail' | 'na' }>(null)
  const [linking, setLinking] = useState(false)
  const [busy, setBusy] = useState(false)
  const [approving, setApproving] = useState<null | 'aprobado' | 'rechazado'>(null)
  const [excepting, setExcepting] = useState<string | null>(null)
  const [running, setRunning] = useState<Detail['manual_cases'][number] | null>(null)

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    setBusy(true)
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    } finally {
      setBusy(false)
      await page.reload()
    }
  }

  if (!d) return <ProjectShell title="Expediente"><LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /></ProjectShell>
  const final = ['fusionado', 'liberado'].includes(d.state)

  const cols: Column<Control>[] = [
    { key: 'c', title: 'Control', render: (c) => <><b>{c.label}</b><div className="muted" style={{ fontSize: 12 }}>{c.required ? 'Obligatorio' : 'No obligatorio en este nivel'} · {c.automatic ? 'automático' : 'manual'}</div></> },
    { key: 'r', title: 'Resultado', render: (c) => <Chip tone={RESULT[c.result]?.[1] ?? 'gris'}>{RESULT[c.result]?.[0] ?? c.result}</Chip> },
    { key: 'd', title: 'Detalle', render: (c) => <span style={{ fontSize: 13 }}>{c.detail}{c.reason && <div className="muted">Motivo: {c.reason}</div>}{c.decided_by && <div className="muted">{c.decided_by} · {when(c.at)}</div>}</span> },
    {
      key: 'x', title: '', render: (c) => !final && (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          {c.control === 'validacion_seguridad' && d.can.security && <><Button small onClick={() => setDecide({ control: c, result: 'pass' })}>Aprobar</Button><Button small onClick={() => setDecide({ control: c, result: 'fail' })}>Rechazar</Button></>}
          {d.can.policy && c.required && !['pass', 'na', 'exception'].includes(c.result) && <Button small onClick={() => setDecide({ control: c, result: 'na' })}>No aplica</Button>}
          {d.can.exception && c.required && ['fail', 'pending'].includes(c.result) && c.control !== 'escaneo_secretos' && c.control !== 'aprobacion' && <Button small onClick={() => setExcepting(c.control)}>Excepción</Button>}
        </div>
      ),
    },
  ]

  return (
    <ProjectShell title={`Expediente · ${d.label}`} actions={<Link className="btn" to={`/proyectos/${project.key}/entregas`}>← Entregas</Link>}>
      <Card title={d.title ?? d.label}>
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }}>
          <Chip tone={stateTone(d.state)}>{d.state_label}</Chip>
          <Chip tone={GATE[d.gate][1]}>{GATE[d.gate][0]}</Chip>
          {d.merged_without_approval && <Chip tone="crit">Fusionado sin aprobación</Chip>}
          <span className="muted" style={{ fontSize: 13 }}>Nivel {LEVEL[d.policy.risk_level]} · compuerta {d.policy.gate_enabled ? 'encendida' : 'apagada'}</span>
        </div>
        <dl className="kv" style={{ display: 'grid', gridTemplateColumns: 'max-content 1fr', gap: '4px 12px', margin: 0, fontSize: 13.5 }}>
          <dt className="muted">Ramas</dt><dd style={{ margin: 0 }}>{d.source_branch ?? '—'}{d.target_branch ? ` → ${d.target_branch}` : ''}</dd>
          <dt className="muted">Commit vigente</dt><dd style={{ margin: 0 }}><code>{d.head_sha ?? '—'}</code></dd>
          {d.tested_sha && d.tested_sha !== d.head_sha && <><dt className="muted">Probado en</dt><dd style={{ margin: 0 }}><code>{d.tested_sha}</code></dd></>}
          <dt className="muted">Autores</dt><dd style={{ margin: 0 }}>{d.authors.length ? d.authors.join(', ') : '—'}</dd>
          <dt className="muted">Activo</dt><dd style={{ margin: 0 }}>{d.asset?.name ?? '—'}</dd>
        </dl>
        {d.block_reason && <Notice>Detenido: {d.block_reason}</Notice>}
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Button small disabled={busy} onClick={() => void act(() => api.post(`/proyectos/${project.key}/entregas/${d.id}/evaluar`))}>Volver a evaluar</Button>
          {d.can.policy && !final && <Button small disabled={busy} onClick={() => { const reason = d.state === 'bloqueado' ? null : window.prompt('¿Por qué se detiene este expediente?'); if (d.state !== 'bloqueado' && !reason) return; void act(() => api.post(`/proyectos/${project.key}/entregas/${d.id}/bloqueo`, { blocked: d.state !== 'bloqueado', reason })) }}>{d.state === 'bloqueado' ? 'Reanudar' : 'Detener'}</Button>}
        </div>
      </Card>

      <Card title="Controles del commit vigente">
        <Table columns={cols} rows={d.controls} rowKey={(c) => c.control} />
        <span className="muted" style={{ fontSize: 12.5 }}>Todo queda atado al commit {d.head}: un commit nuevo vuelve a la revisión automática y lo anterior queda en el historial.</span>
      </Card>

      <SupervisorCard deliveryId={d.id} canRequest={!!d.can.supervisor && !final} onToast={(m) => { setToast(m); void page.reload() }} />

      {(d.design_review || d.controls.some((c) => c.control === 'revision_diseno' && c.result !== 'na')) && (
        <DesignReviewCard d={d} final={final} onDone={(m) => { setToast(m); void page.reload() }} />
      )}

      {d.contract && (
        <Card title="Contrato de la API (OpenAPI)">
          <p style={{ margin: 0, fontSize: 14 }}>{d.contract.breaking ? <><Chip tone="crit">{d.contract.breaking} incompatible(s)</Chip> Los clientes de la API dejarían de funcionar sin cambios de su lado.</> : <><Chip tone="ok">Compatible</Chip> Sin cambios que rompan a los clientes de la API.</>}</p>
          {d.contract.changes.length > 0 && (
            <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 3, fontSize: 13.5 }}>
              {d.contract.changes.map((c, i) => <li key={i}>{c.level === 3 ? <Chip tone="crit">rompe</Chip> : <Chip tone="gris">{c.level === 2 ? 'aviso' : 'compatible'}</Chip>} <code>{c.operation} {c.path}</code> {c.text}</li>)}
            </ul>
          )}
          <span className="muted" style={{ fontSize: 12.5 }}>Lo calcula oasdiff en el CI comparando el OpenAPI de la rama base con el del PR.</span>
        </Card>
      )}

      <Card title="Aprobación independiente">
        <span className="muted" style={{ fontSize: 13.5 }}>La hace alguien con «Aprobar expedientes» que no sea autor del PR, con el código de su segundo factor. Queda atada al commit {d.head}: un commit nuevo la anula.</span>
        {d.can.approve && !final && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <Button variant="primary" disabled={d.state !== 'aprobacion'} onClick={() => setApproving('aprobado')}>Aprobar</Button>
            <Button onClick={() => setApproving('rechazado')}>Rechazar</Button>
            {d.state !== 'aprobacion' && <span className="muted" style={{ fontSize: 13 }}>Se aprueba cuando pasan los demás controles obligatorios.</span>}
          </div>
        )}
        {d.approvals.length > 0 && (
          <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 13.5 }}>
            {d.approvals.map((a, i) => <li key={i}><b>{a.decision === 'aprobado' ? 'Aprobado' : 'Rechazado'}</b> por {a.by} · commit <code>{a.commit}</code> · {when(a.at)}{a.revoked ? <Chip tone="gris">anulada por commit nuevo</Chip> : null}{a.reason ? <div className="muted">{a.reason}</div> : null}{a.hash && <div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>Huella de las evidencias: {a.hash}</div>}</li>)}
          </ul>
        )}
      </Card>

      {(d.manual_cases.length > 0 || d.can.test) && (
        <Card title="QA funcional (casos manuales)">
          {d.manual_cases.length ? (
            <ul style={{ margin: 0, padding: 0, listStyle: 'none', display: 'grid', gap: 8, fontSize: 14 }}>
              {d.manual_cases.map((c) => (
                <li key={c.id} style={{ display: 'flex', gap: 10, alignItems: 'baseline', flexWrap: 'wrap' }}>
                  <Chip tone={c.last ? (c.last.result === 'pass' ? 'ok' : 'crit') : 'media'}>{c.last ? (c.last.result === 'pass' ? 'Pasó' : 'Falló') : 'Sin ejecutar'}</Chip>
                  <span><b>{c.title}</b>{c.status === 'borrador' && <span className="muted"> (borrador)</span>}{c.last?.note && <span className="muted"> · {c.last.note}</span>}</span>
                  {d.can.test && !final && c.status === 'aprobado' && <Button small onClick={() => setRunning(c)}>Registrar ejecución</Button>}
                </li>
              ))}
            </ul>
          ) : <span className="muted" style={{ fontSize: 13.5 }}>Las incidencias vinculadas no tienen casos manuales. Créalos en el proyecto › Pruebas.</span>}
        </Card>
      )}

      {d.exceptions.length > 0 && (
        <Card title="Excepciones">
          <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 6, fontSize: 13.5 }}>
            {d.exceptions.map((e) => (
              <li key={e.id}><b>{d.controls.find((c) => c.control === e.control)?.label ?? e.control}</b> · <Chip tone={e.status === 'vigente' ? 'lila' : 'gris'}>{e.status}</Chip> hasta {new Date(e.expires_on + 'T12:00:00').toLocaleDateString('es-PE')} · responsable {e.owner} · riesgo {e.risk}<div className="muted">{e.reason}</div>
                {d.can.exception && e.status === 'vigente' && <Button small onClick={() => window.confirm('¿Quitar esta excepción? El control vuelve a evaluarse.') && void act(() => api.delete(`/proyectos/${project.key}/entregas/${d.id}/excepciones/${e.id}`))}>Quitar</Button>}
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(380px, 100%), 1fr))', gap: 20, alignItems: 'start' }}>
        <Card title="Incidencias">
          {d.tasks.length ? (
            <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 14 }}>
              {d.tasks.map((t) => <li key={t.key}><Link to={`/proyectos/${project.key}/incidencias/${t.number}`}>{t.key}</Link> {t.title} <span className="muted" style={{ fontSize: 12 }}>({t.linked_by === 'auto' ? 'por la rama o el título' : 'a mano'})</span></li>)}
            </ul>
          ) : <span className="muted" style={{ fontSize: 13.5 }}>Sin incidencias. Se vinculan solas si la rama o el título llevan la clave ({project.key}-123).</span>}
          {d.can.link && <div><Button small onClick={() => setLinking(true)}>Vincular incidencia</Button></div>}
        </Card>
        <Card title="Historial de commits">
          <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 13.5 }}>
            {d.commits.map((c) => <li key={c.head_sha}><code>{c.head_sha.slice(0, 7)}</code> {c.current && <Chip tone="ok">vigente</Chip>} <span className="muted">· {c.source === 'github' ? 'desde GitHub' : c.source === 'pruebas' ? 'resultados de pruebas' : 'escaneo del CI'} · {when(c.at)}</span></li>)}
          </ul>
        </Card>
        <Card title="Escaneos del PR">
          {d.scans.length ? (
            <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 13.5 }}>
              {d.scans.map((s) => <li key={s.id}>Escaneo #{s.id} · <code>{s.commit}</code> · {s.status} · {when(s.at)}</li>)}
            </ul>
          ) : <span className="muted" style={{ fontSize: 13.5 }}>Sin escaneos todavía.</span>}
          <Link to={`/proyectos/${project.key}/seguridad/escaneos`} style={{ fontSize: 13 }}>Ver en Seguridad › Escaneos</Link>
        </Card>
      </div>

      {decide && <DecideModal control={decide.control} result={decide.result} onClose={() => setDecide(null)} onDone={(m) => { setDecide(null); setToast(m); void page.reload() }} deliveryId={d.id} />}
      {linking && <LinkModal deliveryId={d.id} onClose={() => setLinking(false)} onDone={(m) => { setLinking(false); setToast(m); void page.reload() }} />}
      {approving && <ApproveModal deliveryId={d.id} decision={approving} commit={d.head ?? ''} onClose={() => setApproving(null)} onDone={(m) => { setApproving(null); setToast(m); void page.reload() }} />}
      {excepting && <ExceptionModal deliveryId={d.id} control={d.controls.find((c) => c.control === excepting)!} people={d.people} onClose={() => setExcepting(null)} onDone={(m) => { setExcepting(null); setToast(m); void page.reload() }} />}
      {running && <ManualRunModal deliveryId={d.id} item={running} onClose={() => setRunning(null)} onDone={(m) => { setRunning(null); setToast(m); void page.reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

const REVIEW_FIELDS: [keyof NonNullable<Detail['design_review']>, string, string][] = [
  ['threats', 'Amenazas', '¿Qué podría salir mal? (abuso, fuerza bruta, escalada de permisos…)'],
  ['data', 'Datos', 'Qué datos nuevos o sensibles toca y cómo se protegen'],
  ['permissions', 'Permisos', 'Permisos nuevos o cambiados y quién los tendrá'],
  ['migration', 'Migración', 'Cambios en la base y cómo se aplican sin cortar el servicio'],
  ['rollback', 'Vuelta atrás', 'Cómo se deshace si algo falla en Producción'],
]

/** S34b (ARQ-01): revisión de diseño de un PR que toca rutas sensibles; la aprueba otra persona. */
function DesignReviewCard({ d, final, onDone }: { d: Detail; final: boolean; onDone: (m: string) => void }) {
  const { project } = useProject()
  const r = d.design_review
  const [editing, setEditing] = useState(false)
  const [v, setV] = useState({ threats: r?.threats ?? '', data: r?.data ?? '', permissions: r?.permissions ?? '', migration: r?.migration ?? '', rollback: r?.rollback ?? '' })
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  const send = async (url: string, body: object) => {
    setError(null)
    try { onDone((await api.post<{ message: string }>(url, body)).data.message); setEditing(false) } catch (e) { setError(readError(e).message) }
  }
  const control = d.controls.find((c) => c.control === 'revision_diseno')
  return (
    <Card title="Revisión de diseño">
      <span className="muted" style={{ fontSize: 13.5 }}>{control?.detail ?? 'El PR toca rutas sensibles del proyecto.'}</span>
      {r && !editing && (
        <>
          <dl className="kv" style={{ display: 'grid', gridTemplateColumns: 'max-content 1fr', gap: '4px 12px', margin: 0, fontSize: 13.5 }}>
            {REVIEW_FIELDS.map(([k, label]) => <div key={k} style={{ display: 'contents' }}><dt className="muted">{label}</dt><dd style={{ margin: 0, whiteSpace: 'pre-wrap' }}>{String(r[k] ?? '')}</dd></div>)}
          </dl>
          <p style={{ margin: 0, fontSize: 13.5 }}><Chip tone={r.status === 'aprobada' ? 'ok' : r.status === 'rechazada' ? 'crit' : 'media'}>{r.status === 'aprobada' ? 'Aprobada' : r.status === 'rechazada' ? 'Rechazada' : 'Pendiente'}</Chip> Escrita por {r.by}{r.decided_by ? ` · decidió ${r.decided_by}` : ''}{r.decision_note ? `: ${r.decision_note}` : ''}</p>
          {!final && r.status === 'pendiente' && d.can.approve && !r.mine && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <TextField label="Nota (obligatoria si se rechaza)" value={note} onChange={(e) => setNote(e.target.value)} />
              <Button variant="primary" onClick={() => void send(`/proyectos/${project.key}/entregas/${d.id}/revision-diseno/decidir`, { decision: 'aprobada', note: note || null })}>Aprobar</Button>
              <Button onClick={() => void send(`/proyectos/${project.key}/entregas/${d.id}/revision-diseno/decidir`, { decision: 'rechazada', note })}>Rechazar</Button>
            </div>
          )}
          {!final && r.status === 'pendiente' && r.mine && <span className="muted" style={{ fontSize: 13 }}>La aprueba otra persona con «Aprobar expedientes».</span>}
        </>
      )}
      {!final && (editing || !r) && (
        <>
          {REVIEW_FIELDS.map(([k, label, hint]) => <label key={k} className="fl">{label}<textarea className="in" rows={2} placeholder={hint} value={v[k as keyof typeof v]} onChange={(e) => setV({ ...v, [k]: e.target.value })} /></label>)}
          <div style={{ display: 'flex', gap: 8 }}>
            <Button variant="primary" onClick={() => void send(`/proyectos/${project.key}/entregas/${d.id}/revision-diseno`, v)}>Enviar a aprobación</Button>
            {editing && <Button onClick={() => setEditing(false)}>Cancelar</Button>}
          </div>
        </>
      )}
      {!final && r && !editing && r.status !== 'aprobada' && <div><Button small onClick={() => setEditing(true)}>Escribir una versión nueva</Button></div>}
      {error && <Notice>{error}</Notice>}
    </Card>
  )
}

function DecideModal({ deliveryId, control, result, onClose, onDone }: { deliveryId: number; control: Control; result: 'pass' | 'fail' | 'na'; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [reason, setReason] = useState('')
  const form = useSubmit()
  const title = result === 'na' ? `«${control.label}» no aplica` : result === 'pass' ? `Aprobar «${control.label}»` : `Rechazar «${control.label}»`
  return (
    <Modal title={title} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || (result !== 'pass' && reason.trim().length < (result === 'na' ? 10 : 3))} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/entregas/${deliveryId}/controles/${control.control}`, { result, reason: reason.trim() || null })).data.message; onDone(m); return m })}>Confirmar</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{result === 'na' ? 'Queda en la bitácora con tu nombre y el motivo, solo para el commit vigente.' : 'Se guarda para el commit vigente: si llega un commit nuevo, hay que volver a revisarlo.'}</p>
      <TextField label={result === 'pass' ? 'Nota (opcional)' : 'Motivo'} value={reason} onChange={(e) => setReason(e.target.value)} hint={result === 'na' ? 'al menos 10 caracteres' : undefined} error={form.field('reason')} />
      <Notice>{form.error && !form.field('reason') ? form.error.message : null}</Notice>
    </Modal>
  )
}

type AiRef = { name: string; provider: string | null; model: string | null }
type CrossVerdict = 'confirma' | 'rechaza' | 'no_se_puede'
type CrossConsensus = 'confirmada' | 'rechazada' | 'empate' | 'sin_revisar'
type Observation = {
  id: number; kind: string; severity: string; certainty: string; requirement: string | null; file: string | null; line: number | null; evidence: string | null; reproduction: string | null; suggested_test: string | null; status: string; decision_note: string | null; issue_id: number | null; case_id: number | null; commit: string; current: boolean
  /** S42-3: quién la encontró, qué votaron las otras IA y el resultado. */
  found_by?: AiRef[]; opinions?: (AiRef & { id?: number; verdict: CrossVerdict; evidence: string })[]; consensus?: CrossConsensus | null
}
type Evaluation = { id: number; commit: string | null; provider: string; model: string; cross?: boolean; independent: boolean; status: string; tokens: number; error: string | null; at: string | null }
const CROSS_VOTE: Record<CrossVerdict, [string, ChipTone]> = { confirma: ['Confirma', 'lila'], rechaza: ['Rechaza', 'gris'], no_se_puede: ['No se puede saber', 'gris'] }
const CROSS_CONSENSUS: Record<CrossConsensus, [string, ChipTone]> = { confirmada: ['La mayoría confirma', 'lila'], rechazada: ['La mayoría rechaza', 'media'], empate: ['Empate', 'baja'], sin_revisar: ['Sin opinión de las otras IA', 'gris'] }
const aiName = (a: AiRef) => [a.name || a.provider, a.model].filter(Boolean).join(' · ')

/** S30 (SUP-02, SUP-03): revisión del supervisor IA y sus observaciones, que solo una persona confirma o descarta. */
function SupervisorCard({ deliveryId, canRequest, onToast }: { deliveryId: number; canRequest: boolean; onToast: (m: string) => void }) {
  const { project, can } = useProject()
  const data = useApi<{ evaluations: Evaluation[]; observations: Observation[] }>(`/proyectos/${project.key}/entregas/${deliveryId}/observaciones`)
  const [busy, setBusy] = useState(false)
  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    setBusy(true)
    try {
      onToast((await fn()).data.message)
    } catch (e) {
      onToast(readError(e).message)
    } finally {
      setBusy(false)
      await data.reload()
    }
  }
  const decide = (o: Observation, action: 'confirmar' | 'descartar') => {
    const note = window.prompt(action === 'confirmar' ? 'Nota (o la prueba que falla):' : 'Motivo para descartarla:')
    if (note && note.trim().length >= 5) void act(() => api.post(`/proyectos/${project.key}/observaciones/${o.id}/decision`, { action, note: note.trim() }))
  }
  // La revisión del supervisor (la principal); las de las otras IA (cross) se listan aparte.
  const last = data.data?.evaluations.find((e) => !e.cross)
  const cross = (data.data?.evaluations ?? []).filter((e) => e.cross && last && e.commit === last.commit)
  const sev: Record<string, ChipTone> = { critica: 'crit', alta: 'alta', media: 'media', baja: 'baja' }
  return (
    <Card title="Supervisor IA">
      <span className="muted" style={{ fontSize: 13.5 }}>Revisa el cambio del PR contra los criterios y las reglas de seguridad. Sus observaciones son sospechas: no aprueba ni cambia el expediente hasta que una persona las confirme.</span>
      {last && <span style={{ fontSize: 13.5 }}>Última revisión: commit <code>{last.commit}</code> · {last.provider} {last.model} · {last.tokens.toLocaleString('es-PE')} tokens · {when(last.at)} {!last.independent && <Chip tone="media">Revisión no independiente</Chip>}{last.status !== 'ok' && <Chip tone="crit">{last.status === 'descartada' ? 'Respuesta descartada (no cumplía el formato)' : 'Error'}</Chip>}</span>}
      {cross.length > 0 && (
        <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 2, fontSize: 13 }} aria-label="Revisiones de las otras IA">
          {cross.map((e) => <li key={e.id}><Chip tone="lila">otra IA</Chip> {e.provider} {e.model} · {e.tokens.toLocaleString('es-PE')} tokens · {when(e.at)}{e.status !== 'ok' && <> <Chip tone="crit">{e.status === 'descartada' ? 'Respuesta descartada' : 'Error'}</Chip></>}</li>)}
        </ul>
      )}
      {canRequest && <div><Button small disabled={busy} onClick={() => void act(() => api.post(`/proyectos/${project.key}/entregas/${deliveryId}/supervisor`))}>{busy ? 'Revisando…' : 'Pedir revisión del supervisor'}</Button></div>}
      {data.data && data.data.observations.length > 0 && (
        <ul style={{ margin: 0, padding: 0, listStyle: 'none', display: 'grid', gap: 10 }}>
          {data.data.observations.map((o) => (
            <li key={o.id} style={{ borderTop: '1px solid var(--border)', paddingTop: 8, fontSize: 13.5, opacity: o.current ? 1 : 0.6 }}>
              <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}>
                <Chip tone={sev[o.severity] ?? 'gris'}>{o.severity}</Chip>
                <Chip tone={o.status === 'confirmada' ? 'crit' : o.status === 'descartada' ? 'gris' : 'media'}>{o.status === 'por_verificar' ? 'Por verificar' : o.status}</Chip>
                <span className="muted">{o.kind} · certeza {o.certainty}{o.file ? ` · ${o.file}${o.line ? `:${o.line}` : ''}` : ''}{o.current ? '' : ` · commit anterior ${o.commit}`}</span>
                {o.consensus && <Chip tone={CROSS_CONSENSUS[o.consensus]?.[1] ?? 'gris'}>{CROSS_CONSENSUS[o.consensus]?.[0] ?? o.consensus}</Chip>}
              </div>
              {(o.found_by?.length ?? 0) > 0 && (
                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'center' }}><span className="muted">Lo encontró:</span>{o.found_by!.map((a, k) => <Chip key={k} tone="baja">{aiName(a)}</Chip>)}</div>
              )}
              {o.requirement && <div><b>{o.requirement}</b></div>}
              <div style={{ whiteSpace: 'pre-wrap' }}>{o.evidence}</div>
              {o.reproduction && <div className="muted">Cómo comprobarlo: {o.reproduction}</div>}
              {o.suggested_test && <div className="muted">Prueba sugerida: {o.suggested_test}</div>}
              {o.decision_note && <div className="muted">Nota: {o.decision_note}</div>}
              {(o.opinions?.length ?? 0) > 0 && (
                <ul aria-label="Opiniones de las otras IA" style={{ margin: '4px 0 0', padding: '6px 10px', listStyle: 'none', display: 'grid', gap: 4, background: 'var(--surface-alt)', borderLeft: '3px solid var(--brand-border)', borderRadius: 8 }}>
                  {o.opinions!.map((op, k) => (
                    <li key={op.id ?? k}>
                      <b>{aiName(op) || 'Otra IA'}:</b> <Chip tone={CROSS_VOTE[op.verdict]?.[1] ?? 'gris'}>{CROSS_VOTE[op.verdict]?.[0] ?? op.verdict}</Chip>
                      {op.evidence && <details><summary className="muted" style={{ cursor: 'pointer', fontSize: 12.5 }}>Por qué</summary><span className="muted">{op.evidence}</span></details>}
                    </li>
                  ))}
                </ul>
              )}
              {canRequest && (
                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', marginTop: 4 }}>
                  {o.status === 'por_verificar' && <><Button small onClick={() => decide(o, 'confirmar')}>Confirmar</Button><Button small onClick={() => decide(o, 'descartar')}>Descartar</Button></>}
                  {!o.issue_id && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/observaciones/${o.id}/incidencia`))}>Crear incidencia</Button>}
                  {!o.case_id && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/observaciones/${o.id}/caso`))}>Crear caso de prueba</Button>}
                  {/* S50 (COR-01): una observación confirmada con archivo se puede corregir con un pull request. */}
                  {o.status === 'confirmada' && o.file && can('ai_fix_request') && <ProposeFixButton small projectKey={project.key} sourceKind="observacion" sourceId={o.id} onDone={onToast} />}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {data.data && data.data.observations.length === 0 && last && <span className="muted" style={{ fontSize: 13.5 }}>Sin observaciones.</span>}
    </Card>
  )
}

function ApproveModal({ deliveryId, decision, commit, onClose, onDone }: { deliveryId: number; decision: 'aprobado' | 'rechazado'; commit: string; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [reason, setReason] = useState('')
  const [code, setCode] = useState('')
  const form = useSubmit()
  return (
    <Modal title={decision === 'aprobado' ? `Aprobar el commit ${commit}` : `Rechazar el commit ${commit}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || code.length < 6 || (decision === 'rechazado' && reason.trim().length < 10)} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/entregas/${deliveryId}/decision`, { decision, reason: reason.trim() || null, code })).data.message; onDone(m); return m })}>{decision === 'aprobado' ? 'Aprobar' : 'Rechazar'}</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{decision === 'aprobado' ? 'Se guardan con tu aprobación los controles del commit y su huella. Si llega un commit nuevo, la aprobación se anula.' : 'El expediente vuelve a revisión cuando llegue un commit nuevo.'}</p>
      <TextField label={decision === 'aprobado' ? 'Nota (opcional)' : 'Motivo del rechazo'} value={reason} onChange={(e) => setReason(e.target.value)} error={form.field('reason')} />
      <TextField label="Código de tu app autenticadora" inputMode="numeric" autoComplete="one-time-code" maxLength={9} value={code} onChange={(e) => setCode(e.target.value)} error={form.field('code')} />
      <Notice>{form.error && !form.field('code') && !form.field('reason') ? form.error.message : null}</Notice>
    </Modal>
  )
}

function ExceptionModal({ deliveryId, control, people, onClose, onDone }: { deliveryId: number; control: Control; people: { id: number; name: string | null }[]; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ reason: '', owner_id: String(people[0]?.id ?? ''), residual_risk: 'medio', days: '30' })
  const form = useSubmit()
  return (
    <Modal title={`Excepción · ${control.label}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || v.reason.trim().length < 20 || !v.owner_id} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/entregas/${deliveryId}/excepciones`, { control: control.control, reason: v.reason.trim(), owner_id: Number(v.owner_id), residual_risk: v.residual_risk, days: Number(v.days) })).data.message; onDone(m); return m })}>Dar excepción</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Deja pasar este control en esta entrega hasta que venza. Al vencer, vuelve a bloquear y se crea una incidencia para el responsable. Un secreto expuesto nunca tiene excepción.</p>
      <TextField label="Motivo" value={v.reason} onChange={(e) => setV({ ...v, reason: e.target.value })} hint="al menos 20 caracteres" error={form.field('reason')} />
      <SelectField label="Responsable de la corrección" value={v.owner_id} onChange={(e) => setV({ ...v, owner_id: e.target.value })} error={form.field('owner_id')}>
        {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
      </SelectField>
      <div className="grid-form">
        <SelectField label="Riesgo residual" value={v.residual_risk} onChange={(e) => setV({ ...v, residual_risk: e.target.value })}>
          <option value="bajo">Bajo</option><option value="medio">Medio</option><option value="alto">Alto</option>
        </SelectField>
        <TextField label="Días" type="number" min={1} max={90} value={v.days} onChange={(e) => setV({ ...v, days: e.target.value })} hint="30 de fábrica, máximo 90" error={form.field('days')} />
      </div>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : form.error?.fields.control ?? null}</Notice>
    </Modal>
  )
}

function ManualRunModal({ deliveryId, item, onClose, onDone }: { deliveryId: number; item: Detail['manual_cases'][number]; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ result: 'pass', environment: 'QA', note: '' })
  const [file, setFile] = useState<File | null>(null)
  const form = useSubmit()
  const send = () => form.run(async () => {
    const body = new FormData()
    body.append('case_id', String(item.id))
    body.append('result', v.result)
    body.append('environment', v.environment)
    if (v.note.trim()) body.append('note', v.note.trim())
    if (file) body.append('file', file)
    const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/entregas/${deliveryId}/manual`, body)).data.message
    onDone(m)
    return m
  })
  return (
    <Modal title={`Ejecutar · ${item.title}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy} onClick={() => void send()}>Guardar</Button></>}>
      {item.steps && <div style={{ fontSize: 13.5 }}><b>Pasos</b><div style={{ whiteSpace: 'pre-wrap' }}>{item.steps}</div></div>}
      {item.expected && <div style={{ fontSize: 13.5 }}><b>Resultado esperado</b><div style={{ whiteSpace: 'pre-wrap' }}>{item.expected}</div></div>}
      <div className="grid-form">
        <SelectField label="Resultado" value={v.result} onChange={(e) => setV({ ...v, result: e.target.value })}><option value="pass">Pasó</option><option value="fail">Falló</option></SelectField>
        <TextField label="Entorno" value={v.environment} onChange={(e) => setV({ ...v, environment: e.target.value })} />
      </div>
      <TextField label="Qué comprobaste" value={v.note} onChange={(e) => setV({ ...v, note: e.target.value })} />
      <label style={{ fontSize: 13.5 }}>Evidencia (PDF, PNG o JPG, hasta 10 MB)<input type="file" accept=".pdf,.png,.jpg,.jpeg" onChange={(e) => setFile(e.target.files?.[0] ?? null)} style={{ display: 'block', marginTop: 6 }} /></label>
      <Notice>{form.error?.message ?? null}</Notice>
    </Modal>
  )
}

function LinkModal({ deliveryId, onClose, onDone }: { deliveryId: number; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [n, setN] = useState('')
  const form = useSubmit()
  return (
    <Modal title="Vincular incidencia" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !/^\d+$/.test(n)} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/entregas/${deliveryId}/vincular`, { number: Number(n) })).data.message; onDone(m); return m })}>Vincular</Button></>}>
      <TextField label={`Número de la incidencia (${project.key}-…)`} inputMode="numeric" value={n} onChange={(e) => setN(e.target.value.replace(/\D/g, ''))} error={form.field('number')} />
      <Notice>{form.error && !form.field('number') ? form.error.message : null}</Notice>
    </Modal>
  )
}

/** Entregas (toda la organización): los expedientes de los proyectos que ves. */
export function OrgDeliveriesPage() {
  const [filter, setFilter] = useState<string>('')
  const list = useApi<{ deliveries: (Pick<DeliveryRow, 'id' | 'label' | 'title' | 'state' | 'state_label' | 'gate' | 'head' | 'merged_without_approval' | 'updated_at'> & { project: { key: string; name: string } })[]; counts: { abiertos: number; correccion: number; aprobacion: number; sin_aprobacion: number } }>(`/expedientes${filter === 'sin' ? '?sin_aprobacion=1' : filter ? `?estado=${filter}` : ''}`)
  type Row = NonNullable<typeof list.data>['deliveries'][number]
  const cols: Column<Row>[] = [
    { key: 'p', title: 'Proyecto', render: (d) => d.project.name },
    { key: 'e', title: 'Expediente', render: (d) => <><Link to={`/proyectos/${d.project.key}/entregas/${d.id}`}><b>{d.label}</b></Link>{d.title && <div style={{ fontSize: 13 }}>{d.title}</div>}</> },
    { key: 's', title: 'Estado', render: (d) => <><Chip tone={stateTone(d.state)}>{d.state_label}</Chip>{d.merged_without_approval && <div><Chip tone="crit">Fusionado sin aprobación</Chip></div>}</> },
    { key: 'g', title: 'Compuerta', render: (d) => <Chip tone={GATE[d.gate][1]}>{GATE[d.gate][0]}</Chip> },
    { key: 'u', title: 'Último cambio', render: (d) => when(d.updated_at) },
  ]
  const c = list.data?.counts
  return (
    <AppShell crumb="Proyectos › Organización" title="Entregas" actions={<></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Los expedientes de cada pull request de los proyectos que ves: en qué paso está cada uno y si su compuerta deja fusionar. El semáforo por versión está en «Estándar de entrega».</p>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }} role="group" aria-label="Filtro">
        {([['', `Todos${c ? ` · ${c.abiertos} abiertos` : ''}`], ['correccion', `En corrección${c ? ` · ${c.correccion}` : ''}`], ['aprobacion', `Esperando aprobación${c ? ` · ${c.aprobacion}` : ''}`], ['sin', `Fusionados sin aprobación${c ? ` · ${c.sin_aprobacion}` : ''}`]] as const).map(([k, label]) => (
          <button key={k} type="button" className={`btn${filter === k ? ' on' : ''}`} aria-pressed={filter === k} onClick={() => setFilter(k)}>{label}</button>
        ))}
      </div>
      <Card title="Expedientes">
        <Table columns={cols} rows={list.data?.deliveries ?? []} rowKey={(d) => d.id} empty="No hay expedientes con este filtro." state={list} />
      </Card>
    </AppShell>
  )
}
