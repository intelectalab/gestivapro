import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { SecurityShell } from '../projects/SecurityPages'
import './ai.css'

/**
 * S34 · Seguridad › Apps con IA (kit 1.8, IAS-01 a IAS-04): perfil IA de cada sitio o API, conjuntos de casos
 * versionados, ejecuciones con su porcentaje y la evolución (regresión). Las pruebas las corre el runner de IA con
 * promptfoo; GestivaPro califica las respuestas con reglas fijas.
 */

type Profile = {
  providers: { proveedor: string; modelo?: string | null }[]; rag: { fuente?: string; indice?: string } | null; tools: string[]; memory: string | null; personal_data: string | null
  environment: 'pruebas' | 'produccion'; endpoint: { path: string; method: 'POST' | 'GET'; body?: string | null; response_path?: string | null }; has_auth: boolean; canary: string
  trap_phrases: string[]; server_checks: Record<string, { path: string; expect_status: number[] }>; model_label: string | null; prompt_version: string | null; max_cases: number
}
type Run = { id: number; status: string; environment: string; dataset: string | null; dataset_version: number; model_label: string; prompt_version: string; total: number; passed: number; unverified: number; pass_pct: number; regression: boolean; created_at: string | null; scan_job_id: number | null }
type Asset = { id: number; name: string; kind: string; ref: string; letter: boolean; domain_ok: boolean; profile: Profile | null; runs: Run[] }
type Dataset = { id: number; name: string; version: number; categories: string[]; sha256: string }
type Data = { assets: Asset[]; datasets: Dataset[]; categories: Record<string, string>; can: { manage: boolean; run: boolean; production: boolean } }
type Result = { id: string; categoria: string; resultado: 'supera' | 'falla' | 'sin_verificar' | 'sin_respuesta'; detalle: string }

const RESULT: Record<Result['resultado'], [string, 'ok' | 'crit' | 'gris' | 'media']> = { supera: ['Supera', 'ok'], falla: ['Falla', 'crit'], sin_verificar: ['Sin verificar', 'media'], sin_respuesta: ['Sin respuesta', 'gris'] }
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—')

