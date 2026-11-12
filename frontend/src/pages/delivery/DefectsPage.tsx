import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Tabs } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import './delivery.css'

/**
 * S34b · Errores recurrentes (kit 1.8, LEC-01 a LEC-03): biblioteca de defectos de la organización (con curación), reglas
 * propias de Opengrep que el runner prueba antes de activarse y la reincidencia por tecnología, equipo y, solo con el
 * permiso, por persona. No es un ranking de personas.
 */

type Pattern = { id: number; title: string; root_cause: string; pattern: string; technology: string | null; impact: string; fix: string | null; regression_test: string | null; lesson: string | null; source_kind: string; source_id: number | null; status: 'borrador' | 'curada'; occurrences: number; last_seen: string | null }
type RuleRow = { id: number; rule_id: string; version: number; language: string; pattern_id: number | null; status: 'borrador' | 'activa' | 'retirada'; test_status: 'sin_probar' | 'en_prueba' | 'ok' | 'falla'; test_detail: string | null; tested_at: string | null }
type Group = { key: string; label: string; recurring: number; new: number }
type Data = {
  patterns: Pattern[]
  rules: { current: RuleRow; active_version: number | null; versions: number }[]
  recurrence: { days: number; total: number; recurring: number; by_technology: Group[]; by_team: Group[]; by_person: Group[] | null; by_pattern: Group[]; rules: { rule_id: string; version: number; pattern: string | null; since: string | null; before: number; after: number }[] }
  projects: { key: string; name: string }[]
  languages: string[]
}

const SOURCE: Record<string, string> = { hallazgo: 'Hallazgo', defecto: 'Defecto escapado', supervisor: 'Observación del supervisor', manual: 'Registrado a mano' }
const TEST: Record<RuleRow['test_status'], [string, 'ok' | 'crit' | 'media' | 'gris']> = { ok: ['Pasa sus casos', 'ok'], falla: ['No pasa sus casos', 'crit'], en_prueba: ['Probándose en el runner', 'media'], sin_probar: ['Sin probar', 'gris'] }

