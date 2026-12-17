import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Notice } from '../../components/feedback'
import { Button, Card, Chip, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { defaultReviewers, type Data, type Run, type Started } from './VerificationPage'

/**
 * S47 (KIT-04, KIT-05) · Proyecto › Análisis con IA › Avance del kit: cuánto de cada historia del kit está programado,
 * historia por historia, con la evidencia que encontró el runner (o los commits y PR vinculados). La persona dice si está
 * de acuerdo; el estado de la incidencia no cambia solo (RN-232). Informe en Excel y PDF y pendientes para el programador.
 */

type Reviewer = { id: number; name: string; provider: string | null; model: string | null; excluded?: boolean; reason?: string | null }
type PickerProps = { reviewers: Reviewer[]; selected: number[]; onChange: (ids: number[]) => void }
type KitEstimate = {
  tokens: number; usd: number | null; month_used: number; month_cap: number; parts: number; reviewers?: number
  stories: number; candidates: number; with_links: number; evidence: 'runner' | 'enlaces'; independent: boolean; main: Reviewer | null
}
type Row = { name: string; stories: number; cumple: number; parcial: number; no_visto: number; sin_evidencia: number; error: number; pct: number }
type Change = { code: string; from: string; to: string }
export type KitSummary = {
  by_version: Row[]; by_epic: Row[]; total: Omit<Row, 'name'>
  agreement: { de_acuerdo: number; desacuerdo: number }; reused: number
  comparison: { previous: { id: number; finished_at: string | null } | null; up: Change[]; down: Change[] }
  pending_markdown: string; cost: { tokens: number; usd: number | null }; reports: { sha256: string; at: string; by: string }[]
}
type Criterion = { id?: number; text?: string; met?: boolean; evidence: string; file: string | null; line?: number | null; votes?: Record<string, boolean> }
type KitItem = {
  id: number; verdict: string; criteria: Criterion[]; note: string | null; review: string
  issue: { number: number; key: string; title: string; status: string | null; done: boolean } | null
  code: string | null; version: string | null; epic: string | null; missing: string | null; reused: boolean
  evidence_files: { path: string; source: 'codigo' | 'palabras' | 'vinculado' }[]
  agreement: 'de_acuerdo' | 'desacuerdo' | null; agreement_note: string | null
}
type KitDetail = Run & { items: KitItem[]; kit?: KitSummary | null }

const KIT_VERDICT: Record<string, [string, ChipTone]> = {
  cumple: ['Hecho', 'ok'], parcial: ['Parcial', 'media'], no_visto: ['Pendiente', 'crit'], sin_evidencia: ['Sin evidencia', 'gris'],
  error: ['No se pudo revisar', 'crit'], pendiente: ['Revisando…', 'gris'],
}
const SOURCE: Record<string, string> = { codigo: 'cita el código', palabras: 'palabras de los criterios', vinculado: 'commit o PR vinculado' }
const FILTERS = [['todas', 'Todas'], ['no_hecho', 'No hechas'], ['cumple', 'Hechas'], ['sin_revisar', 'Sin revisar por una persona'], ['desacuerdo', 'No de acuerdo']] as const
const n = (v: number) => v.toLocaleString('es-PE')
const plural = (c: number, one: string, many: string) => `${c} ${c === 1 ? one : many}`

export function KitCard({ data, onStarted, picker, estimateBox }: { data: Data; onStarted: Started; picker: (p: PickerProps) => ReactNode; estimateBox: (e: KitEstimate, what: string) => ReactNode }) {
  const { project } = useProject()
  const versions = data.kit?.versions ?? []
  const [chosen, setChosen] = useState<string[]>(versions)
  const [reviewers, setReviewers] = useState<number[]>(() => defaultReviewers(data))
  const [estimate, setEstimate] = useState<KitEstimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const scope = { versions: chosen.length === versions.length ? [] : chosen, reviewers }
  const disabled = !data.can.progress || !data.ai.ready || busy || (versions.length > 0 && chosen.length === 0)

  async function calc() {
    setBusy(true); setError(null); setEstimate(null)
    try { setEstimate((await api.post<{ data: KitEstimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'kit', scope })).data.data) } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'kit', scope, confirm: true })).data
      setEstimate(null)
      await onStarted(r.message, r.data.id)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }

  if (!data.kit?.stories) {
    return <Card title="Avance del kit"><p className="muted">El proyecto no tiene historias de un kit. Impórtalas en <Link to={`/proyectos/${project.key}/importar-kit`}>Importar kit</Link>.</p></Card>
  }
  return (
    <Card title="Avance del kit">
      <p className="muted vf-help">
        ¿Cuánto del kit está programado? Revisa cada historia vigente ({n(data.kit.stories)}) contra el código. Primero se busca la evidencia sin IA; una historia sin evidencia no gasta IA, y si sus archivos no cambiaron desde el avance anterior se reusa su veredicto.
      </p>
      {data.kit.runner
        ? <Notice tone="info">Un runner de código busca en el repositorio los archivos que citan el código de cada historia (ENT-01) y los que tienen las palabras de sus criterios.</Notice>
        : <Notice tone="info">No hay un runner de código 1.2.0 en línea: la evidencia sale solo de los commits y pull requests vinculados a cada historia por su código.</Notice>}
      {versions.length > 0 && (
        <fieldset className="vf-folders">
          <legend>Versiones del kit</legend>
          {versions.map((v) => (
            <label key={v}><input type="checkbox" checked={chosen.includes(v)} onChange={(e) => { setChosen(e.target.checked ? [...chosen, v] : chosen.filter((x) => x !== v)); setEstimate(null) }} /> {v}</label>
          ))}
        </fieldset>
      )}
      {picker({ reviewers: data.ai.reviewers ?? [], selected: reviewers, onChange: (ids) => { setReviewers(ids); setEstimate(null) } })}
      {estimate && (
        <>
          {estimateBox(estimate, `${plural(estimate.stories, 'historia', 'historias')}: ${estimate.candidates} con evidencia posible para revisar con IA${estimate.evidence === 'enlaces' ? ` (las que tienen código vinculado)` : ''}.`)}
          {estimate.main && <Notice tone="info">La IA del supervisor es del mismo proveedor que la del programador: el trabajo principal lo hace «{estimate.main.name}».</Notice>}
          {!estimate.independent && <Notice>No hay ninguna IA independiente: el resultado dirá «Revisión no independiente» (RN-233).</Notice>}
        </>
      )}
      {error && <Notice>{error}</Notice>}
      {!data.can.progress && <p className="muted vf-help">Lo corren el líder, QA, Seguridad o quien aprueba entregas.</p>}
      <div className="vf-actions">
        {!estimate ? <Button disabled={disabled} onClick={() => void calc()}>Calcular costo</Button>
          : <><Button onClick={() => setEstimate(null)}>Cancelar</Button><Button variant="primary" disabled={disabled || estimate.stories === 0} onClick={() => void start()}>Correr el avance del kit</Button></>}
      </div>
    </Card>
  )
}

