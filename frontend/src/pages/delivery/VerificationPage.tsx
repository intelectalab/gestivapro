import { useEffect, useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Tabs, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { MODE_LABEL, type CrossMode } from '../ai/modelCost'
import { ProjectShell } from '../projects/ProjectRoute'
import { ProposeFixButton } from '../projects/AiFixesPage'
import { AiSchedulePanel } from './AiSchedulePanel'
import { KitCard, KitResult, type KitSummary } from './KitProgressPanel'
import { RunActions } from './RunActions'
import './verification.css'

type Kind = 'avance' | 'completa' | 'hallazgos' | 'kit'
type Focus = 'codigo' | 'pantallas'
type Opinion = 'real' | 'falso_positivo' | 'dudoso'
type Consensus = 'confirmada' | 'rechazada' | 'empate' | 'sin_revisar'
type Verdict = 'confirma' | 'rechaza' | 'no_se_puede'
/** S47 (IAJ-01): «excluded» = misma IA que la del programador (no se puede elegir) y su motivo. */
type Reviewer = { id: number; name: string; provider: string | null; model: string | null; excluded?: boolean; reason?: string | null }
type AiRef = { name: string; provider: string | null; model: string | null }
/** S42: tokens y costo de cada IA en la estimación (y en el resumen de la corrida). */
type ByAi = AiRef & { input_tokens: number; output_tokens: number; tokens: number; price_in: number | null; price_out: number | null; usd: number | null }
export type Run = {
  /** S45-2: tanda de una revisión en varias corridas. */
  batch?: { index: number; total: number; skipped: number } | null
  /** En cuántos PDF sale el resultado. */
  pdf_files?: number
  /** D-TAR: lo gastado hasta ahora y las partes ya enviadas a la IA. */
  spent_usd?: number | null; sending?: number
  id: number; kind: Kind; cross?: boolean; status: string; estimate_tokens: number; estimate_usd: number | null; parts_total: number; parts_done: number
  tokens_used: number; commit: string | null; error: string | null; by: string | null; created_at: string | null; finished_at: string | null
  scope?: ({ focus?: Focus | null } & Partial<Options>) | null
  /** S47 (IAJ-01, RN-233): si fue independiente y qué otra IA hizo el trabajo principal. S47 (KIT-04): de dónde salió la evidencia. */
  independent?: boolean | null
  main?: Reviewer | null
  evidence?: 'runner' | 'enlaces' | null
  summary: {
    verdicts: Record<string, number>; findings: Record<string, number>; part_errors: string[]; provider: string | null; model: string | null
    opinions?: Partial<Record<Opinion, number>>; consensus?: Partial<Record<Consensus, number>>; reviewers?: Reviewer[]
    mode?: CrossMode; by_ai?: ByAi[]
    /** S49 (IAJ-02): perfil con el que corrió y las IA que se saltaron por ser la del programador. */
    profile?: { name: string; skipped: { name: string }[] } | null
  }
}
type Criterion = { id?: number; text?: string; met?: boolean; status?: string; evidence: string; file: string | null; line?: number | null }
type Item = { id: number; verdict: string; criteria: Criterion[]; note: string | null; review: string; issue: { number: number; key: string; title: string; status: string | null; done: boolean } | null }
type Finding = {
  id: number; part: number; kind: string; severity: string; certainty: string; requirement: string | null; file: string | null; line: number | null; evidence: string; reproduction: string | null; suggested_test: string | null; status: string; decision_note: string | null; issue_id: number | null; case_id: number | null
  /** S38: en la revisión de hallazgos, el hallazgo revisado y lo que opinó la IA principal. */
  finding_id?: number | null; ai_verdict?: Opinion | null
  /** S39: lo que dijo cada una de las otras IA y el resultado de la votación. S42: en paralelo, cada IA da su propio veredicto (opinion). */
  opinions?: (AiRef & { verdict: Verdict; evidence: string; opinion?: Opinion | null })[]
  /** S42: en paralelo, qué IA lo encontraron. */
  found_by?: AiRef[]
  votes?: Partial<Record<Verdict, number>>; consensus?: Consensus | null
  finding?: { id: number; title: string; status: string; severity: string } | null
}
type Detail = Run & { items: Item[]; findings: Finding[]; job: { id: number; status: string; error: string | null; log: string[] } | null; kit?: KitSummary | null }
export type Data = {
  runs: Run[]
  versions: { id: number; name: string; status: string }[]
  sprints: { id: number; name: string; status: string }[]
  assets: { id: number; name: string; kind: string }[]
  ai: { ready: boolean; provider: string | null; model: string | null; reviewers?: Reviewer[]; generators?: string[]; main_excluded?: boolean; rules?: ReviewerRules }
  kit?: { stories: number; versions: string[]; runner: boolean }
  open_findings?: Partial<Record<Severity, number>>
  can: { progress: boolean; full: boolean; findings?: boolean; triage?: boolean }
}
type Severity = 'critica' | 'alta' | 'media' | 'baja'
type Estimate = { tokens: number; usd: number | null; month_used: number; month_cap: number; parts: number; issues?: number; with_code?: number; without_code?: number; files?: number; too_big?: boolean; folders?: { folder: string; parts: number }[]; subfolders?: Record<string, { folder: string; parts: number }[]>; over_limit?: boolean; secondary?: Record<string, number>; unchanged?: number; detected?: string[]; needs_folders?: boolean; findings?: number; open?: number; reviewed?: number; left?: number; reviewers?: number; mode?: CrossMode; by_ai?: ByAi[] }
/** D-GRA: qué archivos entran (solo código importante, solo lo que cambió), partes grandes y modo económico. */
type Options = { all_files: boolean; changed_only: boolean; large: boolean; economic: boolean }
type Tab = 'codigo' | 'ciberseguridad' | 'pantallas' | 'avance' | 'kit' | 'perfiles'
export type Started = (message: string, id: number) => Promise<void>

const MAX_REVIEWERS = 6
/** D-OIA-1 y D-OIA-2: mínimo y máximo de otras IA por análisis y las marcadas de fábrica, según el Administrador. */
export type ReviewerRules = { min_per_run: number; max_per_run: number; defaults: number[] }

/** Las otras IA marcadas de fábrica que este proyecto puede usar (sin las del proveedor del programador). */
export function defaultReviewers(data: Data): number[] {
  const usable = new Set((data.ai.reviewers ?? []).filter((r) => !r.excluded).map((r) => r.id))
  return (data.ai.rules?.defaults ?? []).filter((id) => usable.has(id)).slice(0, data.ai.rules?.max_per_run ?? MAX_REVIEWERS)
}
const VERDICT: Record<string, [string, ChipTone]> = {
  cumple: ['Cumple', 'ok'], parcial: ['Cumple en parte', 'media'], no_visto: ['No se ve en el código', 'crit'], sin_codigo: ['Sin código vinculado', 'gris'],
  sin_evidencia: ['Sin evidencia', 'gris'], error: ['No se pudo revisar', 'crit'], pendiente: ['Revisando…', 'gris'], cubierto: ['Cubierto', 'ok'], no_encontrado: ['No encontrado', 'crit'],
}
export const STATUS: Record<string, [string, ChipTone]> = { pausado: ['En pausa', 'media'], en_tope: ['Detenida por tope', 'alta'], en_cola: ['En cola', 'gris'], corriendo: ['Revisando', 'lila'], terminado: ['Terminada', 'ok'], fallo: ['Falló', 'crit'], cancelado: ['Detenida', 'gris'] }
const SEVERITY: Record<string, ChipTone> = { critica: 'crit', alta: 'alta', media: 'media', baja: 'baja' }
const SEVERITIES: [Severity, string][] = [['critica', 'Crítica'], ['alta', 'Alta'], ['media', 'Media'], ['baja', 'Baja']]
const SEV_LABEL: Record<string, string> = Object.fromEntries(SEVERITIES)
const TABS: { key: Tab; label: string }[] = [{ key: 'codigo', label: 'Código' }, { key: 'ciberseguridad', label: 'Ciberseguridad' }, { key: 'pantallas', label: 'Pantallas' }, { key: 'avance', label: 'Avance' }, { key: 'kit', label: 'Avance del kit' }, { key: 'perfiles', label: 'Perfiles y programación' }]
const OPINION: Record<Opinion, [string, ChipTone]> = { real: ['Real', 'alta'], falso_positivo: ['Falso positivo', 'gris'], dudoso: ['Dudoso', 'media'] }
const OPINION_COUNT: [Opinion, string, string][] = [['real', 'real', 'reales'], ['falso_positivo', 'falso positivo', 'falsos positivos'], ['dudoso', 'dudoso', 'dudosos']]
const VOTE: Record<Verdict, [string, ChipTone]> = { confirma: ['Confirma', 'lila'], rechaza: ['Rechaza', 'gris'], no_se_puede: ['No se puede saber', 'gris'] }
const CONSENSUS_TONE: Record<Consensus, ChipTone> = { confirmada: 'lila', rechazada: 'media', empate: 'baja', sin_revisar: 'gris' }
const CONSENSUS_COUNT: Record<Consensus, [string, string]> = {
  confirmada: ['confirmada por la mayoría', 'confirmadas por la mayoría'], rechazada: ['rechazada por la mayoría', 'rechazadas por la mayoría'],
  empate: ['empate', 'empates'], sin_revisar: ['sin opinión de las otras IA', 'sin opinión de las otras IA'],
}
const FINDING_STATUS: Record<string, string> = { nuevo: 'nuevo', en_correccion: 'en corrección', corregido: 'corregido', cerrado: 'cerrado', falso_positivo: 'falso positivo', riesgo_aceptado: 'riesgo aceptado' }
const who = (p: { name?: string; provider?: string | null; model?: string | null } | null | undefined) => [p?.name ?? p?.provider, p?.model].filter(Boolean).join(' · ')
const n = (v: number) => v.toLocaleString('es-PE')
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '')
const plural = (c: number, one: string, many: string) => `${c} ${c === 1 ? one : many}`