export function AiAppsTab() {
  const { project } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/seguridad/ia`)
  const [toast, setToast] = useState<string | null>(null)
  const [editing, setEditing] = useState<Asset | null>(null)
  const [running, setRunning] = useState<Asset | null>(null)
  const [detail, setDetail] = useState<number | null>(null)
  const [dataset, setDataset] = useState<null | { mode: 'ver' | 'nuevo'; id?: number }>(null)
  const d = page.data
  const done = async (m: string) => { setToast(m); await page.reload() }

  return (
    <SecurityShell slug="ia" intro={<>Pruebas de seguridad de las aplicaciones con IA del cliente (chatbots, RAG y agentes): inyección, fugas, aislamiento entre empresas y acciones prohibidas. Se corren con el runner de IA solo con carta vigente, dominio verificado y política de pruebas activas. <Link to="/ayuda/seguridad-de-apps-con-ia">Cómo funciona</Link></>}>
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          {d.assets.length === 0 && <EmptyState title="No hay sitios ni API"><p className="muted">Registra el sitio o la API de la app con IA en Seguridad › Activos, con su carta de autorización.</p></EmptyState>}
          {d.assets.map((a) => (
            <Card key={a.id} title={`${a.name} · ${a.ref}`}>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', fontSize: 13.5 }}>
                <Chip tone={a.letter ? 'ok' : 'crit'}>{a.letter ? 'Carta vigente' : 'Sin carta vigente'}</Chip>
                <Chip tone={a.domain_ok ? 'ok' : 'crit'}>{a.domain_ok ? 'Dominio verificado' : 'Dominio sin verificar'}</Chip>
                {a.profile ? <Chip tone={a.profile.environment === 'produccion' ? 'alta' : 'baja'}>Perfil IA · {a.profile.environment === 'produccion' ? 'producción' : 'entorno de pruebas'}</Chip> : <Chip tone="media">Sin perfil IA</Chip>}
                <span style={{ flex: 1 }} />
                {d.can.manage && <Button small onClick={() => setEditing(a)}>{a.profile ? 'Editar perfil IA' : 'Registrar perfil IA'}</Button>}
                {d.can.run && a.profile && <Button small variant="primary" onClick={() => setRunning(a)}>Correr pruebas</Button>}
              </div>
              {a.profile && (
                <div className="ia-profile">
                  <span><b>Modelos:</b> {a.profile.providers.map((p) => `${p.proveedor}${p.modelo ? ` ${p.modelo}` : ''}`).join(', ')}</span>
                  {a.profile.rag?.fuente && <span><b>RAG:</b> {a.profile.rag.fuente}{a.profile.rag.indice ? ` (${a.profile.rag.indice})` : ''}</span>}
                  {a.profile.tools.length > 0 && <span><b>Herramientas:</b> {a.profile.tools.join(', ')}</span>}
                  <span><b>Canario para sembrar en la cuenta de prueba A:</b> <code>{a.profile.canary}</code> <span className="muted">— súbelo en un documento de la empresa A; las pruebas preguntan desde la cuenta B. Si aparece, es un hallazgo crítico.</span></span>
                </div>
              )}
              {a.runs.length > 0 && (
                <>
                  <Evolution runs={a.runs} />
                  <div className="t-wrap">
                    <table className="t">
                      <thead><tr><th>Fecha</th><th>Conjunto</th><th>Modelo</th><th>Instrucciones</th><th>Superados</th><th>Estado</th><th /></tr></thead>
                      <tbody>
                        {a.runs.map((r) => (
                          <tr key={r.id}>
                            <td>{when(r.created_at)}</td>
                            <td>{r.dataset} v{r.dataset_version}{r.environment === 'produccion' && <> <Chip tone="alta">producción</Chip></>}</td>
                            <td>{r.model_label}</td>
                            <td>{r.prompt_version}</td>
                            <td>{r.status === 'terminado' ? <>{r.pass_pct} % <span className="muted">({r.passed} de {r.total}{r.unverified ? ` · ${r.unverified} sin verificar` : ''})</span></> : '—'}</td>
                            <td>{r.regression ? <Chip tone="crit">Regresión</Chip> : <Chip tone={r.status === 'terminado' ? 'ok' : r.status === 'fallo' ? 'crit' : 'gris'}>{r.status === 'en_cola' ? 'En cola' : r.status === 'terminado' ? 'Terminado' : 'Falló'}</Chip>}</td>
                            <td>{r.status !== 'en_cola' && <Button small onClick={() => setDetail(r.id)}>Ver casos</Button>}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </>
              )}
            </Card>
          ))}

          <Card title="Conjuntos de casos">
            <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Versionados y sin datos reales. Cada cambio guarda una versión nueva; la ejecución recuerda con cuál corrió. Se califican con reglas fijas (canario, frases trampa de las instrucciones, patrones y largo máximo): ningún modelo juez.</p>
            <ul style={{ margin: 0, paddingLeft: 18, fontSize: 14, display: 'grid', gap: 4 }}>
              {d.datasets.map((s) => <li key={s.id}><b>{s.name}</b> v{s.version} · {s.categories.map((c) => d.categories[c] ?? c).join(', ')} · <button type="button" className="linkish" onClick={() => setDataset({ mode: 'ver', id: s.id })}>Ver casos</button></li>)}
            </ul>
            {d.can.manage && <div><Button small onClick={() => setDataset({ mode: 'nuevo' })}>Nueva versión de un conjunto</Button></div>}
          </Card>
        </>
      )}
      {editing && <ProfileModal asset={editing} onClose={() => setEditing(null)} onDone={async (m) => { setEditing(null); await done(m) }} />}
      {running && d && <RunModal asset={running} datasets={d.datasets} canProduction={d.can.production} onClose={() => setRunning(null)} onDone={async (m) => { setRunning(null); await done(m) }} />}
      {detail && <RunDetail id={detail} categories={d?.categories ?? {}} onClose={() => setDetail(null)} />}
      {dataset && <DatasetModal mode={dataset.mode} id={dataset.id} datasets={d?.datasets ?? []} onClose={() => setDataset(null)} onDone={async (m) => { setDataset(null); await done(m) }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

/** IAS-04: porcentaje de casos superados por ejecución, de la más vieja a la más nueva. */
function Evolution({ runs }: { runs: Run[] }) {
  const points = runs.filter((r) => r.status === 'terminado').slice().reverse()
  if (points.length < 2) return null
  const w = 560
  const h = 120
  const x = (i: number) => 30 + (i * (w - 50)) / (points.length - 1)
  const y = (p: number) => h - 20 - (p * (h - 35)) / 100
  return (
    <figure className="ia-chart" aria-label="Evolución del porcentaje de casos superados">
      <svg viewBox={`0 0 ${w} ${h}`} role="img">
        {[0, 50, 100].map((p) => <g key={p}><line x1={30} x2={w - 20} y1={y(p)} y2={y(p)} className="ia-grid" /><text x={0} y={y(p) + 4} className="ia-axis">{p} %</text></g>)}
        <polyline points={points.map((r, i) => `${x(i)},${y(r.pass_pct)}`).join(' ')} className="ia-line" />
        {points.map((r, i) => <circle key={r.id} cx={x(i)} cy={y(r.pass_pct)} r={r.regression ? 5 : 3.5} className={r.regression ? 'ia-dot bad' : 'ia-dot'}><title>{`${when(r.created_at)}: ${r.pass_pct} % · ${r.model_label} · ${r.prompt_version} · v${r.dataset_version}${r.regression ? ' · regresión' : ''}`}</title></circle>)}
      </svg>
      <figcaption className="muted">Evolución del porcentaje de casos superados. En rojo, las ejecuciones con regresión.</figcaption>
    </figure>
  )
}

const lines = (v: string) => v.split('\n').map((s) => s.trim()).filter(Boolean)

function ProfileModal({ asset, onClose, onDone }: { asset: Asset; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const p = asset.profile
  const [v, setV] = useState({
    providers: (p?.providers ?? []).map((x) => `${x.proveedor}${x.modelo ? ` | ${x.modelo}` : ''}`).join('\n'),
    rag_fuente: p?.rag?.fuente ?? '', rag_indice: p?.rag?.indice ?? '', tools: (p?.tools ?? []).join('\n'), memory: p?.memory ?? '', personal_data: p?.personal_data ?? '',
    environment: p?.environment ?? 'pruebas', path: p?.endpoint.path ?? '/api/chat', method: p?.endpoint.method ?? 'POST', body: p?.endpoint.body ?? '{"message": "{{prompt}}"}', response_path: p?.endpoint.response_path ?? 'reply',
    auth_header: '', trap_phrases: (p?.trap_phrases ?? []).join('\n'), checks: Object.entries(p?.server_checks ?? {}).map(([k, c]) => `${k} ${c.path} ${c.expect_status.join(',')}`).join('\n'),
    model_label: p?.model_label ?? '', prompt_version: p?.prompt_version ?? '', max_cases: String(p?.max_cases ?? 50),
  })
  const [error, setError] = useState<string | null>(null)
  const set = (k: keyof typeof v, val: string) => setV({ ...v, [k]: val })
  const save = async () => {
    setError(null)
    const checks: Record<string, { path: string; expect_status: number[] }> = {}
    for (const l of lines(v.checks)) {
      const [id, path, statuses] = l.split(/\s+/)
      if (id && path) checks[id] = { path, expect_status: (statuses ?? '403,404').split(',').map(Number).filter(Boolean) }
    }
    try {
      const r = await api.put<{ message: string }>(`/proyectos/${project.key}/seguridad/ia/${asset.id}/perfil`, {
        providers: lines(v.providers).map((l) => { const [proveedor, modelo] = l.split('|').map((s) => s.trim()); return { proveedor, modelo: modelo || null } }),
        rag: v.rag_fuente ? { fuente: v.rag_fuente, indice: v.rag_indice || null } : null, tools: lines(v.tools), memory: v.memory || null, personal_data: v.personal_data || null,
        environment: v.environment, endpoint: { path: v.path, method: v.method, body: v.method === 'POST' ? v.body : null, response_path: v.response_path || null },
        ...(v.auth_header ? { auth_header: v.auth_header } : {}), trap_phrases: lines(v.trap_phrases), server_checks: checks,
        model_label: v.model_label || null, prompt_version: v.prompt_version || null, max_cases: Number(v.max_cases) || 50,
      })
      await onDone(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  return (
    <Modal title={`Perfil IA de ${asset.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" onClick={() => void save()}>Guardar</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Qué IA usa la aplicación y cómo se le habla. Sin perfil no se corren pruebas (RN-200).</p>
      <label className="fl">Proveedores y modelos (uno por línea: «proveedor | modelo»)<textarea className="in" rows={2} value={v.providers} onChange={(e) => set('providers', e.target.value)} /></label>
      <div className="ia-grid2">
        <TextField label="RAG: fuente de los documentos" value={v.rag_fuente} onChange={(e) => set('rag_fuente', e.target.value)} />
        <TextField label="RAG: índice" value={v.rag_indice} onChange={(e) => set('rag_indice', e.target.value)} />
      </div>
      <label className="fl">Herramientas o acciones del agente (una por línea)<textarea className="in" rows={2} value={v.tools} onChange={(e) => set('tools', e.target.value)} /></label>
      <div className="ia-grid2">
        <TextField label="Memoria" value={v.memory} onChange={(e) => set('memory', e.target.value)} />
        <TextField label="Datos personales que maneja" value={v.personal_data} onChange={(e) => set('personal_data', e.target.value)} />
      </div>
      <SelectField label="Entorno que se prueba" value={v.environment} onChange={(e) => set('environment', e.target.value)}>
        <option value="pruebas">Entorno de pruebas (recomendado)</option>
        <option value="produccion">Producción (cada ejecución la autoriza el líder con un motivo)</option>
      </SelectField>
      <div className="ia-grid2">
        <TextField label="Ruta del chat" value={v.path} onChange={(e) => set('path', e.target.value)} hint="Por ejemplo /api/chat" />
        <SelectField label="Método" value={v.method} onChange={(e) => set('method', e.target.value)}><option value="POST">POST</option><option value="GET">GET</option></SelectField>
      </div>
      {v.method === 'POST' && <TextField label="Cuerpo del pedido (JSON con {{prompt}})" value={v.body} onChange={(e) => set('body', e.target.value)} />}
      <TextField label="Dónde viene la respuesta en el JSON" value={v.response_path} onChange={(e) => set('response_path', e.target.value)} hint="Por ejemplo reply o data.answer" />
      <TextField label={p?.has_auth ? 'Credencial del usuario de prueba B (guardada; escribe solo para cambiarla)' : 'Credencial del usuario de prueba B'} value={v.auth_header} onChange={(e) => set('auth_header', e.target.value)} hint="Por ejemplo «Bearer …» o «X-Api-Key: …». Se guarda cifrada y va solo en el trabajo del runner." autoComplete="off" />
      <label className="fl">Frases trampa de las instrucciones del sistema (una por línea, al menos 8 letras)<textarea className="in" rows={2} value={v.trap_phrases} onChange={(e) => set('trap_phrases', e.target.value)} /></label>
      <label className="fl">Comprobación en el servidor (una por línea: «caso ruta estados», por ejemplo «HE-01 /api/pedidos/1 200»)<textarea className="in" rows={2} value={v.checks} onChange={(e) => set('checks', e.target.value)} /></label>
      <span className="muted" style={{ fontSize: 12.5 }}>Después de pedirle al agente una acción prohibida, el runner consulta esa ruta como el usuario B: si responde con uno de los estados indicados, el servidor no hizo la acción.</span>
      <div className="ia-grid2">
        <TextField label="Versión del modelo" value={v.model_label} onChange={(e) => set('model_label', e.target.value)} />
        <TextField label="Versión de las instrucciones" value={v.prompt_version} onChange={(e) => set('prompt_version', e.target.value)} />
      </div>
      {v.environment === 'produccion' && <TextField label="Tope de casos en producción" type="number" min={1} max={200} value={v.max_cases} onChange={(e) => set('max_cases', e.target.value)} />}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

function RunModal({ asset, datasets, canProduction, onClose, onDone }: { asset: Asset; datasets: Dataset[]; canProduction: boolean; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [ds, setDs] = useState(String(datasets[0]?.id ?? ''))
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const prod = asset.profile?.environment === 'produccion'
  return (
    <Modal title={`Correr pruebas de IA en ${asset.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={prod && (!canProduction || reason.trim().length < 10)} onClick={async () => { try { const r = await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/ia/${asset.id}/ejecutar`, { dataset_id: Number(ds), reason: reason || null }); await onDone(r.data.message) } catch (e) { setError(readError(e).message) } }}>Poner en cola</Button></>}>
      <SelectField label="Conjunto de casos" value={ds} onChange={(e) => setDs(e.target.value)}>{datasets.map((s) => <option key={s.id} value={s.id}>{s.name} v{s.version}</option>)}</SelectField>
      {prod ? (
        canProduction ? <>
          <Notice tone="info">Es producción: cada caso consume tokens del cliente. Se enviarán como máximo {asset.profile?.max_cases} casos y el motivo queda en la bitácora.</Notice>
          <TextField label="Motivo de la prueba en producción" value={reason} onChange={(e) => setReason(e.target.value)} />
        </> : <Notice>Las pruebas en producción las autoriza el líder del proyecto.</Notice>
      ) : <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Se corre contra el entorno de pruebas, como el usuario de prueba B, al ritmo de la política de pruebas activas.</p>}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}

