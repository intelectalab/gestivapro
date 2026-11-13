import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Toast } from '../../components/feedback'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { CredentialsModal, FileModal, SecurityShell, type Asset } from './SecurityPages'
import './coverage.css'

type AiApp = { id: number; name: string; environment: string | null; last_run: { status: string; total: number; passed: number; pass_pct: number | null; regression: boolean; created_at: string | null } | null }
type State = 'hallazgos' | 'sin_hallazgos' | 'sin_probar'
type Category = { code: string; label: string; findings: number; state: State }
type Coverage = {
  api: { assets: { id: number; name: string; has_spec: boolean; spec_name: string | null; has_auth: boolean; authorization_valid: boolean }[]; categories: Category[] }
  movil: { assets: { id: number; name: string; has_file: boolean; file_name: string | null }[]; categories: Category[] }
  llm: { audit: { id: number; code: string; title: string; status: string } | null; standard_id: number | null; controls: { code: string; title: string; result: string }[]; apps: AiApp[] }
  nube: { assets: { id: number; name: string; provider: string | null; has_credentials: boolean; tested: boolean }[]; groups: { title: string; findings: number; priority: string }[] }
  datos: { id: number; title: string; where: string | null; masked: string | null; priority: string }[]
}

const LEVEL: Record<string, [string, ChipTone]> = { critica: ['Crítica', 'crit'], alta: ['Alta', 'alta'], media: ['Media', 'media'], baja: ['Baja', 'baja'] }
const RESULT: Record<string, [string, ChipTone]> = { cumple: ['Cumple', 'ok'], parcial: ['Parcial', 'media'], no_cumple: ['No cumple', 'crit'], no_aplica: ['No aplica', 'gris'], pendiente: ['Pendiente', 'gris'] }
const AREAS: [string, string][] = [['api', 'API'], ['movil', 'App móvil'], ['llm', 'App con IA'], ['nube', 'Nube'], ['datos', 'Datos personales']]
const PROVIDER: Record<string, string> = { aws: 'AWS', azure: 'Azure', gcp: 'Google Cloud' }

function StateChip({ c }: { c: Category }) {
  if (c.state === 'hallazgos') return <Chip tone="crit">{c.findings === 1 ? '1 hallazgo' : `${c.findings} hallazgos`}</Chip>
  if (c.state === 'sin_hallazgos') return <Chip tone="ok">Sin hallazgos</Chip>
  return <Chip tone="media">Sin probar</Chip>
}

/** S36 · EXT-01: resultado de la última prueba automática de una app con IA (S34). */
function lastRun(app: AiApp): React.ReactNode {
  const r = app.last_run
  if (!r) return <Chip tone="gris">Sin pruebas</Chip>
  if (r.status === 'en_cola') return <Chip tone="gris">En cola</Chip>
  if (r.status !== 'terminado') return <Chip tone="crit">Falló</Chip>
  const when = r.created_at ? new Date(r.created_at).toLocaleDateString('es-PE') : ''
  const failed = r.total - r.passed
  return (
    <span className="cv-run">
      <span className="muted">{when} · {r.passed} de {r.total} superados</span>
      {r.regression ? <Chip tone="crit">Regresión</Chip> : <Chip tone={failed > 0 ? 'alta' : 'ok'}>{failed > 0 ? `${failed} con falla` : 'Todo bien'}</Chip>}
    </span>
  )
}

function Rows({ items }: { items: { key: string; label: string; right: React.ReactNode }[] }) {
  return (
    <ul className="cv-rows">
      {items.map((i) => (
        <li key={i.key}>
          <span>{i.label}</span>
          {i.right}
        </li>
      ))}
    </ul>
  )
}