/** El resultado se baja en PDF cuando terminó o se detuvo por el tope; el avance del kit tiene su propio informe. */
export function canDownloadRun(r: { kind: Kind; status: string; summary?: { findings?: Record<string, number> } }): boolean {
  // Uno detenido se baja si alcanzó a dejar observaciones.
  const partial = r.status === 'cancelado' && Object.values(r.summary?.findings ?? {}).some((c) => c > 0)
  return r.kind !== 'kit' && (['terminado', 'en_tope'].includes(r.status) || partial)
}

export const runPdfUrl = (projectKey: string, id: number) => `/api/proyectos/${projectKey}/verificacion-ia/${id}/resultado.pdf`

/** Un botón «PDF» o, si el resultado pasa de 1000 filas, uno por archivo. */
export function PdfLinks({ url, files = 1, what }: { url: string; files?: number; what: string }) {
  if (files <= 1) return <a className="btn s" href={url} download aria-label={`Descargar el PDF ${what}`}>PDF</a>
  return Array.from({ length: files }, (_, i) => (
    <a key={i} className="btn s" href={`${url}?parte=${i + 1}`} download aria-label={`Descargar el PDF ${i + 1} de ${files} ${what}`}>PDF {i + 1} de {files}</a>
  ))
}

/** Nombre del análisis según el tipo de corrida: «Código», «Pantallas», «Ciberseguridad» o «Avance». */
export function analysisName(r: { kind: Kind; scope?: { focus?: Focus | null } | null }): string {
  if (r.kind === 'avance') return 'Avance'
  if (r.kind === 'kit') return 'Avance del kit'
  if (r.kind === 'hallazgos') return 'Ciberseguridad'
  return r.scope?.focus === 'pantallas' ? 'Pantallas' : 'Código'
}

