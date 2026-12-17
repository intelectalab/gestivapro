import { useMemo, useState, type ChangeEvent, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router'
import { Seal, type SealTone } from '../../components/Seal'
import { LoadState, Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, EmptyState, ProgressBar } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { useSession } from '../../lib/session'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from '../config/ConfigLayout'
import { PortfolioWidget } from './PortfolioBoardPage'
import { dmy, LIGHT_SHORT, type Light } from './shared'
import './delivery.css'

type SemRow = { key: string; name: string; kind: string; light: Light; version: string | null; date: string | null; this_week: boolean; pending: string[]; pass_count: number; findings: number; owner: string | null; forced: boolean }
type Semaphore = { rows: SemRow[]; counts: { rojo: number; ambar: number; verde: number; this_week: number }; warn_days: number }

/** Semáforo de entregas (S5): qué proyectos pueden pasar a Producción, cuáles no y qué entregas vienen. */
export function SemaphorePage() {
  const { data, error } = useApi<Semaphore>('/entregas')
  const [filter, setFilter] = useState<'todos' | 'semana' | 'rojo'>('todos')
  const navigate = useNavigate()
  const rows = (data?.rows ?? []).filter((r) => (filter === 'semana' ? r.this_week : filter === 'rojo' ? r.light === 'rojo' : true))

  return (
    <AppShell crumb="Proyectos › Organización" title="Estándar de entrega" actions={<></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Para el área de revisión: qué proyectos pueden pasar a Producción, cuáles no y qué entregas vienen. Se avisa {data?.warn_days ?? 3} días antes de cada entrega con puntos pendientes.
      </p>
      {error && <EmptyState title={error} />}
      <div className="dl-kpis">
        <div className="card dl-kpi"><span className="dl-dot rojo" /><div><b>{data?.counts.rojo ?? '—'}</b><div className="muted">En rojo · fallas</div></div></div>
        <div className="card dl-kpi"><span className="dl-dot ambar" /><div><b>{data?.counts.ambar ?? '—'}</b><div className="muted">En ámbar · pendientes</div></div></div>
        <div className="card dl-kpi"><span className="dl-dot verde" /><div><b>{data?.counts.verde ?? '—'}</b><div className="muted">En verde · listos</div></div></div>
        <div className="card dl-kpi"><div><b style={{ color: 'var(--brand-link)' }}>{data?.counts.this_week ?? '—'}</b><div className="muted">Entregas esta semana</div></div></div>
      </div>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }} role="group" aria-label="Filtro">
        {([['todos', 'Todos'], ['semana', 'Solo esta semana'], ['rojo', 'Solo en rojo']] as const).map(([k, label]) => (
          <button key={k} type="button" className={`btn${filter === k ? ' on' : ''}`} aria-pressed={filter === k} onClick={() => setFilter(k)}>
            {label}
          </button>
        ))}
      </div>
      <section className="card" style={{ overflow: 'hidden', padding: 0 }}>
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                <th scope="col">Estado</th>
                <th scope="col">Proyecto</th>
                <th scope="col">Tipo</th>
                <th scope="col">Próxima versión</th>
                <th scope="col">Puntos pendientes</th>
                <th scope="col">Hallazgos que bloquean</th>
                <th scope="col">Responsable</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && (
                <tr>
                  <td colSpan={7} className="muted">{data ? 'No hay proyectos con el Estándar mínimo para este filtro.' : 'Cargando…'}</td>
                </tr>
              )}
              {rows.map((r) => (
                <tr key={r.key} style={{ cursor: 'pointer' }} onClick={() => navigate(`/proyectos/${r.key}/entrega`)}>
                  <td style={{ whiteSpace: 'nowrap' }}>
                    <span className={`dl-dot ${r.light}`} /> <span style={{ fontWeight: 600 }}>{LIGHT_SHORT[r.light]}</span>
                    {r.forced && <div className="muted" style={{ fontSize: 12 }}>forzada</div>}
                  </td>
                  <td>
                    <Link to={`/proyectos/${r.key}/entrega`} style={{ fontWeight: 600, textDecoration: 'none' }} onClick={(e) => e.stopPropagation()}>{r.name}</Link>
                  </td>
                  <td>{r.kind}</td>
                  <td>
                    {r.version ?? <span className="muted">Sin versión</span>}
                    {r.date && <div className="muted" style={{ fontSize: 12 }}>{dmy(r.date)}</div>}
                  </td>
                  <td>{r.pending.length ? (r.pending.length > 6 ? `${r.pending.slice(0, 6).join(', ')} y ${r.pending.length - 6} más` : r.pending.join(', ')) : <span className="muted">Ninguno</span>}</td>
                  <td>{r.findings || <span className="muted">0</span>}</td>
                  <td>{r.owner ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>
    </AppShell>
  )
}

type Widget = 'metrics' | 'trends' | 'attention' | 'projects'
type Block<T> = { ok: true; data: T } | { ok: false; error: string }
type Trend = { key: string; label: string; value: number; previous: number; delta: number; good: 'up' | 'down' | null; link: string; how: string }
type AttentionItem = { kind: string; title: string; why: string; action: string; link: string; mine: boolean }
type Home = {
  metrics: { key: string; value: number; label: string; link: string }[]
  projects: { key: string; name: string; pct: number; light: Light | null }[]
  show_security: boolean
  period: string
  periods: Record<string, string>
  trends: Block<{ label: string; from: string; items: Trend[] }>
  attention: Block<{ overdue: AttentionItem[]; blocked: AttentionItem[]; critical: AttentionItem[] }>
  prefs: { order: Widget[]; hidden: Widget[] }
}

const KPI_COLOR: Record<string, string> = { my_issues: 'var(--info)', overdue: 'var(--danger)', upcoming: 'var(--accent)', red: 'var(--danger)' }
const WIDGET_NAMES: Record<Widget, string> = { metrics: 'Métricas principales', trends: 'Tendencia del periodo', attention: 'Requiere atención', projects: 'Avance de proyectos' }

/**
 * Dashboard (S5-11; S33 · UX-02): métricas, tendencia del periodo contra el anterior (cada cifra con su definición y su
 * lista), «Requiere atención» con su acción, y bloques que cada persona ordena u oculta. Un bloque que falla muestra su
 * error y los demás siguen.
 */
export function HomeDashboard() {
  const { me, can } = useSession()
  const first = me?.user.name.split(' ')[0] ?? ''
  const [period, setPeriod] = useState<string | null>(null)
  const [editing, setEditing] = useState(false)
  const page = useApi<Home>(`/inicio${period ? `?periodo=${period}` : ''}`)
  const data = page.data
  const [prefs, setPrefs] = useState<Home['prefs'] | null>(null)
  const current = prefs ?? data?.prefs ?? { order: ['metrics', 'trends', 'attention', 'projects'] as Widget[], hidden: [] as Widget[] }
  const metrics = (data?.metrics ?? []).filter((m) => data?.show_security || !['overdue', 'red'].includes(m.key))
  // Rediseño «sello»: el sello del Dashboard dice cuántos de los proyectos con Estándar pueden pasar a Producción.
  const sealInfo = useMemo(() => {
    const lit = data?.show_security ? data.projects.filter((p) => p.light) : []
    if (!lit.length) return null
    const red = lit.filter((p) => p.light === 'rojo').length
    const amber = lit.filter((p) => p.light === 'ambar').length
    const green = lit.length - red - amber
    const tone: SealTone = red ? 'rojo' : amber ? 'ambar' : 'verde'
    const say = red
      ? `${red} de ${lit.length} ${lit.length === 1 ? 'proyecto no puede' : 'proyectos no pueden'} pasar a Producción por el Estándar mínimo.`
      : amber
        ? `${amber} de ${lit.length} ${lit.length === 1 ? 'proyecto tiene' : 'proyectos tienen'} puntos del Estándar sin evidencia.`
        : `Los ${lit.length} proyectos con Estándar mínimo pueden pasar a Producción.`
    const ring = red ? `ESTÁNDAR MÍNIMO · ${red} EN ROJO · ` : amber ? `ESTÁNDAR MÍNIMO · ${amber} EN ÁMBAR · ` : 'ESTÁNDAR MÍNIMO · TODO EN VERDE · '
    return { tone, value: `${green}/${lit.length}`, say, ring, bad: red > 0 }
  }, [data])

  const savePrefs = async (next: Home['prefs'] & { period?: string }) => {
    setPrefs({ order: next.order, hidden: next.hidden })
    try { await api.put('/inicio/preferencias', next) } catch { /* se queda en esta pantalla aunque no se guarde */ }
  }
  const move = (w: Widget, dir: -1 | 1) => {
    const order = [...current.order]
    const i = order.indexOf(w)
    const j = i + dir
    if (j < 0 || j >= order.length) return
    ;[order[i], order[j]] = [order[j], order[i]]
    void savePrefs({ ...current, order })
  }
  const toggleHidden = (w: Widget) => void savePrefs({ ...current, hidden: current.hidden.includes(w) ? current.hidden.filter((x) => x !== w) : [...current.hidden, w] })

  const blocks: Record<Widget, ReactNode> = {
    metrics: (
      <div className="home-kpis">
        {metrics.map((m) => (
          <Link key={m.key} to={m.link} className={`card home-kpi${['overdue', 'red'].includes(m.key) ? ' nw' : ''}`} style={{ boxShadow: `inset 0 3px 0 ${KPI_COLOR[m.key]}` }}>
            <b>{m.value}</b>
            <span>{m.label}</span>
          </Link>
        ))}
      </div>
    ),
    trends: !data ? null : !data.trends.ok ? <LoadState error={data.trends.error} onRetry={() => void page.reload()} /> : (
      <>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>{data.trends.data.label} · comparado con el periodo anterior del mismo largo.</p>
        <div className="home-kpis">
          {data.trends.data.items.map((i) => {
            const better = i.good === null || i.delta === 0 ? null : (i.delta > 0) === (i.good === 'up')
            return (
              <Link key={i.key} to={i.link} className="card home-kpi home-trend" title={i.how}>
                <b>{i.value}</b>
                <span>{i.label}</span>
                <small className={better === null ? 'muted' : better ? 'home-up' : 'home-down'}>{i.delta === 0 ? 'Igual que antes' : `${i.delta > 0 ? '▲ +' : '▼ '}${i.delta} contra ${i.previous}`}</small>
                <small className="muted">{i.how}</small>
              </Link>
            )
          })}
        </div>
      </>
    ),
    attention: !data ? null : !data.attention.ok ? <LoadState error={data.attention.error} onRetry={() => void page.reload()} /> : (
      <AttentionList data={data.attention.data} />
    ),
    projects: (
      <>
        {data?.projects.length === 0 && <p className="muted" style={{ margin: 0 }}>Todavía no participas en ningún proyecto.</p>}
        <div>
          {data?.projects.map((p) => (
            <Link key={p.key} className="home-proj" to={p.light ? `/proyectos/${p.key}/entrega` : `/proyectos/${p.key}/resumen`}>
              <span className="name">{p.name}</span>
              <span className="bar"><ProgressBar value={p.pct} /></span>
              <span className="pct muted">{p.pct} %</span>
              {p.light ? (
                <span title={`Semáforo de entrega: ${LIGHT_SHORT[p.light]}`} style={{ display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 12.5, width: 64 }}>
                  <span className={`dl-dot ${p.light}`} /> {LIGHT_SHORT[p.light]}
                </span>
              ) : (
                <span className="muted" style={{ fontSize: 12.5, width: 64 }}>—</span>
              )}
            </Link>
          ))}
        </div>
      </>
    ),
  }

  return (
    <AppShell crumb="Proyectos" title="Dashboard">
      <section className="home-hero">
        <div className="p-hero-main">
          <h2 className="p-hero-name">Hola, {first}</h2>
          <p className={`p-hero-say${sealInfo?.bad ? ' bad' : ''}`}>
            {sealInfo ? sealInfo.say : me?.organization ? `${me.organization.name} · ${me.role?.name ?? ''}` : 'Todavía no estás en ninguna organización.'}
          </p>
          {me?.organization && data && (
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <div className="seg" role="group" aria-label="Periodo">
                {Object.entries(data.periods).map(([k, label]) => (
                  <button key={k} type="button" className={(period ?? data.period) === k ? 'on' : ''} onClick={() => { setPeriod(k); void api.put('/inicio/preferencias', { period: k }).catch(() => undefined) }}>{label}</button>
                ))}
              </div>
              <Button small onClick={() => setEditing((v) => !v)} aria-pressed={editing}>{editing ? 'Listo' : 'Ordenar bloques'}</Button>
            </div>
          )}
        </div>
        {sealInfo && (
          <Link className="seal-link" to="/entregas" title="Ver el semáforo de entregas">
            <Seal tone={sealInfo.tone} size={128} value={sealInfo.value} caption="proyectos aptos" ring={sealInfo.ring} label={sealInfo.say} />
          </Link>
        )}
      </section>
      {me?.organization && <PortfolioWidget />}
      {me?.organization && !data && <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} />}
      {me?.organization && data && current.order.map((w, n) => {
        const hidden = current.hidden.includes(w)
        if (hidden && !editing) return null
        return (
          <Card key={w} title={WIDGET_NAMES[w]}>
            {editing && (
              <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                <Button small onClick={() => move(w, -1)} disabled={n === 0} aria-label={`Subir ${WIDGET_NAMES[w]}`}>Subir</Button>
                <Button small onClick={() => move(w, 1)} disabled={n === current.order.length - 1} aria-label={`Bajar ${WIDGET_NAMES[w]}`}>Bajar</Button>
                <Button small onClick={() => toggleHidden(w)}>{hidden ? 'Mostrar' : 'Ocultar'}</Button>
              </div>
            )}
            {hidden ? <p className="muted" style={{ margin: 0 }}>Oculto.</p> : blocks[w]}
          </Card>
        )
      })}
      {(can('users_manage') || !me?.user.mfa_enabled) && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          {can('users_manage') && <Link className="btn" to="/configuracion/usuarios">Invitar a tu equipo</Link>}
          {!me?.user.mfa_enabled && <Link className="btn" to="/mi-cuenta/segundo-factor">Activar el segundo factor</Link>}
        </div>
      )}
    </AppShell>
  )
}

function AttentionList({ data }: { data: { overdue: AttentionItem[]; blocked: AttentionItem[]; critical: AttentionItem[] } }) {
  const groups: [string, AttentionItem[]][] = [['Vencidas', data.overdue], ['Bloqueadas', data.blocked], ['Hallazgos críticos', data.critical]]
  if (groups.every(([, items]) => items.length === 0)) return <p className="muted" style={{ margin: 0 }}>Nada pendiente: no hay incidencias vencidas ni bloqueadas, ni hallazgos críticos abiertos.</p>
  return (
    <div className="home-attention">
      {groups.filter(([, items]) => items.length).map(([title, items]) => (
        <div key={title}>
          <b>{title} ({items.length})</b>
          <ul>
            {items.map((i) => (
              <li key={i.link}>
                <Link to={i.link}>{i.title}</Link>{i.mine && <span className="home-mine">tuya</span>}
                <div className="muted" style={{ fontSize: 12.5 }}>{i.why} · <Link to={i.link}>{i.action}</Link></div>
              </li>
            ))}
          </ul>
        </div>
      ))}
    </div>
  )
}

type DeliverySettings = { sla_critica: number; sla_alta: number; sla_media: number; sla_baja: number; cvss_critical: number; cvss_high: number; epss_high: number; block_from: 'critica' | 'alta' | 'media'; warn_days: number; require_threat_model: boolean; scan_timeout: number; snippet_days?: number; require_letter?: boolean | null; letter_default?: boolean }

/** Configuración · Seguridad y entrega (S5): plazos, prioridad, bloqueo de Producción y avisos. */
export function DeliverySettingsPage() {
  const { data } = useApi<{ delivery: DeliverySettings; audits: AuditSettings }>('/org/configuracion')
  return (
    <ConfigLayout title="Seguridad y entrega" intro="Valores de toda la organización. Cada cambio queda en la auditoría con el valor anterior y el nuevo, y se aplica a los hallazgos nuevos.">
      {data ? <DeliverySettingsForm initial={data.delivery} /> : <p className="muted">Cargando…</p>}
      {data?.audits && <AuditSettingsForm initial={data.audits} />}
    </ConfigLayout>
  )
}

function DeliverySettingsForm({ initial }: { initial: DeliverySettings }) {
  const [v, setV] = useState(initial)
  const form = useSubmit()
  const num = (k: keyof DeliverySettings) => (e: ChangeEvent<HTMLInputElement>) => setV({ ...v, [k]: e.target.value === '' ? ('' as unknown as number) : Number(e.target.value) })
  const body = v

  return (
    <>
      <Card title="Plazos de corrección (SLA)">
        <div className="grid-form">
          <TextField label="Prioridad crítica" type="number" min={1} max={90} value={v.sla_critica} onChange={num('sla_critica')} hint="días" error={form.field('sla_critica')} />
          <TextField label="Prioridad alta" type="number" min={1} max={180} value={v.sla_alta} onChange={num('sla_alta')} hint="días" error={form.field('sla_alta')} />
          <TextField label="Prioridad media" type="number" min={1} max={365} value={v.sla_media} onChange={num('sla_media')} hint="días" error={form.field('sla_media')} />
          <TextField label="Prioridad baja" type="number" min={1} max={730} value={v.sla_baja} onChange={num('sla_baja')} hint="días" error={form.field('sla_baja')} />
        </div>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>El plazo se cuenta desde la primera vez que se vio el hallazgo.</p>
      </Card>
      <Card title="Cómo se calcula la prioridad">
        <div className="grid-form">
          <TextField label="CVSS para crítica" type="number" step={0.1} min={4} max={10} value={v.cvss_critical} onChange={num('cvss_critical')} hint="en activos de criticidad alta o crítica" error={form.field('cvss_critical')} />
          <TextField label="CVSS para alta" type="number" step={0.1} min={1} max={10} value={v.cvss_high} onChange={num('cvss_high')} error={form.field('cvss_high')} />
          <TextField label="EPSS para alta (%)" type="number" step={1} min={1} max={100} value={v.epss_high} onChange={num('epss_high')} hint="probabilidad de explotación en 30 días" error={form.field('epss_high')} />
        </div>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>Todo lo que esté en el catálogo KEV (explotado activamente) es siempre crítico.</p>
      </Card>
      <Card title="Entregas">
        <div className="grid-form">
          <SelectField label="Bloquea Producción desde" value={v.block_from} onChange={(e) => setV({ ...v, block_from: e.target.value as DeliverySettings['block_from'] })} error={form.field('block_from')}>
            <option value="critica">Crítica</option>
            <option value="alta">Alta</option>
            <option value="media">Media</option>
          </SelectField>
          <TextField label="Avisar antes de la entrega" type="number" min={1} max={30} value={v.warn_days} onChange={num('warn_days')} hint="días" error={form.field('warn_days')} />
        </div>
        <label style={{ display: 'flex', gap: 8, alignItems: 'flex-start', fontSize: 14 }}>
          <input type="checkbox" checked={!!v.require_threat_model} onChange={(e) => setV({ ...v, require_threat_model: e.target.checked })} />
          <span>
            Exigir modelo de amenazas aprobado antes de la fase de construcción
            <span className="muted" style={{ display: 'block', fontSize: 13 }}>Sin el modelo aprobado por el líder, la puerta «Modelo de amenazas aprobado» queda en rojo y el proyecto no avanza a Construcción.</span>
          </span>
        </label>
      </Card>
      <Card title="Escaneos y archivos">
        <div className="grid-form">
          <SelectField label="Tiempo máximo por defecto" value={String(v.scan_timeout)} onChange={(e) => setV({ ...v, scan_timeout: Number(e.target.value) })} error={form.field('scan_timeout')}>
            {[15, 30, 60].map((m) => <option key={m} value={m}>{m} minutos</option>)}
          </SelectField>
          <TextField label="Guardar archivos crudos" value="180 días" readOnly disabled hint="los hallazgos se conservan" />
          <TextField label="Guardar el fragmento de código de los hallazgos cerrados" type="number" min={90} max={1825} value={v.snippet_days ?? 365} onChange={num('snippet_days')} hint="días (de 90 a 1825); después se borra el fragmento y el hallazgo queda" error={form.field('snippet_days')} />
          <TextField label="Tamaño máximo de un resultado" value="20 MB" readOnly disabled />
        </div>
        {/* D-CARTA-2: la carta es opcional; la verificación del dominio o del servidor se pide siempre. */}
        <label style={{ display: 'flex', gap: 8, alignItems: 'flex-start', fontSize: 14 }}>
          <input type="checkbox" checked={v.require_letter ?? v.letter_default ?? true} onChange={(e) => setV({ ...v, require_letter: e.target.checked })} />
          <span>
            Pedir carta de autorización antes de revisar sitios web, API y servidores
            <span className="muted" style={{ display: 'block', fontSize: 13 }}>Sirve cuando se revisan sistemas de clientes. Si la apagas, igual hay que verificar el dominio o el servidor (DNS o archivo) y solo se revisan direcciones públicas; la revisión completa sigue pidiendo su política. Las cartas ya subidas se conservan.{v.require_letter === null || v.require_letter === undefined ? ` De fábrica: ${v.letter_default ? 'se pide (modo comercial)' : 'no se pide (modo interno)'}.` : ''}</span>
          </span>
        </label>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>El tiempo máximo se aplica a los perfiles de escaneo nuevos. El segundo factor de los administradores se cambia en Seguridad de acceso.</p>
      </Card>
      <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
        <Button variant="primary" disabled={form.busy} onClick={() => form.run(async () => (await api.put<{ message: string }>('/org/seguridad-entrega', body)).data.message)}>
          {form.busy ? 'Guardando…' : 'Guardar cambios'}
        </Button>
      </div>
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : form.error ? form.error.message : null}</Notice>
    </>
  )
}