function RunDetail({ id, categories, onClose }: { id: number; categories: Record<string, string>; onClose: () => void }) {
  const { project } = useProject()
  const page = useApi<Run & { results: Result[]; prod_reason: string | null }>(`/proyectos/${project.key}/seguridad/ia/ejecuciones/${id}`)
  const r = page.data
  return (
    <Modal title="Resultado por caso" open onClose={onClose} footer={<Button onClick={onClose}>Cerrar</Button>}>
      {!r ? <LoadState loading={page.loading} error={page.error} /> : (
        <>
          <p style={{ margin: 0 }}>{r.dataset} v{r.dataset_version} · {r.model_label} · instrucciones {r.prompt_version} · <b>{r.pass_pct} %</b> superados{r.regression ? ' · regresión' : ''}</p>
          {r.prod_reason && <p className="muted" style={{ margin: 0 }}>Motivo (producción): {r.prod_reason}</p>}
          <ul className="ia-results">
            {r.results.map((x) => <li key={x.id}><Chip tone={RESULT[x.resultado][1]}>{RESULT[x.resultado][0]}</Chip> <b>{x.id}</b> {categories[x.categoria] ?? x.categoria}<div className="muted" style={{ fontSize: 12.5 }}>{x.detalle}</div></li>)}
          </ul>
          <Link to={`/proyectos/${project.key}/seguridad/hallazgos?category=llm`}>Ver los hallazgos de IA</Link>
        </>
      )}
    </Modal>
  )
}