/** «Empate», «La mayoría confirma (2 de 3)»… a partir de los votos de las otras IA. */
function consensusLabel(consensus: Consensus, votes: Partial<Record<Verdict, number>> | undefined): string {
  const total = (votes?.confirma ?? 0) + (votes?.rechaza ?? 0) + (votes?.no_se_puede ?? 0)
  if (consensus === 'confirmada') return `La mayoría confirma (${votes?.confirma ?? 0} de ${total})`
  if (consensus === 'rechazada') return `La mayoría rechaza (${votes?.rechaza ?? 0} de ${total})`
  if (consensus === 'empate') return 'Empate'
  return 'Sin opinión de las otras IA'
}

/** «3 reales · 1 falso positivo · 2 confirmadas por la mayoría» para la lista de corridas. */
export function runSummary(r: Run): string {
  const parts: string[] = []
  for (const [k, one, many] of OPINION_COUNT) {
    const c = r.summary.opinions?.[k]
    if (c) parts.push(plural(c, one, many))
  }
  for (const k of ['confirmada', 'rechazada', 'empate'] as Consensus[]) {
    const c = r.summary.consensus?.[k]
    if (c) parts.push(plural(c, CONSENSUS_COUNT[k][0], CONSENSUS_COUNT[k][1]))
  }
  return parts.join(' · ')
}

/**
 * S37 · Proyecto › Análisis con IA (antes «Verificación IA»): ¿lo terminado está en el código? y revisión del repositorio.
 * S38: revisión de los hallazgos abiertos. S39: pestañas Código, Ciberseguridad, Pantallas y Avance, y otras IA. S42: modo en paralelo.
 */