type AuditSettings = { pass: number; observe: number; validity_months: number }

/** S11-3, S11-4: dictamen de las auditorías y vigencia del informe. */
function AuditSettingsForm({ initial }: { initial: AuditSettings }) {
  const [v, setV] = useState(initial)
  const form = useSubmit()
  const num = (k: keyof AuditSettings) => (e: ChangeEvent<HTMLInputElement>) => setV({ ...v, [k]: e.target.value === '' ? ('' as unknown as number) : Number(e.target.value) })

  return (
    <Card title="Auditorías: dictamen y vigencia">
      <div className="grid-form">
        <TextField label="Aprobado desde" type="number" min={50} max={100} value={v.pass} onChange={num('pass')} hint="puntaje" error={form.field('pass')} />
        <TextField label="Con observaciones desde" type="number" min={1} max={99} value={v.observe} onChange={num('observe')} hint="debajo: No aprobado" error={form.field('observe')} />
        <TextField label="Vigencia del informe" type="number" min={1} max={36} value={v.validity_months} onChange={num('validity_months')} hint="meses" error={form.field('validity_months')} />
      </div>
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>Se aplica a los informes que se emitan desde ahora. Con un hallazgo crítico abierto en el informe, la auditoría nunca sale «Aprobado».</p>
      <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
        <Button variant="primary" disabled={form.busy} onClick={() => form.run(async () => (await api.put<{ message: string }>('/org/auditorias', v)).data.message)}>
          {form.busy ? 'Guardando…' : 'Guardar dictamen'}
        </Button>
      </div>
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error ? form.error.message : null}</Notice>
    </Card>
  )
}
