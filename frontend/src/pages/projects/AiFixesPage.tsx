import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { SecurityShell } from './SecurityPages'
import './ai-fixes.css'

/**
 * S50 (COR-01, COR-02, RN-234) · Proyecto › Seguridad › Correcciones IA: la lista de correcciones pedidas a la IA, con su
 * estado y su pull request, la casilla «Permitir correcciones con IA» del repositorio y «Cerrar sin fusionar» (con
 * «Aprender»). El botón «Proponer corrección» se usa en hallazgos y observaciones confirmadas. Nada se fusiona solo.
 */
type Fix = {
  id: number; status: 'pedida' | 'pr_abierto' | 'fusionada' | 'cerrada' | 'fallida'; status_label: string; source_kind: 'hallazgo' | 'observacion' | 'verificacion'; source_id: number
  finding_id: number | null; title: string | null; summary: string | null; risks: string | null; test_plan: string | null; files: string[]; lines_changed: number
  branch: string | null; pr_number: number | null; pr_url: string | null; ai: { provider: string; model: string | null }; tokens: number; error: string | null
  close_reason: string | null; learned: boolean; defect_pattern_id: number | null; requested_by: string | null; created_at: string; merged_at: string | null; closed_at: string | null
}
type Reviewer = { id: number; name: string; provider: string; model: string; programmer: boolean }
type Data = {
  rows: Fix[]; stats: { proposed: number; merged: number }
  repository: { full_name: string; has_token: boolean; can_write: boolean; enabled: boolean } | null
  can_request: boolean; can_toggle: boolean; limits: { max_files: number; max_lines: number; per_day: number; file_kb: number }
  reviewers: Reviewer[]; supervisor: { provider: string; model: string } | null
}
type Estimate = { tokens: number; usd: number | null; file: string; title: string; branch_from: string; limits: { max_files: number; max_lines: number }; ai: { provider: string; model: string } }

const TONE: Record<Fix['status'], ChipTone> = { pedida: 'lila', pr_abierto: 'media', fusionada: 'ok', cerrada: 'gris', fallida: 'crit' }
const SOURCE: Record<Fix['source_kind'], string> = { hallazgo: 'Hallazgo', observacion: 'Observación del supervisor', verificacion: 'Observación de Análisis con IA' }
const when = (iso: string) => new Date(iso).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
const nf = (n: number) => n.toLocaleString('es-PE')