export function KitResult({ d: detail, canManage, onAct }: { d: Run & { items: unknown[]; kit?: KitSummary | null }; canManage: boolean; onAct: (url: string, body?: object) => Promise<void> }) {
  const { project } = useProject()
  const d = detail as KitDetail
  const [filter, setFilter] = useState<(typeof FILTERS)[number][0]>('todas')
  const [disagree, setDisagree] = useState<{ id: number; note: string } | null>(null)
  const [copied, setCopied] = useState<string | null>(null)
  const [byEpic, setByEpic] = useState(false)
  const k = d.kit
  const done = d.status === 'terminado'
  const items = d.items.filter((i) => {
    if (filter === 'no_hecho') return ['parcial', 'no_visto', 'sin_evidencia'].includes(i.verdict)
    if (filter === 'cumple') return i.verdict === 'cumple'
    if (filter === 'sin_revisar') return !i.agreement
    if (filter === 'desacuerdo') return i.agreement === 'desacuerdo'
    return true
  })
  const base = `/proyectos/${project.key}/verificacion-ia`

  async function copy() {
    if (!k) return
    try { await navigator.clipboard.writeText(k.pending_markdown); setCopied('Pendientes copiados: pégalos en Claude Code.') } catch { setCopied('No se pudo copiar: selecciona el texto de abajo.') }
  }

  return (
    <div className="kit-result">
      {k && (
        <>
          <div className="kit-head">
            <div className="kit-pct" aria-label={`${k.total.pct} % de las historias hechas`}><b>{k.total.pct} %</b><span>hecho</span></div>
            <div className="kit-counts">
              <span>{plural(k.total.stories, 'historia', 'historias')}</span>
              {(['cumple', 'parcial', 'no_visto', 'sin_evidencia', 'error'] as const).map((v) => k.total[v] > 0 && <Chip key={v} tone={KIT_VERDICT[v][1]}>{k.total[v]} · {KIT_VERDICT[v][0]}</Chip>)}
              {k.reused > 0 && <span className="muted">{plural(k.reused, 'historia reusó', 'historias reusaron')} el veredicto anterior (sus archivos no cambiaron)</span>}
              <span className="muted">Revisadas por una persona: {k.agreement.de_acuerdo} de acuerdo · {k.agreement.desacuerdo} no de acuerdo · {n(k.cost.tokens)} tokens{k.cost.usd !== null ? ` · US$ ${k.cost.usd.toFixed(2)}` : ''}</span>
            </div>
          </div>
          <div className="kit-actions">
            {done ? (
              <>
                <a className="btn s" href={`/api${base}/${d.id}/informe.xlsx`} download>Descargar Excel</a>
                <a className="btn s" href={`/api${base}/${d.id}/informe.pdf`} download>Descargar PDF</a>
                <Button small variant="primary" onClick={() => void copy()}>Copiar pendientes para el programador</Button>
              </>
            ) : <span className="muted">El informe y los pendientes se pueden sacar cuando termina.</span>}
          </div>
          {copied && <Notice tone="info">{copied}</Notice>}
          {k.reports.length > 0 && <p className="muted kit-hash">Último PDF: SHA-256 {k.reports[k.reports.length - 1].sha256.slice(0, 16)}… ({k.reports[k.reports.length - 1].by})</p>}
          <div className="kit-table-head">
            <h3 className="vf-sub">{byEpic ? 'Por épica' : 'Por versión'}</h3>
            <Button small onClick={() => setByEpic(!byEpic)}>{byEpic ? 'Ver por versión' : 'Ver por épica'}</Button>
          </div>
          <div className="tf-table-wrap">
            <table className="t">
              <thead><tr><th>{byEpic ? 'Épica' : 'Versión'}</th><th>Historias</th><th>Hecho</th><th>Parcial</th><th>Pendiente</th><th>Sin evidencia</th><th>% hecho</th></tr></thead>
              <tbody>
                {(byEpic ? k.by_epic : k.by_version).map((r) => (
                  <tr key={r.name}><td>{r.name}</td><td>{r.stories}</td><td>{r.cumple}</td><td>{r.parcial}</td><td>{r.no_visto}</td><td>{r.sin_evidencia}</td><td><span className="kit-bar"><i style={{ width: `${r.pct}%` }} /></span> {r.pct} %</td></tr>
                ))}
              </tbody>
            </table>
          </div>
          {k.comparison.previous && (k.comparison.up.length > 0 || k.comparison.down.length > 0) && (
            <p className="kit-compare">
              Contra el avance anterior: {k.comparison.up.map((c) => <span key={`u${c.code}`} className="kit-up">▲ {c.code} ({c.from} → {c.to})</span>)}
              {k.comparison.down.map((c) => <span key={`d${c.code}`} className="kit-down">▼ {c.code} ({c.from} → {c.to})</span>)}
            </p>
          )}
        </>
      )}

      <div className="qf" role="group" aria-label="Filtrar historias">
        {FILTERS.map(([key, label]) => <button key={key} type="button" className={`btn s${filter === key ? ' on' : ''}`} aria-pressed={filter === key} onClick={() => setFilter(key)}>{label}</button>)}
      </div>
      <div className="vf-items">
        {items.length === 0 && <p className="muted">No hay historias con este filtro.</p>}
        {items.map((i) => (
          <article key={i.id} className="vf-item">
            <header>
              <span>
                <b>{i.code}</b>{' '}
                {i.issue ? <Link to={`/proyectos/${project.key}/incidencias/${i.issue.number}`}>{i.issue.title}</Link> : 'Historia borrada'}
                <span className="muted kit-where">{[i.version && `versión ${i.version}`, i.epic].filter(Boolean).join(' · ')}{i.issue?.status ? ` · estado: ${i.issue.status}` : ''}</span>
              </span>
              <span className="kit-chips">
                <Chip tone={KIT_VERDICT[i.verdict]?.[1] ?? 'gris'}>{KIT_VERDICT[i.verdict]?.[0] ?? i.verdict}</Chip>
                {i.reused && <Chip tone="gris">Veredicto anterior</Chip>}
              </span>
            </header>
            {i.missing && i.verdict !== 'cumple' && <p className="kit-missing"><b>Qué falta:</b> {i.missing}</p>}
            {i.criteria.length > 0 && (
              <ul className="vf-criteria">
                {i.criteria.map((c, x) => (
                  <li key={c.id ?? x} className={c.met ? 'ok' : 'no'}>
                    <span aria-hidden="true">{c.met ? '✓' : '✗'}</span>
                    <div>
                      <b>{c.text}</b>
                      <span className="muted">{c.evidence}{c.file ? ` (${c.file}${c.line ? `:${c.line}` : ''})` : ''}</span>
                      {c.votes && <span className="muted kit-votes">{Object.entries(c.votes).map(([who, yes]) => `${who}: ${yes ? 'sí' : 'no'}`).join(' · ')}</span>}
                    </div>
                  </li>
                ))}
              </ul>
            )}
            {i.evidence_files.length > 0 && (
              <details className="kit-files"><summary>{plural(i.evidence_files.length, 'archivo revisado', 'archivos revisados')}</summary>
                <ul>{i.evidence_files.map((f) => <li key={f.path}><code>{f.path}</code> <span className="muted">({SOURCE[f.source] ?? f.source})</span></li>)}</ul>
              </details>
            )}
            {i.note && <p className="muted vf-note">{i.note}</p>}
            <footer>
              {i.agreement ? (
                <Chip tone={i.agreement === 'de_acuerdo' ? 'ok' : 'media'}>{i.agreement === 'de_acuerdo' ? 'De acuerdo' : `No de acuerdo: ${i.agreement_note ?? ''}`}</Chip>
              ) : canManage && !['pendiente', 'error'].includes(i.verdict) && (
                disagree?.id === i.id ? (
                  <span className="kit-disagree">
                    <textarea className="in" rows={2} aria-label="Por qué no estás de acuerdo" placeholder="Por ejemplo: el criterio 3 está en KitImporter.php" value={disagree.note} onChange={(e) => setDisagree({ id: i.id, note: e.target.value })} />
                    <Button small onClick={() => setDisagree(null)}>Cancelar</Button>
                    <Button small variant="primary" disabled={disagree.note.trim().length < 5} onClick={() => void onAct(`${base}/items/${i.id}/acuerdo`, { agreement: 'desacuerdo', note: disagree.note }).then(() => setDisagree(null))}>Guardar «No de acuerdo»</Button>
                  </span>
                ) : (
                  <>
                    <Button small onClick={() => void onAct(`${base}/items/${i.id}/acuerdo`, { agreement: 'de_acuerdo' })}>De acuerdo</Button>
                    <Button small onClick={() => setDisagree({ id: i.id, note: '' })}>No de acuerdo</Button>
                  </>
                )
              )}
              {canManage && i.issue?.done && i.verdict !== 'cumple' && i.review === 'pendiente' && (
                <Button small onClick={() => void onAct(`${base}/items/${i.id}/revision`, { action: 'reabrir' })}>Reabrir la incidencia</Button>
              )}
              {i.review === 'reabierta' && <Chip tone="media">Incidencia reabierta</Chip>}
            </footer>
          </article>
        ))}
      </div>
      {k && done && (
        <details className="kit-md"><summary>Ver el texto de pendientes</summary><pre>{k.pending_markdown}</pre></details>
      )}
    </div>
  )
}