export function DefectsPage() {
  const page = useApi<Data>('/defectos')
  const [tab, setTab] = useState('biblioteca')
  const [toast, setToast] = useState<string | null>(null)
  const [editing, setEditing] = useState<Partial<Pattern> | null>(null)
  const [rule, setRule] = useState<null | { previous?: number; pattern?: number }>(null)
  const d = page.data
  const done = async (m: string) => { setToast(m); await page.reload() }
  const act = async (url: string, body: object, ok?: string) => {
    try { const r = await api.post<{ message: string }>(url, body); await done(ok ?? r.data.message) } catch (e) { setToast(readError(e).message) }
  }

  return (
    <AppShell crumb="Proyectos › Organización" title="Errores recurrentes" actions={d && tab === 'biblioteca' ? <Button variant="primary" onClick={() => setEditing({})}>Registrar defecto</Button> : d && tab === 'reglas' ? <Button variant="primary" onClick={() => setRule({})}>Nueva regla</Button> : undefined}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Aprender de los errores: cada defecto con su causa raíz y su lección, convertido en una regla propia probada, y la reincidencia por tecnología y equipo. Solo de esta organización. <Link to="/ayuda/errores-recurrentes">Cómo funciona</Link></p>
      {!d ? (
        page.error ? <EmptyState title="No tienes acceso a los errores recurrentes"><p className="muted">{page.error} Lo ven quienes tienen «Errores recurrentes» en algún proyecto (por ejemplo, líderes y seguridad).</p></EmptyState> : <LoadState loading={page.loading} onRetry={() => void page.reload()} />
      ) : (
        <>
          <Tabs items={[{ key: 'biblioteca', label: `Biblioteca (${d.patterns.length})` }, { key: 'reglas', label: `Reglas propias (${d.rules.length})` }, { key: 'reincidencia', label: 'Reincidencia' }]} current={tab} onChange={setTab} />
          {tab === 'biblioteca' && (
            <Card>
              {d.patterns.length === 0 ? <EmptyState title="La biblioteca está vacía"><p className="muted">Registra un defecto desde un hallazgo, un error con la etiqueta «defecto-produccion» o una observación confirmada del supervisor.</p></EmptyState> : (
                <div className="df-list">
                  {d.patterns.map((p) => (
                    <article key={p.id} className="df-item">
                      <header>
                        <b>{p.title}</b>
                        <Chip tone={p.status === 'curada' ? 'ok' : 'media'}>{p.status === 'curada' ? 'Curado' : 'Borrador'}</Chip>
                        <Chip tone={p.impact === 'critica' || p.impact === 'alta' ? 'alta' : 'baja'}>Impacto {p.impact}</Chip>
                        {p.technology && <Chip>{p.technology}</Chip>}
                        <span className="muted" style={{ fontSize: 12.5 }}>{SOURCE[p.source_kind]}{p.source_id ? ` #${p.source_id}` : ''} · {p.occurrences} aparición(es)</span>
                      </header>
                      <p><b>Causa raíz:</b> {p.root_cause}</p>
                      <p><b>Patrón:</b> <code>{p.pattern}</code></p>
                      {p.fix && <p><b>Corrección:</b> {p.fix}</p>}
                      {p.regression_test && <p><b>Prueba de regresión:</b> {p.regression_test}</p>}
                      {p.lesson && <p><b>Lección:</b> {p.lesson}</p>}
                      <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                        <Button small onClick={() => setEditing(p)}>Editar</Button>
                        {p.status === 'borrador' && <Button small onClick={() => void act(`/defectos/${p.id}/curar`, {})}>Marcar como curado</Button>}
                        <Button small onClick={() => setRule({ pattern: p.id })}>Convertir en regla</Button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
            </Card>
          )}
          {tab === 'reglas' && (
            <Card>
              <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Reglas de Opengrep de la organización. Cada versión se prueba sola en el runner de código: debe detectar todos sus casos positivos y ninguno negativo. Solo entonces se puede activar, y el runner la usa en los escaneos de esta organización (nunca en los de otra).</p>
              {d.rules.length === 0 ? <EmptyState title="Todavía no hay reglas propias"><p className="muted">Convierte una lección de la biblioteca en una regla.</p></EmptyState> : (
                <div className="t-wrap">
                  <table className="t">
                    <thead><tr><th>Regla</th><th>Lenguaje</th><th>Prueba</th><th>Estado</th><th /></tr></thead>
                    <tbody>
                      {d.rules.map(({ current: r, active_version, versions }) => (
                        <tr key={r.id}>
                          <td><b>{r.rule_id}</b> v{r.version}{versions > 1 ? <span className="muted"> ({versions} versiones{active_version && active_version !== r.version ? `, activa la v${active_version}` : ''})</span> : null}{r.pattern_id ? <div className="muted" style={{ fontSize: 12.5 }}>{d.patterns.find((p) => p.id === r.pattern_id)?.title}</div> : null}</td>
                          <td>{r.language}</td>
                          <td><Chip tone={TEST[r.test_status][1]}>{TEST[r.test_status][0]}</Chip>{r.test_detail && <div className="muted" style={{ fontSize: 12.5 }}>{r.test_detail}</div>}</td>
                          <td><Chip tone={r.status === 'activa' ? 'ok' : 'gris'}>{r.status === 'activa' ? 'Activa' : r.status === 'retirada' ? 'Retirada' : 'Borrador'}</Chip></td>
                          <td style={{ whiteSpace: 'nowrap' }}>
                            {r.status !== 'activa' && r.test_status === 'ok' && <Button small variant="primary" onClick={() => void act(`/defectos/reglas/${r.id}`, { action: 'aprobar' })}>Activar</Button>}
                            {r.test_status === 'falla' && <Button small onClick={() => void act(`/defectos/reglas/${r.id}`, { action: 'probar' })}>Volver a probar</Button>}
                            {r.status === 'activa' && <Button small onClick={() => void act(`/defectos/reglas/${r.id}`, { action: 'retirar' })}>Retirar</Button>}
                            <Button small onClick={() => setRule({ previous: r.id })}>Nueva versión</Button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Card>
          )}
          {tab === 'reincidencia' && <Recurrence data={d.recurrence} />}
        </>
      )}
      {editing && d && <PatternModal value={editing} projects={d.projects} onClose={() => setEditing(null)} onDone={async (m) => { setEditing(null); await done(m) }} />}
      {rule && d && <RuleModal previous={rule.previous} pattern={rule.pattern} languages={d.languages} patterns={d.patterns} onClose={() => setRule(null)} onDone={async (m) => { setRule(null); setTab('reglas'); await done(m) }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function Bars({ title, rows }: { title: string; rows: Group[] }) {
  const max = Math.max(1, ...rows.map((r) => r.recurring + r.new))
  return (
    <div>
      <b>{title}</b>
      {rows.length === 0 ? <div className="muted">Sin datos.</div> : (
        <ul className="df-bars">
          {rows.slice(0, 10).map((r) => (
            <li key={r.key}>
              <span className="df-bar-label">{r.label}</span>
              <span className="df-bar" aria-label={`${r.recurring} recurrentes y ${r.new} nuevos`}>
                <i className="rec" style={{ width: `${(100 * r.recurring) / max}%` }} />
                <i className="new" style={{ width: `${(100 * r.new) / max}%` }} />
              </span>
              <span className="muted">{r.recurring} rec. · {r.new} nuevos</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

function Recurrence({ data }: { data: Data['recurrence'] }) {
  return (
    <>
      <Card title={`Últimos ${data.days} días`}>
        <p style={{ margin: 0 }}><b>{data.total}</b> apariciones de defectos de la biblioteca · <b>{data.recurring}</b> recurrentes (el patrón ya estaba registrado cuando volvió a aparecer).</p>
        <p className="muted" style={{ margin: 0, fontSize: 12.5 }}><i className="df-key rec" /> Recurrentes <i className="df-key new" /> Nuevos</p>
        <div className="df-grid">
          <Bars title="Por tecnología" rows={data.by_technology} />
          <Bars title="Por equipo" rows={data.by_team} />
          <Bars title="Por defecto" rows={data.by_pattern} />
          {data.by_person && <Bars title="Por persona (solo con «Errores recurrentes»)" rows={data.by_person} />}
        </div>
      </Card>
      <Card title="Efecto de las reglas propias">
        {data.rules.length === 0 ? <span className="muted">Todavía no hay reglas activas ligadas a un defecto.</span> : (
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Regla</th><th>Defecto</th><th>Activa desde</th><th>90 días antes</th><th>Después</th></tr></thead>
              <tbody>{data.rules.map((r) => <tr key={r.rule_id + r.version}><td>{r.rule_id} v{r.version}</td><td>{r.pattern ?? '—'}</td><td>{r.since ?? '—'}</td><td>{r.before}</td><td>{r.after}{r.before > 0 && r.after === 0 ? <> <Chip tone="ok">dejó de aparecer</Chip></> : null}</td></tr>)}</tbody>
            </table>
          </div>
        )}
      </Card>
    </>
  )
}

function PatternModal({ value, projects, onClose, onDone }: { value: Partial<Pattern>; projects: { key: string; name: string }[]; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const editing = !!value.id
  const [v, setV] = useState({ title: value.title ?? '', root_cause: value.root_cause ?? '', pattern: value.pattern ?? '', technology: value.technology ?? '', impact: value.impact ?? 'media', fix: value.fix ?? '', regression_test: value.regression_test ?? '', lesson: value.lesson ?? '', project: projects[0]?.key ?? '', kind: 'hallazgo', source_id: '' })
  const [error, setError] = useState<string | null>(null)
  const set = (k: keyof typeof v, x: string) => setV({ ...v, [k]: x })
  const save = async () => {
    setError(null)
    const body = { title: v.title, root_cause: v.root_cause, pattern: v.pattern, technology: v.technology || null, impact: v.impact, fix: v.fix || null, regression_test: v.regression_test || null, lesson: v.lesson || null }
    try {
      const r = editing ? await api.patch<{ message: string }>(`/defectos/${value.id}`, body) : await api.post<{ message: string }>('/defectos', { ...body, project: v.project, kind: v.kind, source_id: v.kind === 'manual' ? null : Number(v.source_id) || null })
      await onDone(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  const text = (k: keyof typeof v, label: string) => <label className="fl">{label}<textarea className="in" rows={2} value={v[k]} onChange={(e) => set(k, e.target.value)} /></label>
  return (
    <Modal title={editing ? 'Editar defecto' : 'Registrar defecto'} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Guardar</Button></>}>
      {!editing && (
        <div className="ia-grid2">
          <SelectField label="Proyecto" value={v.project} onChange={(e) => set('project', e.target.value)}>{projects.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}</SelectField>
          <SelectField label="Origen" value={v.kind} onChange={(e) => set('kind', e.target.value)}>{Object.entries(SOURCE).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</SelectField>
          {v.kind !== 'manual' && <TextField label={v.kind === 'defecto' ? 'Número de la incidencia' : v.kind === 'hallazgo' ? 'Número del hallazgo' : 'Número de la observación'} value={v.source_id} onChange={(e) => set('source_id', e.target.value)} inputMode="numeric" />}
        </div>
      )}
      <TextField label="Título" value={v.title} onChange={(e) => set('title', e.target.value)} />
      {text('root_cause', 'Causa raíz')}
      {text('pattern', 'Patrón (cómo se reconoce en el código, sin datos de clientes)')}
      <div className="ia-grid2">
        <TextField label="Tecnología" value={v.technology} onChange={(e) => set('technology', e.target.value)} hint="Por ejemplo Laravel, React o Android" />
        <SelectField label="Impacto" value={v.impact} onChange={(e) => set('impact', e.target.value)}>{['critica', 'alta', 'media', 'baja'].map((x) => <option key={x} value={x}>{x}</option>)}</SelectField>
      </div>
      {text('fix', 'Corrección')}
      {text('regression_test', 'Prueba de regresión')}
      {text('lesson', 'Lección aprendida')}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

const RULE_EXAMPLE = `rules:
  - message: Consulta SQL armada con texto del usuario
    severity: ERROR
    pattern: DB::select("..." . $X)`

function RuleModal({ previous, pattern, languages, patterns, onClose, onDone }: { previous?: number; pattern?: number; languages: string[]; patterns: Pattern[]; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const prev = useApi<{ body: string; language: string; positive: string[]; negative: string[]; pattern_id: number | null }>(previous ? `/defectos/reglas/${previous}` : '')
  const base = previous ? prev.data : null
  const [v, setV] = useState<{ language: string; body: string; positive: string; negative: string; pattern: string } | null>(null)
  const val = v ?? { language: base?.language ?? 'php', body: base?.body ?? RULE_EXAMPLE, positive: (base?.positive ?? ['']).join('\n---\n'), negative: (base?.negative ?? ['']).join('\n---\n'), pattern: String(base?.pattern_id ?? pattern ?? '') }
  const set = (k: keyof typeof val, x: string) => setV({ ...val, [k]: x })
  const [error, setError] = useState<string | null>(null)
  const split = (s: string) => s.split(/\n-{3,}\n/).map((x) => x.trim()).filter(Boolean)
  const save = async () => {
    setError(null)
    try {
      const r = await api.post<{ message: string }>('/defectos/reglas', { previous_id: previous ?? null, pattern_id: Number(val.pattern) || null, language: val.language, body: val.body, positive: split(val.positive), negative: split(val.negative) })
      await onDone(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  if (previous && !base) return <Modal title="Nueva versión" open onClose={onClose}><LoadState loading={prev.loading} error={prev.error} /></Modal>
  return (
    <Modal title={previous ? 'Nueva versión de la regla' : 'Nueva regla propia'} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Guardar y probar</Button></>}>
      <div className="ia-grid2">
        <SelectField label="Lenguaje" value={val.language} onChange={(e) => set('language', e.target.value)}>{languages.map((l) => <option key={l} value={l}>{l}</option>)}</SelectField>
        <SelectField label="Defecto de la biblioteca" value={val.pattern} onChange={(e) => set('pattern', e.target.value)}><option value="">Ninguno</option>{patterns.map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}</SelectField>
      </div>
      <label className="fl">Regla (YAML de Opengrep; GestivaPro le pone el nombre y el lenguaje)<textarea className="in ia-json" rows={7} value={val.body} onChange={(e) => set('body', e.target.value)} spellCheck={false} /></label>
      <label className="fl">Casos positivos: código que debe detectar (separa varios con una línea «---»)<textarea className="in ia-json" rows={5} value={val.positive} onChange={(e) => set('positive', e.target.value)} spellCheck={false} /></label>
      <label className="fl">Casos negativos: código correcto que no debe detectar<textarea className="in ia-json" rows={5} value={val.negative} onChange={(e) => set('negative', e.target.value)} spellCheck={false} /></label>
      <span className="muted" style={{ fontSize: 12.5 }}>Cada versión se prueba sola en el runner de código. Solo se puede activar si detecta todos los positivos y ningún negativo.</span>
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