export function AiFixesTab() {
  const { project } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/correcciones`)
  const [toast, setToast] = useState<string | null>(null)
  const [closing, setClosing] = useState<Fix | null>(null)
  const [open, setOpen] = useState<number | null>(null)
  const d = page.data
  const busy = d?.rows.some((r) => r.status === 'pedida')

  async function toggle(enabled: boolean) {
    try {
      const r = await api.put<{ message: string }>(`/proyectos/${project.key}/correcciones/repositorio`, { enabled })
      setToast(r.data.message); await page.reload()
    } catch (e) { setToast(readError(e).message) }
  }

  return (
    <SecurityShell slug="correcciones" intro="La IA propone el cambio como un pull request en una rama gestiva/correccion-…: nunca escribe en la rama principal ni fusiona. Lo revisa el supervisor con otra IA y lo aprueba una persona distinta de quien lo pidió.">
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <Card title="Repositorio">
            {!d.repository ? <p className="muted" style={{ margin: 0 }}>El proyecto no tiene GitHub conectado. Conéctalo en <Link to={`/proyectos/${project.key}/codigo/conexion`}>Código › Conexión</Link>.</p> : (
              <>
                <div className="fx-repo">
                  <b>{d.repository.full_name}</b>
                  <Chip tone={d.repository.can_write ? 'ok' : 'media'}>{d.repository.can_write ? 'Token con escritura' : 'Token solo de lectura'}</Chip>
                  <Chip tone={d.repository.enabled ? 'ok' : 'gris'}>{d.repository.enabled ? 'Correcciones permitidas' : 'Correcciones apagadas'}</Chip>
                </div>
                {!d.repository.can_write && <span className="muted fx-note">Para corregir, el token necesita «Contents: Read and write» y «Pull requests: Read and write» en GitHub.</span>}
                {d.can_toggle && d.repository.can_write && (
                  <label className="as-switch"><input type="checkbox" checked={d.repository.enabled} onChange={(e) => void toggle(e.target.checked)} /> Permitir correcciones con IA en este repositorio</label>
                )}
                <span className="muted fx-note">Límites: {d.limits.max_files} archivos y {d.limits.max_lines} líneas por corrección; archivos de hasta {d.limits.file_kb} KB; {d.limits.per_day} por día. Nunca toca migraciones, .github/, dependencias ni .env.</span>
              </>
            )}
          </Card>
          <Card title={`Correcciones (${d.stats.merged} fusionadas de ${d.stats.proposed} propuestas)`}>
            {busy && <Notice tone="info">Hay correcciones en curso: la IA las escribe en segundo plano. <button type="button" className="link" onClick={() => void page.reload()}>Actualizar</button></Notice>}
            {d.rows.length === 0 ? <EmptyState title="Todavía no hay correcciones">Se piden con «Proponer corrección» en un hallazgo abierto o en una observación confirmada.</EmptyState> : (
              <div className="fx-list">
                {d.rows.map((f) => (
                  <div key={f.id} className="fx-row">
                    <div className="fx-head">
                      <Chip tone={TONE[f.status]}>{f.status_label}</Chip>
                      <b>{f.title ?? 'Corrección'}</b>
                      {f.pr_url && <a href={f.pr_url} target="_blank" rel="noopener noreferrer">PR #{f.pr_number}</a>}
                    </div>
                    <span className="muted fx-note">
                      {SOURCE[f.source_kind]}{f.finding_id ? <> · <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${f.finding_id}`}>hallazgo #{f.finding_id}</Link></> : null}
                      {' · '}{f.ai.provider}{f.ai.model ? ` · ${f.ai.model}` : ''} · pedida por {f.requested_by ?? '—'} el {when(f.created_at)} · {nf(f.tokens)} tokens
                    </span>
                    {f.error && <span className="fx-error">{f.error}</span>}
                    {f.close_reason && <span className="muted fx-note">Motivo del cierre: {f.close_reason}{f.learned && <> · <Link to="/errores-recurrentes">en Errores recurrentes</Link></>}</span>}
                    <div className="fx-actions">
                      {(f.summary || f.files.length > 0) && <Button small onClick={() => setOpen(open === f.id ? null : f.id)}>{open === f.id ? 'Ocultar' : 'Ver detalle'}</Button>}
                      {d.can_request && f.status !== 'fusionada' && !f.closed_at && <Button small onClick={() => setClosing(f)}>Cerrar sin fusionar</Button>}
                    </div>
                    {open === f.id && (
                      <dl className="kv fx-detail">
                        {f.summary && <><dt>Qué cambió</dt><dd>{f.summary}</dd></>}
                        {f.risks && <><dt>Riesgos</dt><dd>{f.risks}</dd></>}
                        {f.test_plan && <><dt>Cómo probarlo</dt><dd>{f.test_plan}</dd></>}
                        {f.files.length > 0 && <><dt>Archivos</dt><dd>{f.files.join(', ')}{f.lines_changed ? ` · ${f.lines_changed} líneas` : ''}</dd></>}
                        {f.branch && <><dt>Rama</dt><dd><code>{f.branch}</code></dd></>}
                      </dl>
                    )}
                  </div>
                ))}
              </div>
            )}
          </Card>
          {closing && <CloseModal projectKey={project.key} fix={closing} onClose={() => setClosing(null)} onDone={(m) => { setClosing(null); setToast(m); void page.reload() }} />}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

