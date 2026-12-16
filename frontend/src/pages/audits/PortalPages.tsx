import { useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import { Notice } from '../../components/feedback'
import { Button, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { Seal, type SealTone } from '../../components/Seal'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import './audits-public.css'

type Report = { id: number; version: number; status: string; state: string; sha256: string; score: number; verdict: string; issued_at: string; valid_until: string; revoked_at: string | null; verify_url: string }
type PortalAudit = { id: number; code: string; title: string; provider: string | null; project: string | null; status: string; progress: number; report: Report | null; open_findings: number; overdue: number }
type PortalReport = { id: number; kind: string; title: string; verdict: string; warning: string | null; valid_until: string; sha256: string; verify: string }
type PortalList = { audits: PortalAudit[]; reports?: PortalReport[]; verdicts: Record<string, string>; statuses: Record<string, string> }
type ClientFinding = { id: number; title: string; priority: string; status: string; due_on: string | null }
type Comment = { id: number; who: string; body: string; at: string }
type PortalDetail = {
  audit: { id: number; code: string; title: string; provider: string | null; client: string; status: string; progress: number }
  report: Report | null
  findings: ClientFinding[]
  comments: Comment[]
  can_comment: boolean
}

const VERDICTS: Record<string, string> = { aprobado: 'Aprobado', observaciones: 'Con observaciones', no_aprobado: 'No aprobado' }
const VERDICT_TONE: Record<string, ChipTone> = { aprobado: 'ok', observaciones: 'media', no_aprobado: 'crit' }
const STATUSES: Record<string, string> = { planificada: 'Planificada', en_ejecucion: 'En ejecución', en_revision: 'En revisión', emitida: 'Emitida', revocada: 'Revocada' }
const LEVELS: Record<string, [ChipTone, string]> = { critica: ['crit', 'Crítica'], alta: ['alta', 'Alta'], media: ['media', 'Media'], baja: ['baja', 'Baja'] }
const FINDING_STATUS: Record<string, string> = { nuevo: 'Confirmado', en_correccion: 'En corrección', corregido: 'Corregido · por verificar' }

const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric' })
const when = (iso: string) => new Date(iso).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const score = (n: number) => String(Math.round(n * 10) / 10).replace('.', ',')

/** Días hasta el plazo (negativo = vencido), contando por fecha. */
function daysTo(iso: string): number {
  const due = new Date(`${iso}T00:00:00`)
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  return Math.round((due.getTime() - today.getTime()) / 86_400_000)
}

function Due({ iso }: { iso: string | null }) {
  if (!iso) return <span className="muted">—</span>
  const d = daysTo(iso)
  if (d < 0) return <Chip tone="crit">Vencido hace {-d} {-d === 1 ? 'día' : 'días'}</Chip>
  if (d === 0) return <Chip tone="alta">Vence hoy</Chip>
  return <span>Vence en {d} {d === 1 ? 'día' : 'días'}</span>
}

/** Descarga el PDF del informe con la sesión (el enlace directo no lleva la cookie en todos los navegadores). */
async function downloadReport(auditId: number, code: string, report: Report) {
  const res = await api.get<Blob>(`/auditorias/${auditId}/informes/${report.id}/pdf`, { responseType: 'blob' })
  const url = URL.createObjectURL(res.data)
  const a = document.createElement('a')
  a.href = url
  a.download = `${code}-v${report.version}.pdf`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

/** La dirección de verificación puede venir con otro dominio (FRONTEND_URL): se abre la ruta propia. */
const verifyPath = (r: Report) => {
  try {
    return new URL(r.verify_url).pathname
  } catch {
    return r.verify_url
  }
}

function ReportActions({ auditId, code, report }: { auditId: number; code: string; report: Report }) {
  const [error, setError] = useState<string | null>(null)
  return (
    <>
      <div className="ap-actions">
        <Button variant="primary" onClick={() => void downloadReport(auditId, code, report).catch((e) => setError(readError(e).message))}>Descargar informe</Button>
        <Link className="btn" to={verifyPath(report)} target="_blank" rel="noopener">Verificar</Link>
      </div>
      {error && <Notice>{error}</Notice>}
    </>
  )
}

function AuditCard({ a }: { a: PortalAudit }) {
  const r = a.report
  const tone: ChipTone = r ? (r.state === 'revocado' ? 'crit' : VERDICT_TONE[r.verdict] ?? 'gris') : 'gris'
  const label = r ? (r.state === 'revocado' ? 'Revocado' : VERDICTS[r.verdict] ?? r.verdict) : STATUSES[a.status] ?? a.status
  const sealTone: SealTone = !r ? 'neutro' : r.state === 'revocado' ? 'rojo' : ({ aprobado: 'verde', observaciones: 'ambar', no_aprobado: 'rojo' } as Record<string, SealTone>)[r.verdict] ?? 'neutro'
  return (
    <section className="card ap-card ap-sealed" data-testid={`portal-${a.code}`}>
      <Seal tone={sealTone} size={104} value={r ? score(r.score) : `${a.progress}%`} caption={r ? 'puntaje' : 'avance'} ring={`INFORME ${a.code} · ${label.toUpperCase()} · `} label={`${a.code}: ${label}`} />
      <div className="ap-sealed-body">
      <div className="ap-card-head"><b>{a.title}</b><Chip tone={tone}>{label}</Chip></div>
      {r ? (
        <>
          <span className="muted ap-small">
            {a.code}{a.provider && <> · proveedor {a.provider}</>} · {r.state === 'revocado' && r.revoked_at ? `revocado el ${day(r.revoked_at)}` : r.state === 'vencido' ? `venció el ${day(r.valid_until)}` : `vigente hasta ${day(r.valid_until)}`}
          </span>
          <span className="ap-line">
            Puntaje {score(r.score)} · {a.open_findings} {a.open_findings === 1 ? 'hallazgo abierto' : 'hallazgos abiertos'}{a.overdue > 0 && <> · {a.overdue} con plazo vencido</>}
          </span>
          <ReportActions auditId={a.id} code={a.code} report={r} />
          <Link className="ap-more" to={`/portal/${a.id}`}>Ver hallazgos y comentarios</Link>
        </>
      ) : (
        <>
          <span className="muted ap-small">{a.code}{a.provider && <> · proveedor {a.provider}</>} · avance {a.progress}&nbsp;%</span>
          <span className="ap-line">El informe estará disponible cuando el revisor lo emita.</span>
          <Link className="ap-more" to={`/portal/${a.id}`}>Comentarios con el auditor</Link>
        </>
      )}
      </div>
    </section>
  )
}

/** Hallazgos abiertos y comentarios de una auditoría (lo que ve el cliente, sin detalles de código). */
function AuditBody({ id }: { id: number }) {
  const { data, error, reload } = useApi<PortalDetail>(`/portal/${id}`)
  const [draft, setDraft] = useState('')
  const [busy, setBusy] = useState(false)
  const [sendError, setSendError] = useState<string | null>(null)

  if (error) return <Notice>{error}</Notice>
  if (!data) return <p className="muted">Cargando…</p>

  const send = async (e: FormEvent) => {
    e.preventDefault()
    if (!draft.trim()) return
    setBusy(true)
    setSendError(null)
    try {
      await api.post(`/auditorias/${id}/comentarios`, { body: draft })
      setDraft('')
      await reload()
    } catch (err) {
      setSendError(readError(err).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      {data.report && (
        <section className="card ap-table">
          <div className="ap-table-head">
            <h2>Hallazgos abiertos · {data.audit.title}</h2>
            <span className="muted ap-small">Resumen sin detalles de código. El proveedor los corrige dentro del plazo.</span>
          </div>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th scope="col">Hallazgo</th><th scope="col">Prioridad</th><th scope="col">Plazo</th><th scope="col">Estado</th></tr></thead>
              <tbody>
                {data.findings.length === 0 ? (
                  <tr><td colSpan={4} className="muted">No hay hallazgos abiertos en este informe.</td></tr>
                ) : (
                  data.findings.map((f) => {
                    const [tone, name] = LEVELS[f.priority] ?? ['gris', f.priority]
                    return (
                      <tr key={f.id}>
                        <td>{f.title}</td>
                        <td><Chip tone={tone}>{name}</Chip></td>
                        <td><Due iso={f.due_on} /></td>
                        <td>{FINDING_STATUS[f.status] ?? f.status}</td>
                      </tr>
                    )
                  })
                )}
              </tbody>
            </table>
          </div>
        </section>
      )}
      <section className="card ap-comments">
        <h2>Comentarios con el auditor</h2>
        {data.comments.length === 0 && <p className="muted ap-small">Todavía no hay comentarios.</p>}
        {data.comments.map((c) => (
          <div key={c.id} className="ap-cm"><b>{c.who}</b> <span className="muted ap-tiny">{when(c.at)}</span><div>{c.body}</div></div>
        ))}
        {data.can_comment && (
          <form className="ap-send" onSubmit={(e) => void send(e)}>
            <label className="ap-send-label">
              <span className="ap-sr">Escribe un comentario</span>
              <input className="in" type="text" value={draft} maxLength={3000} onChange={(e) => setDraft(e.target.value)} placeholder="Escribe un comentario" />
            </label>
            <Button variant="primary" type="submit" disabled={busy || !draft.trim()}>Enviar</Button>
          </form>
        )}
        {sendError && <Notice>{sendError}</Notice>}
      </section>
    </>
  )
}

/** Portal del cliente auditado (S11-6): sus auditorías visibles, el informe y los hallazgos abiertos. */
export function PortalListPage() {
  const { data, error } = useApi<PortalList>('/portal')
  const first = data?.audits.find((a) => a.report && a.report.state !== 'revocado')

  return (
    <AppShell crumb="Proyectos · Portal del cliente" title="Mis auditorías">
      <div className="ap-page">
        {error && <Notice>{error}</Notice>}
        {!data && !error && <p className="muted">Cargando…</p>}
        {data && data.audits.length === 0 && (
          <EmptyState title="Todavía no hay auditorías para ti">
            <p className="muted">Cuando el equipo auditor publique una auditoría en tu portal, aparecerá aquí con su informe.</p>
          </EmptyState>
        )}
        {data && data.audits.length > 0 && (
          <div className="ap-grid">
            {data.audits.map((a) => <AuditCard key={a.id} a={a} />)}
          </div>
        )}
        {data?.reports && data.reports.length > 0 && (
          <section className="card ap-card" aria-label="Informes publicados">
            <b>Informes de preparación y de calidad</b>
            <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 8, fontSize: 14 }}>
              {data.reports.map((r) => (
                <li key={r.id}><b>{r.title}</b><div>{r.verdict}</div>{r.warning && <div className="muted" style={{ fontSize: 13 }}>{r.warning}</div>}<div className="muted" style={{ fontSize: 12 }}>Vigente hasta el {new Date(r.valid_until + 'T12:00:00').toLocaleDateString('es-PE')} · <a href={r.verify} target="_blank" rel="noreferrer">verificar</a></div></li>
              ))}
            </ul>
          </section>
        )}
        {first && <AuditBody id={first.id} />}
      </div>
    </AppShell>
  )
}

export function PortalDetailPage() {
  const { id = '' } = useParams()
  const { data, error } = useApi<PortalDetail>(`/portal/${encodeURIComponent(id)}`)

  return (
    <AppShell crumb="Proyectos · Portal del cliente" title={data ? data.audit.title : 'Auditoría'}>
      <div className="ap-page">
        <Link className="ap-back" to="/portal">← Mis auditorías</Link>
        {error && <Notice>{/^No query results/.test(error) ? 'No encontramos esa auditoría.' : error}</Notice>}
        {!data && !error && <p className="muted">Cargando…</p>}
        {data && (
          <>
            <section className="card ap-card">
              <div className="ap-card-head">
                <b>{data.audit.title}</b>
                {data.report ? (
                  <Chip tone={data.report.state === 'revocado' ? 'crit' : VERDICT_TONE[data.report.verdict] ?? 'gris'}>{data.report.state === 'revocado' ? 'Revocado' : VERDICTS[data.report.verdict]}</Chip>
                ) : (
                  <Chip>{STATUSES[data.audit.status] ?? data.audit.status}</Chip>
                )}
              </div>
              <span className="muted ap-small">
                {data.audit.code}{data.audit.provider && <> · proveedor {data.audit.provider}</>}
                {data.report ? <> · versión {data.report.version} · {data.report.state === 'revocado' && data.report.revoked_at ? `revocado el ${day(data.report.revoked_at)}` : `vigente hasta ${day(data.report.valid_until)}`}</> : <> · avance {data.audit.progress}&nbsp;%</>}
              </span>
              {data.report ? (
                <>
                  <span className="ap-line">Puntaje {score(data.report.score)} · emitido el {day(data.report.issued_at)}</span>
                  <ReportActions auditId={data.audit.id} code={data.audit.code} report={data.report} />
                </>
              ) : (
                <span className="ap-line">El informe estará disponible cuando el revisor lo emita.</span>
              )}
            </section>
            <AuditBody id={data.audit.id} />
          </>
        )}
      </div>
    </AppShell>
  )
}
