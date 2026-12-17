import { useMemo, useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Notice } from '../../components/feedback'
import { Button, Card, Chip, type ChipTone } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import './portfolio-board.css'

/**
 * S48 (CAR-01) · Cartera: todos los proyectos que la persona puede ver, una fila cada uno, ordenados por riesgo. Junta el
 * semáforo del Estándar, el avance del kit, los hallazgos, las entregas por aprobar, la IA del mes y la actividad del
 * repositorio. Cada cifra lleva a su pantalla (RN-236). En el celular se ve como lista.
 */
export type BoardRow = {
  key: string; name: string; portfolios: string[]
  /** S49 (CAR-02): proyecto en pausa (no avisa por inactividad). */
  paused?: boolean
  standard: { light: 'rojo' | 'ambar' | 'verde'; pass: number; total: number; link: string } | null
  kit: { stories: number; needs_review?: number; pct?: number | null; at?: string | null; independent?: boolean | null; link?: string; review_link?: string } | null
  findings: { critica: number; alta: number; link: string } | null
  deliveries: { waiting: number; link: string } | null
  /** S50 (COR-02): correcciones con IA fusionadas sobre propuestas, por IA. */
  fixes?: { proposed: number; merged: number; by_ai: { label: string; proposed: number; merged: number }[]; link: string } | null
  ai: { tokens: number; cap: number | null } | null
  activity: { repo: boolean; last_commit?: string | null; days?: number | null; link?: string } | null
}
type Board = { rows: BoardRow[]; total: number; portfolios: string[]; alerts?: { inactive_days: number; can_edit: boolean } }