function CloseModal({ projectKey, fix, onClose, onDone }: { projectKey: string; fix: Fix; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const [learn, setLearn] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  async function save() {
    setBusy(true); setError(null)
    try {
      const r = await api.post<{ message: string }>(`/proyectos/${projectKey}/correcciones/${fix.id}/cerrar`, { reason, learn })
      onDone(r.data.message)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  return (
    <Modal title="Cerrar sin fusionar" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy || reason.trim().length < 10} onClick={() => void save()}>Cerrar</Button></>}>
      <div style={{ display: 'grid', gap: 10 }}>
        <span className="muted">«{fix.title}». Si el pull request sigue abierto en GitHub, ciérralo allá también: GestivaPro no cierra ni fusiona PR.</span>
        <label className="fl">Motivo
          <textarea className="in" rows={3} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Por ejemplo: rompía la paginación de ventas." />
        </label>
        <label className="as-switch"><input type="checkbox" checked={learn} onChange={(e) => setLearn(e.target.checked)} /> Aprender: dejar un borrador en Errores recurrentes</label>
        {error && <Notice>{error}</Notice>}
      </div>
    </Modal>
  )
}

/** «Proponer corrección»: elige la IA, muestra el costo y pide la corrección (S50-3 y S50-4). */
export function ProposeFixButton({ projectKey, sourceKind, sourceId, onDone, small }: { projectKey: string; sourceKind: Fix['source_kind']; sourceId: number; onDone: (message: string) => void; small?: boolean }) {
  const [open, setOpen] = useState(false)
  return (
    <>
      <Button small={small} onClick={() => setOpen(true)}>Proponer corrección</Button>
      {open && <ProposeFixModal projectKey={projectKey} sourceKind={sourceKind} sourceId={sourceId} onClose={() => setOpen(false)} onDone={(m) => { setOpen(false); onDone(m) }} />}
    </>
  )
}

function ProposeFixModal({ projectKey, sourceKind, sourceId, onClose, onDone }: { projectKey: string; sourceKind: Fix['source_kind']; sourceId: number; onClose: () => void; onDone: (m: string) => void }) {
  const info = useApi<Data>(`/proyectos/${projectKey}/correcciones`)
  const [reviewer, setReviewer] = useState('')
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const body = { source_kind: sourceKind, source_id: sourceId, reviewer_id: reviewer ? Number(reviewer) : null }

  async function calc() {
    setBusy(true); setError(null); setEstimate(null)
    try {
      const r = await api.post<{ data: Estimate }>(`/proyectos/${projectKey}/correcciones/estimar`, body)
      setEstimate(r.data.data)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  async function send() {
    setBusy(true); setError(null)
    try {
      const r = await api.post<{ message: string }>(`/proyectos/${projectKey}/correcciones`, { ...body, confirm: true })
      onDone(r.data.message)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }

  return (
    <Modal title="Proponer corrección con IA" open onClose={onClose} footer={<>
      <Button onClick={onClose}>Cancelar</Button>
      {estimate ? <Button variant="primary" disabled={busy} onClick={() => void send()}>{busy ? 'Pidiendo…' : 'Pedir la corrección'}</Button>
        : <Button variant="primary" disabled={busy || !info.data} onClick={() => void calc()}>{busy ? 'Calculando…' : 'Calcular costo'}</Button>}
    </>}>
      <div style={{ display: 'grid', gap: 10 }}>
        <span className="muted">La IA escribe el cambio mínimo y GestivaPro abre un pull request en una rama nueva. Nada se fusiona solo: lo aprueba otra persona.</span>
        {info.data && (
          <SelectField label="IA que corrige" value={reviewer} onChange={(e) => { setReviewer(e.target.value); setEstimate(null) }}>
            <option value="">{info.data.supervisor ? `Supervisor IA (${info.data.supervisor.provider} · ${info.data.supervisor.model})` : 'Supervisor IA (apagado)'}</option>
            {info.data.reviewers.map((r) => <option key={r.id} value={r.id}>{r.name} · {r.model}{r.programmer ? ' (la del programador)' : ''}</option>)}
          </SelectField>
        )}
        <span className="muted fx-note">La IA que corrige no revisará ese pull request: el supervisor usa otra.</span>
        {estimate && (
          <div className="notice notice-info" style={{ display: 'grid', gap: 4 }}>
            <span><b>{estimate.file}</b> desde la rama {estimate.branch_from}</span>
            <span>Cerca de {nf(estimate.tokens)} tokens{estimate.usd !== null ? ` (US$ ${estimate.usd.toFixed(2)})` : ''} con {estimate.ai.provider} · {estimate.ai.model}.</span>
            <span>Máximo {estimate.limits.max_files} archivos y {estimate.limits.max_lines} líneas: si la IA se pasa, no se crea nada.</span>
          </div>
        )}
        {error && <Notice>{error}</Notice>}
      </div>
    </Modal>
  )
}