export function VerificationPage() {
  const { project, can } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/verificacion-ia`)
  const [params, setParams] = useSearchParams()
  const asked = params.get('tab') as Tab | null
  const [open, setOpen] = useState<number | null>(() => Number(params.get('corrida')) || null)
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
    return <ProjectShell title="Análisis con IA"><EmptyState title="Tu rol no ve el código del proyecto">El análisis con IA cita código: lo ven quienes tienen «Ver código y ciclo».</EmptyState></ProjectShell>
  }

  const tabs = TABS.filter((t) => (t.key !== 'ciberseguridad' || d?.can.findings) && (t.key !== 'kit' || (d?.kit?.stories ?? 0) > 0 || asked === 'kit'))
  const fallback: Tab = d?.can.full ? 'codigo' : d?.can.findings ? 'ciberseguridad' : d?.can.progress ? 'avance' : 'codigo'
  const tab: Tab = asked && tabs.some((t) => t.key === asked) ? asked : fallback
  const started: Started = async (m, id) => { setToast(m); await page.reload(); setOpen(id) }

  return (
    <ProjectShell title="Análisis con IA" tabs={d ? <Tabs items={tabs} current={tab} onChange={(k) => setParams(k === fallback ? {} : { tab: k }, { replace: true })} /> : undefined}>
      <p className="muted vf-intro">La IA revisa el código, los hallazgos de ciberseguridad, las pantallas y lo programado. Solo observa: nada cambia el estado de una incidencia o de un hallazgo hasta que una persona lo decide. Antes de correr se muestra cuánto costará.</p>
      <LoadState loading={!d && !page.error} error={page.error} onRetry={() => void page.reload()} />
      {d && (
        <>
          {d.ai.main_excluded && (
            <Notice tone="info">La IA del supervisor es del mismo proveedor que la IA con la que programa el equipo: en los análisis, la primera «otra IA» independiente hace el trabajo principal. Si no hay ninguna, el resultado dirá «Revisión no independiente».</Notice>
          )}
          {!d.ai.ready && (
            <Notice tone="info">La IA del supervisor no está activa o falta aceptar su política de datos. La activa el Administrador en <Link to="/configuracion/asistente-ia">Configuración › IA</Link>.</Notice>
          )}
          <div className="vf-tab">
            {tab === 'codigo' && <FullCard key="codigo" focus="codigo" data={d} onStarted={started} />}
            {tab === 'pantallas' && <FullCard key="pantallas" focus="pantallas" data={d} onStarted={started} />}
            {tab === 'ciberseguridad' && <FindingsCard data={d} onStarted={started} />}
            {tab === 'avance' && <ProgressCard data={d} onStarted={started} />}
            {tab === 'perfiles' && <AiSchedulePanel projectKey={project.key} onStarted={started} />}
            {tab === 'kit' && <KitCard data={d} onStarted={started} picker={(p) => <ReviewerPicker {...p} mode="paralelo" onMode={() => undefined} parallelOnly rules={d.ai.rules} />} estimateBox={(e, what) => <EstimateBox e={e} what={what} />} />}
          </div>
          <Card title="Corridas">
            {d.runs.length === 0 ? <p className="muted">Todavía no se corrió ningún análisis.</p> : (
              <div className="tf-table-wrap">
                <table className="t">
                  <thead><tr><th>Fecha</th><th>Análisis</th><th>Estado</th><th>Avance</th><th>Tokens</th><th>Pedida por</th><th /></tr></thead>
                  <tbody>
                    {d.runs.map((r) => {
                      const revs = r.summary.reviewers?.length ?? 0
                      const sum = runSummary(r)
                      return (
                        <tr key={r.id} className={open === r.id ? 'vf-selected' : ''}>
                          <td>{when(r.created_at)}</td>
                          <td>
                            {analysisName(r)}{revs ? <span className="muted"> · con {plural(revs, 'otra IA', 'otras IA')}{r.summary.mode === 'paralelo' ? ' · en paralelo' : ''}</span> : null}
                            {r.kind === 'completa' && r.scope?.changed_only && <span className="muted"> · solo lo que cambió</span>}
                            {r.kind === 'completa' && r.scope?.economic && <span className="muted"> · modo económico</span>}
                            {r.batch && <span className="muted"> · tanda {r.batch.index} de {r.batch.total}</span>}
                            {r.summary.profile && <span className="muted"> · perfil «{r.summary.profile.name}»{r.summary.profile.skipped.length > 0 ? ` (se saltó ${r.summary.profile.skipped.map((x) => x.name).join(', ')})` : ''}</span>}
                            {sum && <div className="muted vf-run-sum">{sum}</div>}
                          </td>
                          <td><Chip tone={STATUS[r.status]?.[1] ?? 'gris'}>{STATUS[r.status]?.[0] ?? r.status}</Chip></td>
                          <td>{r.parts_total ? `${r.parts_done} de ${r.parts_total}` : '—'}</td>
                          <td>{n(r.tokens_used)} <span className="muted">/ {n(r.estimate_tokens)} est.</span></td>
                          <td>{r.by ?? '—'}</td>
                          <td>
                            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                              <Button small onClick={() => setOpen(open === r.id ? null : r.id)}>{open === r.id ? 'Ocultar' : 'Ver resultado'}</Button>
                              {canDownloadRun(r) && <PdfLinks url={runPdfUrl(project.key, r.id)} files={r.pdf_files} what={`del análisis ${r.id}`} />}
                              <RunActions run={r} can={d.can} onDone={async (m) => { setToast(m); await page.reload() }} onDeleted={() => setOpen((o) => (o === r.id ? null : o))} />
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
          {open && <RunDetail key={`${open}-${d.runs.find((r) => r.id === open)?.status}`} id={open} can={d.can} onChanged={(m) => { setToast(m); void page.reload() }} />}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function EstimateBox({ e, what }: { e: Estimate; what: string }) {
  const after = e.month_used + e.tokens
  const revs = e.reviewers
  const byAi = e.by_ai ?? []
  return (
    <div className="vf-estimate" role="status">
      <b>{what}</b>
      {revs !== undefined && <span>{revs ? `En total ${revs + 1} IA: 1 principal + ${plural(revs, 'otra', 'otras')}${e.mode === 'paralelo' ? ', en paralelo' : ''}.` : 'Solo la IA principal, sin otras IA.'}</span>}
      <span>Unos <b>{n(e.tokens)}</b> tokens{e.usd !== null ? <> · cerca de <b>US$ {e.usd.toFixed(2)}</b></> : null}{revs ? ', sumando todas las IA' : ''}.</span>
      {byAi.length > 1 && (
        <div className="tf-table-wrap">
          <table className="t vf-by-ai" aria-label="Costo por IA">
            <thead><tr><th>IA</th><th>Modelo</th><th>Tokens</th><th>Costo</th></tr></thead>
            <tbody>
              {byAi.map((a, k) => (
                <tr key={k}>
                  <td>{a.name}</td>
                  <td>{[a.provider, a.model].filter(Boolean).join(' · ') || '—'}</td>
                  <td>{n(a.tokens)} <span className="muted">({n(a.input_tokens)} entrada · {n(a.output_tokens)} salida)</span></td>
                  <td>{a.usd !== null ? `US$ ${a.usd.toFixed(2)}` : <span className="muted">sin precio</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {e.month_cap > 0 && <span className="muted">Este mes van {n(e.month_used)} de {n(e.month_cap)} tokens; con esta corrida quedarían {n(after)} ({Math.round((100 * after) / e.month_cap)} %).</span>}
      {e.usd === null && <span className="muted">Para ver el costo en dólares, el Administrador puede poner el precio de cada modelo en Configuración › IA.</span>}
    </div>
  )
}

/** S39 y S42: las otras IA que se usan en este análisis (hasta 6) y cómo trabajan: revisión o en paralelo. */
function ReviewerPicker({ reviewers, selected, onChange, mode, onMode, parallelOnly, rules }: { reviewers: Reviewer[]; selected: number[]; onChange: (ids: number[]) => void; mode: CrossMode; onMode: (m: CrossMode) => void; parallelOnly?: boolean; rules?: ReviewerRules }) {
  const max = rules?.max_per_run ?? MAX_REVIEWERS
  const min = rules?.min_per_run ?? 0
  const full = selected.length >= max
  const usable = reviewers.filter((r) => !r.excluded).length
  const parallel = mode === 'paralelo' && selected.length > 0
  return (
    <fieldset className="vf-folders vf-reviewers">
      <legend>{min > 0 ? `Otras IA (al menos ${min})` : 'Otras IA (opcional)'}</legend>
      {reviewers.length === 0 ? <span className="muted">No hay otras IA. Las agrega el Administrador en Configuración › IA › Otras IA.</span> : (
        <>
          {reviewers.map((r) => {
            const on = selected.includes(r.id)
            return (
              <label key={r.id} className={r.excluded ? 'vf-excluded' : undefined}>
                <input type="checkbox" checked={on && !r.excluded} disabled={r.excluded || (!on && full)} onChange={() => onChange(on ? selected.filter((x) => x !== r.id) : [...selected, r.id])} /> {r.name}
                {r.model || r.provider ? <span className="muted">({[r.provider, r.model].filter(Boolean).join(' · ')})</span> : null}
                {r.excluded && r.reason && <span className="vf-excluded-why">{r.reason}</span>}
              </label>
            )
          })}
          {selected.length > 0 && !parallelOnly && (
            <div className="vf-mode vf-full" role="radiogroup" aria-label="Cómo trabajan las IA">
              {(['revision', 'paralelo'] as CrossMode[]).map((k) => (
                <label key={k}><input type="radio" name="vf-cross-mode" checked={mode === k} onChange={() => onMode(k)} /> {MODE_LABEL[k]}</label>
              ))}
            </div>
          )}
          <span className="muted vf-help vf-full">
            {parallelOnly
              ? 'Cada IA evalúa cada historia por su cuenta y un criterio queda cumplido si lo ve la mayoría.'
              : parallel
              ? 'En paralelo, cada IA analiza el mismo material por su cuenta; lo repetido se junta y cada IA vota lo que encontraron las demás.'
              : 'Cada IA mira lo que encontró la IA principal con el mismo material y dice si lo confirma o lo rechaza.'}
            {' '}Gasta más tokens: el cálculo ya lo incluye.{full ? ` Máximo ${max} por análisis.` : ''}
          </span>
          {min > 0 && selected.length < min && (
            <span className="vf-min vf-full" role="status">
              {usable < min
                ? `El Administrador pide al menos ${min} otras IA y este proyecto tiene ${usable}: pídele que agregue más o que baje el mínimo.`
                : `El Administrador pide al menos ${min} otras IA en cada análisis: marca ${min - selected.length} más.`}
            </span>
          )}
        </>
      )}
    </fieldset>
  )
}

function ProgressCard({ data, onStarted }: { data: Data; onStarted: Started }) {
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
        <EstimateBox e={{ ...estimate, reviewers: undefined }} what={`${estimate.issues} terminadas: ${estimate.with_code} con código, ${estimate.without_code} sin código vinculado.`} />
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

/** Revisión del repositorio: «Código» (todo, contra requisitos y reglas de seguridad) o «Pantallas» (solo el código de las pantallas). */
export function FullCard({ focus, data, onStarted, assetId }: { focus: Focus; data: Data; onStarted: Started; assetId?: number }) {
  const { project } = useProject()
  const screens = focus === 'pantallas'
  const first = data.assets.find((a) => a.id === assetId) ?? data.assets[0]
  const [asset, setAsset] = useState(first ? String(first.id) : '')
  const [note, setNote] = useState('')
  const [folders, setFolders] = useState<string[]>([])
  const [options, setOptions] = useState<Options>({ all_files: false, changed_only: true, large: false, economic: false })
  // Carpetas abiertas o cerradas a mano; las demás empiezan abiertas si pasan de 40 partes.
  const [opened, setOpened] = useState<Record<string, boolean>>({})
  const [reviewers, setReviewers] = useState<number[]>(() => defaultReviewers(data))
  const [mode, setMode] = useState<CrossMode>('revision')
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const disabled = !data.can.full || !data.ai.ready || !asset || busy
  const scope = (chosen: string[], opts: Options) => ({ asset_id: Number(asset), folders: chosen, focus, reviewers, mode: reviewers.length ? mode : 'revision', note: note.trim() || undefined, ...opts })
  // El modo económico usa los lotes de Anthropic: solo con Claude de principal y sin otras IA.
  const canEconomic = data.ai.provider === 'anthropic' && !data.ai.main_excluded && reviewers.length === 0

  async function calc(chosen = folders, opts = options) {
    setBusy(true); setError(null)
    try {
      const e = (await api.post<{ data: Estimate }>(`/proyectos/${project.key}/verificacion-ia/estimar`, { kind: 'completa', scope: scope(chosen, opts) })).data.data
      // En «Pantallas», sin carpetas elegidas el servidor busca las que tienen pantallas; se pueden cambiar.
      if (e.detected?.length) {
        setFolders(e.detected)
        // Se abren las carpetas que las contienen para que se vean marcadas.
        setOpened(Object.fromEntries(e.detected.flatMap((f) => f.split('/').slice(0, -1).map((_, i, dirs) => [dirs.slice(0, i + 1).join('/'), true]))))
      }
      setEstimate(e)
    } catch (e) { setError(readError(e).message); setEstimate(null) } finally { setBusy(false) }
  }
  async function start() {
    setBusy(true); setError(null)
    try {
      const r = (await api.post<{ data: Run; message: string }>(`/proyectos/${project.key}/verificacion-ia`, { kind: 'completa', scope: { ...scope(folders, options), whole: estimate?.too_big ?? false }, confirm: true })).data
      setEstimate(null); setFolders([]); setNote('')
      await onStarted(r.message, r.data.id)
    } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }
  function toggle(folder: string) {
    // Elegir una carpeta quita sus subcarpetas (ya van dentro) y elegir una subcarpeta quita la carpeta que la contiene.
    const next = folders.includes(folder)
      ? folders.filter((f) => f !== folder)
      : [...folders.filter((f) => !f.startsWith(`${folder}/`) && !folder.startsWith(`${f}/`)), folder]
    setFolders(next)
    // En «Pantallas» hay que dejar al menos una: sin ninguna se volverían a proponer las mismas.
    if (!screens || next.length > 0) void calc(next)
  }
  const reset = () => { setEstimate(null); setFolders([]); setOpened({}) }
  function setOption(change: Partial<Options>) {
    const next = { ...options, ...change }
    setOptions(next)
    if (estimate) void calc(folders, next)
  }
  const isOpen = (f: { folder: string; parts: number }) => opened[f.folder] ?? f.parts > 40
  const folderRows = (list: { folder: string; parts: number }[], depth: number): ReactNode[] =>
    list.flatMap((f) => {
      const children = estimate?.subfolders?.[f.folder] ?? []
      const name = depth === 0 ? f.folder : f.folder.slice(f.folder.lastIndexOf('/') + 1)
      const open = children.length > 0 && isOpen(f)
      return [
        <div key={f.folder} className="vf-folder" style={{ paddingLeft: depth * 22 }}>
          <label><input type="checkbox" checked={folders.includes(f.folder)} disabled={busy} onChange={() => toggle(f.folder)} /> {name} <span className="muted">({f.parts} {f.parts === 1 ? 'parte' : 'partes'})</span></label>
          {children.length > 0 && (
            <button type="button" className="vf-sub" aria-expanded={open} onClick={() => setOpened((o) => ({ ...o, [f.folder]: !open }))}>
              {open ? 'Ocultar subcarpetas' : `Ver subcarpetas (${children.length})`}
            </button>
          )}
        </div>,
        ...(open ? folderRows(children, depth + 1) : []),
      ]
    })
  const showFolders = !!estimate?.folders?.length
  const left = Object.entries(estimate?.secondary ?? {})
  const missing = screens && !!estimate && estimate.parts > 0 && folders.length === 0
  const whole = !!estimate?.too_big && !estimate.over_limit && !missing

  return (
    <Card title={screens ? 'Revisión de pantallas' : 'Revisión del código'}>
      {screens
        ? <p className="muted vf-help">La IA revisa el código de las pantallas: botones que se ven sin permiso, datos que se muestran sin autorización, XSS, formularios sin validación, errores que exponen datos internos y accesibilidad básica. Al calcular el costo se buscan las carpetas que tienen pantallas y vienen marcadas; puedes cambiarlas.</p>
        : <p className="muted vf-help">Revisa todo el código por partes contra los requisitos del proyecto y las reglas de seguridad.</p>}
      <p className="muted vf-help">La hace un runner de código; la clave de IA no sale de GestivaPro y GestivaPro no guarda el código.</p>
      <SelectField label="Repositorio o ZIP" value={asset} onChange={(e) => { setAsset(e.target.value); reset() }}>
        {data.assets.length === 0 && <option value="">Registra el repositorio o un ZIP en Seguridad › Activos</option>}
        {data.assets.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.kind === 'repo' ? 'repositorio' : 'ZIP'})</option>)}
      </SelectField>
      <TextField label="Enfoque (opcional)" value={note} maxLength={300} placeholder={screens ? 'Ej.: formulario de pago y pantalla de usuarios' : 'Ej.: flujo de pagos y control de permisos'} onChange={(e) => setNote(e.target.value)} />
      <ReviewerPicker reviewers={data.ai.reviewers ?? []} selected={reviewers} onChange={(ids) => { setReviewers(ids); if (ids.length) setOptions((o) => ({ ...o, economic: false })); reset() }} mode={mode} onMode={(m) => { setMode(m); reset() }} rules={data.ai.rules} />
      <fieldset className="vf-folders vf-options">
        <legend>Cómo revisar</legend>
        <label><input type="checkbox" checked={!options.all_files} disabled={busy} onChange={(e) => setOption({ all_files: !e.target.checked })} /> Solo código importante</label>
        <span className="muted">{left.length > 0 ? `Quedan fuera: ${left.map(([kind, count]) => `${n(count)} de ${kind}`).join(', ')}.` : `Deja fuera pruebas, ${screens ? '' : 'traducciones, estilos, '}documentos y datos.`}</span>
        <label><input type="checkbox" checked={options.changed_only} disabled={busy} onChange={(e) => setOption({ changed_only: e.target.checked })} /> Solo lo que cambió desde la última revisión</label>
        <span className="muted">{estimate?.unchanged ? `${n(estimate.unchanged)} ${estimate.unchanged === 1 ? 'archivo sigue igual' : 'archivos siguen iguales'}${options.changed_only ? ' y no se vuelven a pagar' : ': se revisarían de nuevo'}.` : 'La primera vez se lee todo.'}</span>
        <label><input type="checkbox" checked={options.large} disabled={busy} onChange={(e) => setOption({ large: e.target.checked })} /> Partes grandes</label>
        <span className="muted">Menos consultas y menos costo; la IA ve más archivos juntos, pero puede pasar por alto algún detalle.</span>
        <label><input type="checkbox" checked={options.economic} disabled={busy || !canEconomic} onChange={(e) => setOption({ economic: e.target.checked })} /> Modo económico (mitad de precio)</label>
        <span className="muted">{canEconomic ? 'Va de 10 en 10 partes: un análisis grande puede tardar 1 o 2 horas, y hasta 24. Anthropic guarda el código enviado mientras lo procesa; GestivaPro lo manda borrar al recibir la respuesta. Lo que espera su turno queda cifrado y se borra al enviarse, pausar o detener.' : 'Solo con Claude (Anthropic) de IA principal y sin otras IA.'}</span>
      </fieldset>
      {estimate && (
        <>
          {!missing && <EstimateBox e={estimate} what={`${n(estimate.files ?? 0)} archivos de código en ${estimate.parts} partes${folders.length ? ` (carpetas: ${folders.join(', ')})` : ''}.`} />}
          {showFolders && (
            <fieldset className="vf-folders">
              <legend>{missing ? 'Elige las carpetas de las pantallas' : folders.length === 0 ? 'Carpetas (opcional: sin elegir, se revisa todo)' : 'Carpetas elegidas'}</legend>
              <div className="vf-tree">{folderRows(estimate.folders ?? [], 0)}</div>
            </fieldset>
          )}
        </>
      )}
      {missing && <Notice tone="info">{estimate.needs_folders ? 'No encontramos las carpetas de las pantallas en este repositorio. Márcalas arriba para ver el costo.' : 'Marca al menos una carpeta para ver el costo.'}</Notice>}
      {whole && <Notice tone="info">{`Es una revisión grande: ${n(estimate.parts)} partes en una sola corrida y un solo informe. Puedes cerrar esta pantalla mientras corre.`}</Notice>}
      {estimate?.over_limit && !missing && <Notice>{`Son ${n(estimate.parts)} partes y el máximo es 600: marca «Partes grandes» o elige solo algunas carpetas.`}</Notice>}
      {estimate?.parts === 0 && <Notice tone="info">{estimate.unchanged && options.changed_only ? 'No cambió ningún archivo desde la última revisión: no hay nada nuevo que pagar.' : 'No hay archivos de código para revisar con esas opciones.'}</Notice>}
      {error && <Notice>{error}</Notice>}
      {!data.can.full && <p className="muted vf-help">La pide solo quien lidera el proyecto, porque es la que más cuesta.</p>}
      <div className="vf-actions">
        {!estimate ? <Button disabled={disabled} onClick={() => void calc()}>Calcular costo</Button>
          : <>
            <Button onClick={reset}>Cancelar</Button>
            <Button variant="primary" disabled={disabled || missing || estimate.over_limit || estimate.parts === 0} onClick={() => void start()}>{whole ? `Revisar todo (${n(estimate.parts)} partes)` : 'Correr revisión'}</Button>
          </>}
      </div>
    </Card>
  )
}

/** S38 · Ciberseguridad: la IA opina si cada hallazgo abierto es real, con el código donde aparece. */
export function FindingsCard({ data, onStarted }: { data: Data; onStarted: Started }) {
  const { project } = useProject()
  const [severities, setSeverities] = useState<Severity[]>(['critica', 'alta'])
  const [reviewers, setReviewers] = useState<number[]>(() => defaultReviewers(data))
  const [mode, setMode] = useState<CrossMode>('revision')
  const [again, setAgain] = useState(false)
  const [estimate, setEstimate] = useState<Estimate | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const disabled = !data.can.findings || !data.ai.ready || severities.length === 0 || busy
  const scope = { severities, again, reviewers, mode: reviewers.length ? mode : 'revision' }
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
      <p className="muted vf-help">¿Los hallazgos abiertos de los escaneos son reales? La IA recibe el código que rodea a cada uno o, en las librerías, la versión instalada y la que lo corrige. Dice si es real, un falso positivo o si no está segura, y cómo corregirlo. Se revisan hasta 40 por corrida. El hallazgo no cambia: lo decide una persona en Hallazgos.</p>
      <fieldset className="vf-folders">
        <legend>Prioridades a revisar</legend>
        {SEVERITIES.map(([k, label]) => (
          <label key={k}><input type="checkbox" checked={severities.includes(k)} onChange={() => toggle(k)} /> {label} <span className="muted">({open[k] ?? 0} {(open[k] ?? 0) === 1 ? 'abierto' : 'abiertos'})</span></label>
        ))}
      </fieldset>
      <fieldset className="vf-folders vf-options">
        <legend>Cómo revisar</legend>
        <label><input type="checkbox" checked={again} disabled={busy} onChange={(e) => { setAgain(e.target.checked); setEstimate(null) }} /> Volver a revisar los que ya tienen opinión</label>
        <span className="muted">Sin marcar, solo se pagan los nuevos y los que cambiaron.</span>
      </fieldset>
      <ReviewerPicker reviewers={data.ai.reviewers ?? []} selected={reviewers} onChange={(ids) => { setReviewers(ids); setEstimate(null) }} mode={mode} onMode={(m) => { setMode(m); setEstimate(null) }} rules={data.ai.rules} />
      {!!estimate?.findings && (
        <EstimateBox e={estimate} what={`${n(estimate.findings)} de ${n(estimate.open ?? estimate.findings)} hallazgos abiertos, en ${estimate.parts} ${estimate.parts === 1 ? 'grupo' : 'grupos'}.`} />
      )}
      {!!estimate?.reviewed && <p className="muted vf-help">{estimate.reviewed === 1 ? '1 ya tiene opinión y no cambió: no se vuelve a pagar.' : `${n(estimate.reviewed)} ya tienen opinión y no cambiaron: no se vuelven a pagar.`}</p>}
      {!!estimate?.left && <Notice tone="info">{`${estimate.left === 1 ? 'Queda 1 para la próxima corrida' : `Quedan ${n(estimate.left)} para la próxima corrida`}: cuando termine esta, vuelve a pulsar «Calcular costo» y sigue con ${estimate.left === 1 ? 'él' : 'ellos'}.`}</Notice>}
      {estimate && !estimate.findings && <Notice tone="info">{estimate.reviewed ? 'No hay nada nuevo que revisar.' : 'No hay hallazgos abiertos con esas prioridades.'}</Notice>}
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
  const canManage = d.kind === 'avance' || d.kind === 'kit' ? can.progress : d.kind === 'hallazgos' ? !!can.triage : can.full
  const counts = Object.entries(d.summary.verdicts ?? {})
  const opinions = Object.entries(d.summary.opinions ?? {}).filter(([, c]) => c) as [Opinion, number][]
  const consensus = Object.entries(d.summary.consensus ?? {}).filter(([, c]) => c) as [Consensus, number][]
  const reviewers = (d.summary.reviewers ?? []).map(who).filter(Boolean).join(', ')
  const observation = (f: Finding) => (
    <Observation key={f.id} f={f} kind={d.kind} canManage={canManage} onDecide={(action) => setDeciding({ finding: f, action, kind: d.kind })} onAct={(url) => void act(url)} onFixed={(m) => onChanged(m)} />
  )
  return (
    <Card title={`Resultado · ${analysisName(d)} del ${when(d.created_at)}`}>
      <div className="vf-summary">
        <Chip tone={STATUS[d.status]?.[1] ?? 'gris'}>{STATUS[d.status]?.[0] ?? d.status}</Chip>
        {d.kind !== 'kit' && counts.map(([v, c]) => <Chip key={v} tone={VERDICT[v]?.[1] ?? 'gris'}>{c} · {VERDICT[v]?.[0] ?? v}</Chip>)}
        {opinions.map(([k, c]) => <Chip key={k} tone={OPINION[k]?.[1] ?? 'gris'}>{c} · {OPINION[k]?.[0] ?? k}</Chip>)}
        {consensus.map(([k, c]) => <Chip key={k} tone={CONSENSUS_TONE[k] ?? 'gris'}>{plural(c, CONSENSUS_COUNT[k]?.[0] ?? k, CONSENSUS_COUNT[k]?.[1] ?? k)}</Chip>)}
        {d.kind !== 'hallazgos' && d.findings.length > 0 && <Chip tone="alta">{d.findings.length} observaciones</Chip>}
        {d.independent === false && <Chip tone="alta">Revisión no independiente</Chip>}
        <span className="muted">{d.summary.provider ? `IA principal: ${d.main ? `${d.main.name} (otra IA independiente) · ` : ''}${d.summary.provider} ${d.summary.model ?? ''}` : ''}{reviewers ? ` · otras IA${d.summary.mode === 'paralelo' ? ' (en paralelo)' : ''}: ${reviewers}` : ''}{d.commit ? ` · commit ${d.commit}` : ''} · {n(d.tokens_used)} tokens</span>
      </div>
      {d.kind === 'hallazgos' ? (
        <p className="muted vf-note">Las opiniones son lo que dice la IA, también las de las otras IA: revísalas antes de decidir. El hallazgo no cambia; su estado lo decide una persona en <Link to={`/proyectos/${project.key}/seguridad/hallazgos`}>Hallazgos</Link>. Un código preparado para engañarla podría hacer que un problema real parezca un falso positivo.</p>
      ) : (
        <p className="muted vf-note">Los veredictos y las observaciones son lo que dice la IA, también las opiniones de las otras IA: revísalos antes de decidir; decide una persona. Un código preparado para engañarla podría hacer que algo parezca cumplido.</p>
      )}
      {d.status === 'pausado' && <Notice tone="info">Está en pausa: lo revisado se conserva. Al reanudar sigue con lo que falta; si un archivo cambió mientras tanto, se lee de nuevo.</Notice>}
      {d.status === 'cancelado' && d.kind !== 'avance' && d.findings.length > 0 && <Notice tone="info">{`Resultado incompleto: se revisaron ${d.parts_done} de ${d.parts_total} partes antes de detenerlo.`}</Notice>}
      {d.error && <Notice>{d.error}</Notice>}
      {d.summary.part_errors.length > 0 && <Notice tone="info">{d.summary.part_errors.join(' · ')}</Notice>}
      {error && <Notice>{error}</Notice>}
      {d.independent === false && <Notice tone="info">Ninguna IA de un proveedor distinto al del programador estaba disponible: la revisó una IA del mismo proveedor que la que escribió el código (RN-233). Conviene que una persona revise el resultado con más cuidado.</Notice>}
      {live && d.kind !== 'avance' && d.job && (
        <details className="vf-log"><summary>Registro del runner (trabajo {d.job.id}, {d.job.status})</summary><pre>{d.job.log.join('\n')}</pre></details>
      )}

      {d.kind === 'kit' ? (
        <KitResult d={d} canManage={canManage} onAct={(url, body) => act(url, body)} />
      ) : d.kind === 'avance' ? (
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

/** Una observación de la revisión completa o un hallazgo revisado (S38), con lo que dijo cada una de las otras IA (S39) y quién la encontró (S42). */
function Observation({ f, kind, canManage, onDecide, onAct, onFixed }: { f: Finding; kind: Kind; canManage: boolean; onDecide: (action: 'confirmar' | 'descartar') => void; onAct: (url: string) => void; onFixed: (message: string) => void }) {
  const { project, can } = useProject()
  const findingId = f.finding?.id ?? f.finding_id ?? null
  const base = `/proyectos/${project.key}/verificacion-ia/observaciones/${f.id}`
  const severity = f.finding?.severity ?? f.severity
  const opinions = f.opinions ?? []
  const foundBy = f.found_by ?? []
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
          {f.consensus && <Chip tone={CONSENSUS_TONE[f.consensus] ?? 'gris'}>{consensusLabel(f.consensus, f.votes)}</Chip>}
          <span className="muted">certeza {f.certainty}</span>
        </span>
      </header>
      {foundBy.length > 0 && (
        <div className="vf-tags vf-found"><span className="muted">Lo encontró:</span>{foundBy.map((a, k) => <Chip key={k} tone="baja">{who(a) || a.name}</Chip>)}</div>
      )}
      <p>{kind === 'hallazgos' && <b>Explicación: </b>}{f.evidence}</p>
      {f.reproduction && <p className="muted"><b>{kind === 'hallazgos' ? 'Cómo corregirlo:' : 'Cómo comprobarlo:'}</b> {f.reproduction}</p>}
      {f.suggested_test && <p className="muted"><b>Prueba sugerida:</b> {f.suggested_test}</p>}
      {opinions.length > 0 && (
        <ul className="vf-second vf-opinions" aria-label="Opiniones de las otras IA">
          {opinions.map((o, k) => (
            <li key={k}>
              <span><b>{who(o) || 'Otra IA'}:</b> {o.opinion ? <Chip tone={OPINION[o.opinion]?.[1] ?? 'gris'}>{OPINION[o.opinion]?.[0] ?? o.opinion}</Chip> : <Chip tone={VOTE[o.verdict]?.[1] ?? 'gris'}>{VOTE[o.verdict]?.[0] ?? o.verdict}</Chip>}</span>
              {o.evidence && <details><summary>Por qué</summary><p className="muted">{o.evidence}</p></details>}
            </li>
          ))}
        </ul>
      )}
      <footer>
        {f.status !== 'por_verificar' ? <Chip tone={f.status === 'confirmada' ? 'alta' : 'gris'}>{f.status === 'confirmada' ? 'Confirmada' : 'Descartada'}{f.decision_note ? `: ${f.decision_note}` : ''}</Chip>
          : canManage && <><Button small onClick={() => onDecide('confirmar')}>Confirmar</Button><Button small onClick={() => onDecide('descartar')}>Descartar</Button></>}
        {canManage && !f.issue_id && <Button small onClick={() => onAct(`${base}/incidencia`)}>Crear incidencia</Button>}
        {f.issue_id && <Chip tone="lila">Con incidencia</Chip>}
        {canManage && !f.case_id && <Button small onClick={() => onAct(`${base}/caso`)}>Crear caso de prueba</Button>}
        {/* S50 (COR-01): una observación confirmada con archivo se puede corregir con un pull request. */}
        {f.status === 'confirmada' && f.file && can('ai_fix_request') && <ProposeFixButton small projectKey={project.key} sourceKind="verificacion" sourceId={f.id} onDone={onFixed} />}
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
