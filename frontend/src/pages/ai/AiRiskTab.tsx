import { useSearchParams } from 'react-router'
import { SelectField } from '../../components/forms'
import { Button, Card, EmptyState } from '../../components/ui'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { SecurityShell } from '../projects/SecurityPages'
import './ai.css'

type Component = { value: number; of?: number; pct?: number; score: number; threshold?: number; new?: number; lines?: number }
type Risk = {
  score: number | null
  level: 'bajo' | 'medio' | 'alto' | null
  days: number
  repository: string
  components: { large_prs: Component; ai_commits: Component; deps: Component; findings: Component }
  trend: { month: string; score: number | null }[]
  suggestion: string | null
}
type Data = { repositories: { id: number; name: string }[]; risk: Risk | null; weights: Record<string, number> }

const LEVEL = { bajo: 'Riesgo bajo', medio: 'Riesgo medio', alto: 'Riesgo alto' }
const MONTHS = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic']

/** S12-3 · Proyecto › Seguridad › Riesgo IA: señales de código generado o integrado sin revisión suficiente. */
export function AiRiskTab() {
  const { project, can } = useProject()
  const [params, setParams] = useSearchParams()
  const days = params.get('dias') === '90' ? 90 : 30
  const repo = params.get('repo') ?? ''
  const q = new URLSearchParams({ days: String(days) })
  if (repo) q.set('repository_id', repo)
  const { data, error } = useApi<Data>(`/proyectos/${project.key}/riesgo-ia?${q}`)
  const set = (k: string, v: string) => {
    const next = new URLSearchParams(params)
    if (v) next.set(k, v)
    else next.delete(k)
    setParams(next, { replace: true })
  }
  const risk = data?.risk ?? null

  return (
    <SecurityShell slug="riesgo-ia" title="Riesgo del código hecho con IA" intro={risk ? `Repositorio ${risk.repository} · señales de código generado o integrado sin revisión suficiente.` : 'Señales de código generado o integrado sin revisión suficiente.'}>
      {!can('code_view') && <EmptyState title="Tu rol no ve el código del proyecto" />}
      {error && can('code_view') && <EmptyState title={error} />}
      {data && !risk && (
        <EmptyState title="Este proyecto no tiene un repositorio conectado">
          <p className="muted">El índice sale de los PR y commits de GitHub. Conéctalo en Código (GitHub) › Conexión.</p>
        </EmptyState>
      )}
      {risk && (
        <>
          <div className="ai-controls">
            {data!.repositories.length > 1 && (
              <SelectField label="Repositorio" value={repo || String(data!.repositories[0].id)} onChange={(e) => set('repo', e.target.value)}>
                {data!.repositories.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
              </SelectField>
            )}
            <div className="ai-period" role="group" aria-label="Periodo">
              <Button variant={days === 30 ? 'primary' : 'default'} aria-pressed={days === 30} onClick={() => set('dias', '')}>Últimos 30 días</Button>
              <Button variant={days === 90 ? 'primary' : 'default'} aria-pressed={days === 90} onClick={() => set('dias', '90')}>Últimos 90 días</Button>
            </div>
          </div>
          <div className="ai-top">
            <section className={`card card-sec ai-score ${risk.level ?? ''}`} aria-label="Índice de riesgo IA">
              <span className="muted ai-cap">Índice de riesgo IA</span>
              <Ring score={risk.score} />
              <span className="lvl">{risk.level ? LEVEL[risk.level] : 'Sin datos todavía'}</span>
              <small className="muted">0 = sin señales · 100 = máximo riesgo</small>
            </section>
            <div className="ai-signals">
              <Signal value={`${risk.components.large_prs.pct ?? 0} %`} title="PR grandes sin revisión" text={`Fusionados con más de ${risk.components.large_prs.threshold ?? 400} líneas y sin aprobación de otra persona${risk.components.large_prs.of ? ` (${risk.components.large_prs.value} de ${risk.components.large_prs.of})` : ''}.`} score={risk.components.large_prs.score} weight={data!.weights.large_prs} />
              <Signal value={`${risk.components.ai_commits.pct ?? 0} %`} title="Commits con coautor IA" text={`Marcados por la herramienta (por ejemplo «Co-Authored-By»)${risk.components.ai_commits.of ? `: ${risk.components.ai_commits.value} de ${risk.components.ai_commits.of}` : ''}.`} score={risk.components.ai_commits.score} weight={data!.weights.ai_commits} />
              <Signal value={risk.components.deps.value} title="Dependencias sospechosas" text="Paquetes que no existen, recién creados o con nombre parecido a otro conocido." score={risk.components.deps.score} weight={data!.weights.deps} />
              <Signal value={String(risk.components.findings.value).replace('.', ',')} title="Hallazgos por cada 1 000 líneas" text={`Nuevos en el periodo (${risk.components.findings.new ?? 0} en ${String(risk.components.findings.lines ?? 0).replace(/\B(?=(\d{3})+(?!\d))/g, ' ')} líneas agregadas).`} score={risk.components.findings.score} weight={data!.weights.findings} />
            </div>
          </div>
          <Card title="Tendencia por mes">
            <TrendBars data={risk.trend} />
            {risk.suggestion && <p className="ai-sug"><b>Sugerencia:</b> {risk.suggestion}</p>}
          </Card>
        </>
      )}
    </SecurityShell>
  )
}

/** Aro con el índice, del color de su nivel. */
function Ring({ score }: { score: number | null }) {
  const r = 52
  const c = 2 * Math.PI * r
  const v = score ?? 0
  return (
    <svg className="ai-ring" viewBox="0 0 132 132" role="img" aria-label={`Índice ${score ?? 'sin datos'} de 100`}>
      <circle cx="66" cy="66" r={r} className="bg" />
      <circle cx="66" cy="66" r={r} className="fg" strokeDasharray={`${(v / 100) * c} ${c}`} transform="rotate(-90 66 66)" />
      <text x="66" y="78" textAnchor="middle" className="num">{score ?? '—'}</text>
    </svg>
  )
}

function Signal({ value, title, text, score, weight }: { value: number | string; title: string; text: string; score: number; weight: number }) {
  return (
    <div className="ai-signal">
      <span className="v">{value}</span>
      <span className="t">{title}</span>
      <small>{text}</small>
      <div className="bar" aria-label={`Aporta ${score} de 100 (pesa ${weight} %)`}><i style={{ width: `${score}%` }} /></div>
      <small>Pesa {weight} % del índice</small>
    </div>
  )
}

/** Barras verticales propias (SVG), con el número encima y el mes debajo. */
function TrendBars({ data }: { data: { month: string; score: number | null }[] }) {
  const w = 640
  const h = 90
  const bw = w / data.length
  const color = (s: number) => (s >= 60 ? 'var(--chip-crit, #b42318)' : s >= 30 ? 'var(--chip-media, #b45309)' : 'var(--chip-ok, #17663a)')
  return (
    <div className="ai-trend">
      <svg viewBox={`0 0 ${w} ${h + 34}`} role="img" aria-label={`Tendencia por mes: ${data.map((d) => `${MONTHS[new Date(d.month + 'T12:00:00').getMonth()]} ${d.score ?? 'sin datos'}`).join(', ')}`}>
        {data.map((d, i) => {
          const bh = d.score ? (d.score / 100) * h : 0
          const x = i * bw + bw * 0.2
          return (
            <g key={d.month}>
              <rect x={x + bw * 0.12} y={h - bh + 12} width={bw * 0.36} height={bh} rx={4} fill={d.score === null ? 'var(--chip-gris-bg, #f0f2f6)' : color(d.score)} />
              <text x={x + bw * 0.3} y={h + 32} textAnchor="middle">{MONTHS[new Date(d.month + 'T12:00:00').getMonth()]}{d.score !== null ? ` · ${d.score}` : ''}</text>
            </g>
          )
        })}
      </svg>
    </div>
  )
}