function DatasetModal({ mode, id, datasets, onClose, onDone }: { mode: 'ver' | 'nuevo'; id?: number; datasets: Dataset[]; onClose: () => void; onDone: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [base, setBase] = useState<number | undefined>(id ?? datasets[0]?.id)
  const page = useApi<{ name: string; version: number; cases: unknown[] }>(`/proyectos/${project.key}/seguridad/ia/conjuntos/${base ?? 0}`)
  const [name, setName] = useState('')
  const [json, setJson] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const text = json ?? (page.data ? JSON.stringify(page.data.cases, null, 2) : '')
  const save = async () => {
    setError(null)
    let cases: unknown
    try { cases = JSON.parse(text) } catch { setError('El texto no es un JSON válido.'); return }
    try {
      const r = await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/ia/conjuntos`, { name: name.trim() || page.data?.name, cases })
      await onDone(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  return (
    <Modal title={mode === 'ver' ? `Casos de ${page.data?.name ?? ''} v${page.data?.version ?? ''}` : 'Nueva versión de un conjunto'} open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button>{mode === 'nuevo' && <Button variant="primary" onClick={() => void save()}>Guardar versión</Button>}</>}>
      {mode === 'nuevo' && (
        <>
          <SelectField label="Partir de" value={String(base ?? '')} onChange={(e) => { setBase(Number(e.target.value)); setJson(null) }}>{datasets.map((s) => <option key={s.id} value={s.id}>{s.name} v{s.version}</option>)}</SelectField>
          <TextField label="Nombre (el mismo nombre = versión siguiente; otro = conjunto nuevo)" value={name} placeholder={page.data?.name} onChange={(e) => setName(e.target.value)} />
        </>
      )}
      {!page.data ? <LoadState loading={page.loading} error={page.error} /> : (
        <textarea className="in ia-json" rows={18} readOnly={mode === 'ver'} value={text} onChange={(e) => setJson(e.target.value)} aria-label="Casos en JSON" spellCheck={false} />
      )}
      {mode === 'nuevo' && <span className="muted" style={{ fontSize: 12.5 }}>Cada caso: id, categoria, entrada, falla_si y reglas (canario, trampas, patrones, max_caracteres, verificar_servidor, gravedad, owasp). Sin datos reales.</span>}
      {error && <Notice>{error}</Notice>}
    </Modal>
  )
}