const LIGHT: Record<string, [string, ChipTone]> = { rojo: ['Rojo', 'crit'], ambar: ['Ámbar', 'media'], verde: ['Verde', 'ok'] }
const nf = (n: number) => n.toLocaleString('es-PE')
const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`
const shortDate = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' }) : '')
const none = (text: string) => <span className="pb-none">{text}</span>

export function StandardCell({ r }: { r: BoardRow }) {
  if (!r.standard) return none('—')
  return <Link to={r.standard.link} className="pb-link"><Chip tone={LIGHT[r.standard.light][1]}>{LIGHT[r.standard.light][0]}</Chip> <span className="muted">{r.standard.pass}/{r.standard.total}</span></Link>
}

export function KitCell({ r }: { r: BoardRow }) {
  if (!r.kit) return none('—')
  if (!r.kit.stories) return none('Sin kit')
  return (
    <span className="pb-kit">
      {r.kit.pct === null || r.kit.pct === undefined
        ? <Link to={r.kit.link!} className="pb-link muted">{r.kit.stories} historias · sin revisar</Link>
        : <Link to={r.kit.link!} className="pb-link"><b>{r.kit.pct} %</b> <span className="muted">hecho · {shortDate(r.kit.at)}</span></Link>}
      {r.kit.independent === false && <Chip tone="alta">Revisión no independiente</Chip>}
      {(r.kit.needs_review ?? 0) > 0 && <Link to={r.kit.review_link!}><Chip tone="media">{r.kit.needs_review} por volver a verificar</Chip></Link>}
    </span>
  )
}

function ActivityCell({ r, staleDays = 7 }: { r: BoardRow; staleDays?: number }) {
  if (!r.activity) return none('—')
  if (!r.activity.repo) return none('Sin repositorio')
  if (r.activity.days === null || r.activity.days === undefined) return <Link to={r.activity.link!} className="pb-link muted">Sin commits recientes</Link>
  return <Link to={r.activity.link!} className={`pb-link${r.activity.days >= staleDays && !r.paused ? ' pb-stale' : ''}`}>{r.activity.days === 0 ? 'Hoy' : `Hace ${r.activity.days} ${r.activity.days === 1 ? 'día' : 'días'}`}</Link>
}

export function PortfolioBoardPage() {
  const page = useApi<Board>('/cartera')
  const [portfolio, setPortfolio] = useState('')
  const [q, setQ] = useState('')
  const rows = useMemo(() => (page.data?.rows ?? []).filter((r) => (!portfolio || r.portfolios.includes(portfolio)) && (!q || `${r.key} ${r.name}`.toLowerCase().includes(q.toLowerCase()))), [page.data, portfolio, q])

  return (
    <AppShell crumb="Proyectos" title="Cartera">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Todos tus proyectos en un tablero, con el de más riesgo arriba: Estándar en rojo, más hallazgos críticos y más días sin commits. Cada cifra lleva a la pantalla que la explica.</p>
      <Card>
        <div className="pb-filters">
          <input className="in" type="search" placeholder="Buscar proyecto" aria-label="Buscar proyecto" value={q} onChange={(e) => setQ(e.target.value)} />
          {(page.data?.portfolios.length ?? 0) > 0 && (
            <select className="in" aria-label="Portafolio" value={portfolio} onChange={(e) => setPortfolio(e.target.value)}>
              <option value="">Todos los portafolios</option>
              {page.data!.portfolios.map((p) => <option key={p} value={p}>{p}</option>)}
            </select>
          )}
        </div>
        {!page.data ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : rows.length === 0 ? (
          <p className="muted">{page.data.total === 0 ? 'Todavía no tienes acceso a ningún proyecto.' : 'Ningún proyecto con ese filtro.'}</p>
        ) : (
          <div className="pb-table" role="table" aria-label="Cartera de proyectos">
            <div className="pb-row pb-head" role="row">
              {['Proyecto', 'Estándar', 'Avance del kit', 'Hallazgos', 'Entregas por aprobar', 'Correcciones IA', 'IA del mes', 'Último commit'].map((h) => <span key={h} role="columnheader">{h}</span>)}
            </div>
            {rows.map((r) => (
              <div key={r.key} className="pb-row" role="row">
                <span role="cell" className="pb-name"><Link to={`/proyectos/${r.key}/resumen`}><b>{r.key}</b> {r.name}</Link>{r.paused && <Chip tone="gris">En pausa</Chip>}{r.portfolios.length > 0 && <small className="muted">{r.portfolios.join(', ')}</small>}</span>
                <span role="cell" data-label="Estándar"><StandardCell r={r} /></span>
                <span role="cell" data-label="Avance del kit"><KitCell r={r} /></span>
                <span role="cell" data-label="Hallazgos">{r.findings ? <Link to={r.findings.link} className="pb-link"><span className={r.findings.critica ? 'pb-crit' : ''}>{plural(r.findings.critica, 'crítico', 'críticos')}</span> · {plural(r.findings.alta, 'alto', 'altos')}</Link> : none('—')}</span>
                <span role="cell" data-label="Entregas por aprobar">{r.deliveries ? <Link to={r.deliveries.link} className="pb-link">{r.deliveries.waiting}</Link> : none('—')}</span>
                <span role="cell" data-label="Correcciones IA">{r.fixes ? (r.fixes.proposed === 0 ? none('Ninguna') : <Link to={r.fixes.link} className="pb-link" title={r.fixes.by_ai.map((a) => `${a.label}: ${a.merged} de ${a.proposed}`).join(' · ')}>{r.fixes.merged} de {r.fixes.proposed} <span className="muted">fusionadas</span></Link>) : none('—')}</span>
                <span role="cell" data-label="IA del mes">{r.ai ? <>{nf(r.ai.tokens)} <span className="muted">tokens{r.ai.cap ? ` de ${nf(r.ai.cap)}` : ''}</span></> : none('—')}</span>
                <span role="cell" data-label="Último commit"><ActivityCell r={r} staleDays={page.data!.alerts?.inactive_days} /></span>
              </div>
            ))}
          </div>
        )}
      </Card>
      {page.data?.alerts && <AlertsCard key={page.data.alerts.inactive_days} alerts={page.data.alerts} onSaved={() => void page.reload()} />}
    </AppShell>
  )
}

/** S49 (CAR-02, RN-237) · Qué avisa la cartera y cuántos días sin commits cuentan como «detenido» (lo cambia el Administrador). */
function AlertsCard({ alerts, onSaved }: { alerts: { inactive_days: number; can_edit: boolean }; onSaved: () => void }) {
  const [days, setDays] = useState(String(alerts.inactive_days))
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  async function save() {
    setMsg(null)
    try {
      const r = await api.put<{ message: string }>('/cartera/avisos', { inactive_days: Number(days) })
      setMsg({ ok: true, text: r.data.message }); onSaved()
    } catch (e) { setMsg({ ok: false, text: readError(e).message }) }
  }
  return (
    <Card title="Avisos de la cartera">
      <ul className="pb-alerts">
        <li>Un proyecto activo lleva <b>{alerts.inactive_days} días</b> sin commits en ninguna rama (los proyectos en pausa no avisan).</li>
        <li>El avance del kit baja entre dos verificaciones.</li>
        <li>Aparece un hallazgo crítico.</li>
        <li>Una entrega se fusionó sin aprobación.</li>
      </ul>
      <span className="muted" style={{ fontSize: 13.5 }}>Llegan a la campana del Administrador y del líder del proyecto, una sola vez por hecho. Los lunes a las 08:00 los administradores reciben por correo el resumen de la semana; cada uno lo apaga en Notificaciones › Qué me llega por correo.</span>
      {alerts.can_edit && (
        <div className="pb-filters">
          <label className="pb-days">Días sin commits <input className="in" type="number" min={1} max={90} value={days} onChange={(e) => setDays(e.target.value)} /></label>
          <Button small onClick={() => void save()} disabled={days === String(alerts.inactive_days)}>Guardar</Button>
        </div>
      )}
      {msg && <Notice tone={msg.ok ? 'ok' : undefined}>{msg.text}</Notice>}
    </Card>
  )
}

/** Recuadro del Dashboard: los 5 proyectos de más riesgo. */
export function PortfolioWidget() {
  const page = useApi<Board>('/cartera?limit=5')
  if (!page.data || page.data.rows.length === 0) return null
  return (
    <Card title="Cartera: los de más riesgo">
      <ul className="pb-widget">
        {page.data.rows.map((r) => (
          <li key={r.key}>
            <Link to={`/proyectos/${r.key}/resumen`}><b>{r.key}</b> {r.name}</Link>
            <StandardCell r={r} />
            <KitCell r={r} />
            {r.findings && r.findings.critica > 0 && <Link to={r.findings.link}><Chip tone="crit">{plural(r.findings.critica, 'crítico', 'críticos')}</Chip></Link>}
          </li>
        ))}
      </ul>
      <Link to="/cartera" className="btn s">Ver la cartera completa</Link>
    </Card>
  )
}