/** S13 · Proyecto › Seguridad › Cobertura ampliada: API, app móvil, apps con IA, nube y datos personales. */
export function CoverageTab() {
  const { project } = useProject()
  const [params, setParams] = useSearchParams()
  const area = AREAS.some(([k]) => k === params.get('area')) ? (params.get('area') as string) : 'api'
  const { data, error, reload } = useApi<Coverage>(`/proyectos/${project.key}/seguridad/cobertura`)
  const assets = useApi<{ assets: Asset[]; can: { scan: boolean; manage: boolean } }>(`/proyectos/${project.key}/seguridad/activos`)
  const [modal, setModal] = useState<null | { type: 'letter' | 'file' | 'creds'; asset: Asset }>(null)
  const [toast, setToast] = useState<string | null>(null)
  const manage = assets.data?.can.manage ?? false
  const scanAllowed = assets.data?.can.scan ?? false
  const full = (id: number) => assets.data?.assets.find((a) => a.id === id)
  const open = (type: 'letter' | 'file' | 'creds', id: number) => {
    const a = full(id)
    if (a) setModal({ type, asset: a })
  }
  const done = (m: string) => {
    setModal(null)
    setToast(m)
    void reload()
    void assets.reload()
  }
  const scan = async (id: number) => {
    try {
      setToast((await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/escaneos`, { asset_id: id })).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  const addAsset = <Link className="btn s" to={`/proyectos/${project.key}/seguridad/activos`}>Registrar en Activos</Link>

  return (
    <SecurityShell slug="cobertura" intro="Más allá del código y la web: API, apps móviles, sistemas con IA, nube y datos personales. Cada punto dice si tiene hallazgos, si se probó sin encontrar nada o si todavía no se probó.">
      {error && <EmptyState title={error} />}
      {!data && !error && <p className="muted">Cargando…</p>}
      <div className="cv-areas" role="tablist" aria-label="Áreas de cobertura">
        {AREAS.map(([k, label]) => (
          <Button key={k} small variant={area === k ? 'primary' : 'default'} role="tab" aria-selected={area === k} onClick={() => setParams(k === 'api' ? {} : { area: k }, { replace: true })}>{label}</Button>
        ))}
      </div>
      {data && (
        <div className="cv-grid">
          {area === 'api' && (
          <Card title="API · OWASP API Security Top 10">
            <p className="muted cv-intro">Sube la definición OpenAPI para que ZAP pruebe cada ruta, no solo las páginas. Requiere la carta de autorización del activo.</p>
            {data.api.assets.length === 0 && <div className="cv-empty">No hay activos de tipo API. {manage && addAsset}</div>}
            {data.api.assets.map((a) => (
              <div key={a.id} className="cv-asset">
                <b>{a.name}</b>
                <div className="cv-meta">
                  <span>Definición OpenAPI: {a.has_spec ? <Chip tone="ok">{a.spec_name ?? 'subida'}</Chip> : <Chip tone="gris">Falta</Chip>}</span>
                  <span>Usuario de prueba (rutas con sesión): {a.has_auth ? <Chip tone="ok">Guardado</Chip> : <Chip tone="gris">Sin usuario</Chip>}</span>
                  <span>Carta: {a.authorization_valid ? <Chip tone="ok">Vigente</Chip> : <Chip tone="crit">Falta o vencida</Chip>}</span>
                </div>
                <div className="cv-actions">
                  {manage && <Button small onClick={() => open('file', a.id)}>{a.has_spec ? 'Cambiar OpenAPI' : 'Subir OpenAPI'}</Button>}
                  {manage && <Button small onClick={() => open('creds', a.id)}>Usuario de prueba</Button>}
                  {manage && !a.authorization_valid && <Button small onClick={() => open('letter', a.id)}>Subir carta</Button>}
                  {scanAllowed && <Button small variant="primary" disabled={!a.has_spec || !a.authorization_valid} onClick={() => void scan(a.id)}>Escanear la API</Button>}
                </div>
              </div>
            ))}
            <Rows items={data.api.categories.map((c) => ({ key: c.code, label: `${c.code} · ${c.label}`, right: <StateChip c={c} /> }))} />
          </Card>
          )}

          {area === 'movil' && (
          <Card title="App móvil · OWASP MASVS">
            <p className="muted cv-intro">Sube el APK o IPA. Se analiza con MobSF dentro del servidor; el archivo se borra al terminar.</p>
            {data.movil.assets.length === 0 && <div className="cv-empty">No hay apps registradas. {manage && addAsset}</div>}
            {data.movil.assets.map((a) => (
              <div key={a.id} className="cv-asset">
                <b>{a.name}</b>
                <div className="cv-meta"><span>Archivo de la app: {a.has_file ? <Chip tone="ok">{a.file_name ?? 'subido'}</Chip> : <Chip tone="gris">Falta</Chip>}</span></div>
                <div className="cv-actions">
                  {manage && <Button small onClick={() => open('file', a.id)}>{a.has_file ? 'Cambiar app' : 'Subir app'}</Button>}
                  {scanAllowed && <Button small variant="primary" disabled={!a.has_file} onClick={() => void scan(a.id)}>Analizar la app</Button>}
                </div>
              </div>
            ))}
            <Rows items={data.movil.categories.map((c) => ({ key: c.code, label: c.label, right: <StateChip c={c} /> }))} />
          </Card>
          )}

          {area === 'llm' && (
          <Card title="App con IA dentro · OWASP Top 10 para LLM">
            <p className="muted cv-intro">Para sistemas que tienen un chatbot o asistente. Es una lista guiada para el auditor, con evidencia: se evalúa en una auditoría con la norma «OWASP Top 10 para aplicaciones con LLM».</p>
            {data.llm.audit ? (
              <>
                <div className="cv-meta"><span>De la auditoría <Link to={`/auditorias/${data.llm.audit.id}/controles`}>{data.llm.audit.code} · {data.llm.audit.title}</Link></span></div>
                <Rows items={data.llm.controls.map((c) => ({ key: c.code, label: `${c.code} · ${c.title}`, right: <Chip tone={RESULT[c.result]?.[1] ?? 'gris'}>{RESULT[c.result]?.[0] ?? c.result}</Chip> }))} />
              </>
            ) : (
              <div className="cv-empty">
                Todavía no hay una auditoría de este proyecto con esa norma.
                <div className="cv-actions"><Link className="btn s" to="/auditorias">Ir a Auditorías</Link></div>
              </div>
            )}
            <h3 className="cv-sub">Pruebas automáticas</h3>
            <p className="muted cv-intro">La lista de arriba es manual. Las pruebas automáticas atacan la app con IA con casos de inyección, filtración de datos y uso indebido de herramientas, y se manejan en Apps con IA.</p>
            {data.llm.apps.length > 0 ? (
              <Rows items={data.llm.apps.map((a) => ({ key: String(a.id), label: `${a.name}${a.environment === 'produccion' ? ' · producción' : ''}`, right: lastRun(a) }))} />
            ) : (
              <div className="cv-empty">Ninguna app de este proyecto tiene perfil IA todavía.</div>
            )}
            <div className="cv-actions"><Link className="btn s" to={`/proyectos/${project.key}/seguridad/ia`}>Ir a Apps con IA</Link></div>
          </Card>
          )}

          {area === 'nube' && (
          <Card title="Nube · configuración">
            <p className="muted cv-intro">Credenciales de solo lectura, guardadas cifradas y usadas solo durante el escaneo (Prowler).</p>
            {data.nube.assets.length === 0 && <div className="cv-empty">No hay cuentas de nube registradas. {manage && addAsset}</div>}
            {data.nube.assets.map((a) => (
              <div key={a.id} className="cv-asset">
                <b>{a.name}</b>
                <div className="cv-meta">
                  <span>Proveedor: <b>{PROVIDER[a.provider ?? ''] ?? a.provider ?? '—'}</b></span>
                  <span>Credenciales: {a.has_credentials ? <Chip tone="ok">Guardadas</Chip> : <Chip tone="gris">Sin guardar</Chip>}</span>
                </div>
                <div className="cv-actions">
                  {manage && <Button small onClick={() => open('creds', a.id)}>{a.has_credentials ? 'Cambiar credenciales' : 'Guardar credenciales'}</Button>}
                  {scanAllowed && <Button small variant="primary" disabled={!a.has_credentials} onClick={() => void scan(a.id)}>Revisar la nube</Button>}
                </div>
              </div>
            ))}
            {data.nube.groups.length > 0 ? (
              <Rows items={data.nube.groups.map((g) => ({ key: g.title, label: g.title, right: <Chip tone={LEVEL[g.priority]?.[1] ?? 'gris'}>{g.findings === 1 ? '1 hallazgo' : `${g.findings} hallazgos`}</Chip> }))} />
            ) : (
              data.nube.assets.length > 0 && <p className="muted cv-intro">{data.nube.assets.some((a) => a.tested) ? 'Sin hallazgos abiertos.' : 'Todavía no se revisó.'}</p>
            )}
          </Card>
          )}

          {area === 'datos' && (
          <Card title="Datos personales · Ley 29733">
            <p className="muted cv-intro">Reglas propias que buscan DNI, RUC, correos, teléfonos y tarjetas en el código, datos de prueba y registros. Se muestran enmascarados.</p>
            {data.datos.length === 0 ? (
              <p className="muted cv-intro">Sin datos personales encontrados en los últimos escaneos del código.</p>
            ) : (
              <ul className="cv-rows">
                {data.datos.map((d) => (
                  <li key={d.id}>
                    <span>
                      <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${d.id}`}>{d.title}</Link>
                      <small className="muted cv-where">{[d.where, d.masked].filter(Boolean).join(' · ')}</small>
                    </span>
                    <Chip tone={LEVEL[d.priority]?.[1] ?? 'gris'}>{LEVEL[d.priority]?.[0] ?? d.priority}</Chip>
                  </li>
                ))}
              </ul>
            )}
            <p className="muted cv-note">Interpretación técnica de la ley; la validación legal la hace un especialista.</p>
          </Card>
          )}
        </div>
      )}
      {modal && (modal.type === 'letter' || modal.type === 'file') && <FileModal kind={modal.type} asset={modal.asset} onClose={() => setModal(null)} onDone={done} />}
      {modal?.type === 'creds' && <CredentialsModal asset={modal.asset} onClose={() => setModal(null)} onDone={done} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}
