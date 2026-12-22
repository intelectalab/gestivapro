import { useEffect, useState, type ReactNode } from 'react'
import { Link, NavLink, useParams, useSearchParams } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useAppearance } from '../../lib/useAppearance'
import { useSubmit } from '../../lib/useSubmit'
import { githubActions, gitlabCi } from './ciTemplates'
import { FindingsTab } from './FindingsPages'
import { SbomTab } from './SbomPage'
import { AiAppsTab } from '../ai/AiAppsTab'
import { AiRiskTab } from '../ai/AiRiskTab'
import { CoverageTab } from './CoveragePage'
import { MatrixTab, PolicyModal, ReportsTab } from './PentestPages'
import { ProjectShell } from './ProjectRoute'
import { ZapSessionModal } from './ZapSessionModal'
import { AiFixesTab } from './AiFixesPage'
import { AiRunsCard, AiScanPanel } from './AiScanPanel'
import { PdfLinks, type Data as AiData } from '../delivery/VerificationPage'
import { ScanConsole, SshModal, type SshInfo } from './ServerAccess'

/** Proyecto · Seguridad (S4): resumen, activos, perfiles y escaneos, y conectar el CI. */

const TABS = [
  { slug: '', label: 'Resumen', title: 'Seguridad' },
  { slug: 'activos', label: 'Activos', title: 'Activos' },
  { slug: 'escaneos', label: 'Perfiles y escaneos', title: 'Perfiles y escaneos' },
  { slug: 'hallazgos', label: 'Hallazgos', title: 'Hallazgos' },
  { slug: 'componentes', label: 'Componentes', title: 'Componentes y licencias' },
  { slug: 'ci', label: 'Conectar CI', title: 'Conectar CI' },
  { slug: 'riesgo-ia', label: 'Riesgo IA', title: 'Riesgo del código hecho con IA' },
  { slug: 'cobertura', label: 'Cobertura ampliada', title: 'Cobertura ampliada' },
  { slug: 'ia', label: 'Apps con IA', title: 'Seguridad de apps con IA' },
  { slug: 'matriz', label: 'Matriz de controles', title: 'Matriz de controles' },
  { slug: 'informes', label: 'Informes', title: 'Preparación para pentest y calidad' },
  { slug: 'correcciones', label: 'Correcciones IA', title: 'Correcciones con IA' },
] as { slug: string; label: string; title: string; sprint?: string }[]

export type Kind = 'repo' | 'url' | 'image' | 'zip' | 'api' | 'movil' | 'nube' | 'servidor'
const KIND: Record<Kind, string> = { repo: 'Repositorio', url: 'Dirección web (DAST)', image: 'Imagen de contenedor', zip: 'Archivo ZIP', api: 'API (OpenAPI)', movil: 'App móvil (APK o IPA)', nube: 'Nube (AWS, Azure o Google Cloud)', servidor: 'Servidor (nombre o IP pública)' }
const KIND_SHORT: Record<Kind, string> = { repo: 'Repositorio', url: 'URL', image: 'Imagen', zip: 'ZIP', api: 'API', movil: 'App móvil', nube: 'Nube', servidor: 'Servidor' }
const REF: Record<Kind, [string, string]> = {
  repo: ['URL del repositorio', 'https://github.com/pcl/portal-pagos'],
  url: ['Dirección web', 'https://qa.pagos-pcl.pe'],
  image: ['Imagen y etiqueta', 'pcl/api-pagos:2.4.0'],
  zip: ['Nombre del archivo ZIP', 'entrega-v2.4.zip'],
  api: ['Dirección base de la API (https)', 'https://qa.pagos-pcl.pe/api'],
  movil: ['Nombre del archivo de la app', 'pcl-pagos-2.4.apk'],
  nube: ['Proveedor y cuenta', 'aws:123456789012'],
  servidor: ['Nombre o IP pública del servidor', 'api.pagos-pcl.pe o 203.0.113.10'],
}
/** Activos que se prueban en vivo: necesitan la carta de autorización del dueño (D-SRV-4: también el servidor). */
export const NEEDS_LETTER: Kind[] = ['url', 'api', 'servidor']
/** Activos que llevan un archivo subido: ZIP del código, definición OpenAPI o APK/IPA. */
export const WITH_FILE: Kind[] = ['zip', 'api', 'movil']
const FILE_LABEL: Partial<Record<Kind, { title: string; field: string; accept: string; new: string; change: string }>> = {
  zip: { title: 'Archivo ZIP', field: 'Archivo ZIP (hasta 50 MB)', accept: '.zip,application/zip', new: 'Subir ZIP', change: 'Cambiar ZIP' },
  api: { title: 'Definición OpenAPI', field: 'Definición OpenAPI en JSON o YAML (hasta 5 MB)', accept: '.json,.yaml,.yml,application/json', new: 'Subir OpenAPI', change: 'Cambiar OpenAPI' },
  movil: { title: 'Archivo de la app', field: 'App Android (APK) o iPhone (IPA), hasta 150 MB', accept: '.apk,.ipa', new: 'Subir app', change: 'Cambiar app' },
}
const LEVEL: Record<string, [string, ChipTone]> = { critica: ['Crítica', 'crit'], alta: ['Alta', 'alta'], media: ['Media', 'media'], baja: ['Baja', 'baja'] }
const ENV: Record<string, string> = { desarrollo: 'Desarrollo', qa: 'QA', preproduccion: 'Preproducción', produccion: 'Producción' }
const ENGINES: Record<string, string> = {
  opengrep: 'Opengrep · código: inyección, XSS, criptografía débil (reglas propias de GestivaPro)',
  gitleaks: 'Gitleaks · claves y contraseñas escritas en el código (se guardan ocultas)',
  trivy: 'Trivy · librerías con vulnerabilidades conocidas y configuración de Docker',
  syft: 'Syft · inventario de componentes (SBOM) y licencias',
  zap: 'ZAP · solo para activos de tipo dirección web con carta vigente',
  zap_api: 'ZAP de API · prueba cada ruta de la definición OpenAPI (con carta vigente)',
  mobsf: 'MobSF · analiza la app APK o IPA; el archivo se borra al terminar',
  prowler: 'Prowler · configuración de la nube con credenciales de solo lectura',
  naabu: 'naabu · puertos abiertos desde internet (base de datos, Redis, escritorio remoto…)',
  nuclei: 'Nuclei · servicios con vulnerabilidades conocidas y mala configuración',
  ssh: 'Desde dentro por SSH · configuración (Lynis) y paquetes del sistema (Trivy), sin instalar nada; pide el acceso SSH y la huella confirmada',
}
const ENGINES_FOR: Record<Kind, string[]> = { url: ['zap'], image: ['trivy', 'syft'], repo: ['opengrep', 'gitleaks', 'trivy', 'syft'], zip: ['opengrep', 'gitleaks', 'trivy', 'syft'], api: ['zap_api'], movil: ['mobsf'], nube: ['prowler'], servidor: ['naabu', 'nuclei', 'ssh'] }
const STATUS: Record<string, [string, ChipTone]> = { en_cola: ['En cola', 'gris'], corriendo: ['Corriendo', 'baja'], procesando: ['Procesando', 'baja'], terminado: ['Terminado', 'ok'], fallo: ['Falló', 'crit'], cancelado: ['Cancelado', 'gris'] }
const SOURCE: Record<string, string> = { ci: 'CI', subido: 'Subido', manual: 'Manual', diario: 'Diario', semanal: 'Semanal', servidor: 'Desde el servidor' }

export type Asset = {
  id: number
  kind: Kind
  name: string
  ref: string
  branch: string | null
  criticality: string
  environment: string | null
  active: boolean
  internal?: boolean
  domain?: null | DomainInfo
  /** D-CARTA: «required» = la organización pide la carta; «valid» = se puede revisar en cuanto a la carta. */
  authorization: null | { has: boolean; expires_on: string | null; valid: boolean; required?: boolean; current?: boolean }
  file: null | { has: boolean; bytes: number | null; sha256: string | null; name?: string | null }
  credentials?: null | { has: boolean; provider: string | null }
  /** D-SSH: acceso SSH del servidor (sin secretos) y su huella. */
  ssh?: null | SshInfo
  open: number
}
type DomainInfo = { host: string; token: string | null; file: string; verified: boolean; method: string | null; verified_at: string | null; checked_at: string | null; error: string | null; grace_until: string | null; allows_scan: boolean }
type JobSummary = { id: number; pdf_files?: number; source: string; status: string; engines: string[]; zap_mode: string | null; summary: null | { nuevos: number; repetidos: number; cerrados?: number; ya_no_aparecen?: number; componentes?: number; motores?: string[] }; error: string | null; commit: string | null; branch: string | null; scope?: 'principal' | 'rama'; pr?: number | null; source_branch?: string | null; queued_at: string | null; started_at: string | null; finished_at: string | null; duration_seconds: number | null }
type Can = { scan: boolean; manage: boolean }

const result = (s: JobSummary['summary'], scope?: string) =>
  !s ? '—' : scope === 'rama' ? `${newCount(s.nuevos)} respecto a la rama principal · ${goneCount(s.ya_no_aparecen ?? 0)}` : `${s.nuevos} nuevos · ${s.repetidos} repetidos · ${s.cerrados ?? 0} cerrados`
const newCount = (n: number) => `${n} ${n === 1 ? 'nuevo' : 'nuevos'}`
const goneCount = (n: number) => `${n} ya no ${n === 1 ? 'aparece' : 'aparecen'}`
/** S25 (SEC-17): de dónde vino un escaneo de rama o de pull request. */
const branchLabel = (j: JobSummary) => (j.pr ? `PR #${j.pr}${j.source_branch ? ` · ${j.source_branch} → ${j.branch ?? 'principal'}` : ''}` : `Rama ${j.branch ?? ''}`)
const dur = (secs: number | null) => (secs == null ? '' : secs < 60 ? `${secs} s` : `${Math.floor(secs / 60)} min ${secs % 60} s`)
const dateEs = (iso: string | null) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString('es-PE') : '—')

export function SecurityRoute() {
  const { tab = '' } = useParams()
  const { can } = useProject()
  const meta = TABS.find((t) => t.slug === tab) ?? TABS[0]
  if (!can('sec_view')) {
    return <SecurityShell slug={meta.slug}><EmptyState title="Tu rol no ve la seguridad del proyecto" /></SecurityShell>
  }
  if (meta.sprint) {
    return <SecurityShell slug={meta.slug}><EmptyState title="Esta sección todavía no existe"><p className="muted">Llega en el sprint {meta.sprint}.</p></EmptyState></SecurityShell>
  }
  switch (meta.slug) {
    case 'activos': return <AssetsTab />
    case 'escaneos': return <ScansTab />
    case 'ci': return <CiTab />
    case 'hallazgos': return <FindingsTab />
    case 'componentes': return <SbomTab />
    case 'riesgo-ia': return <AiRiskTab />
    case 'cobertura': return <CoverageTab />
    case 'ia': return <AiAppsTab />
    case 'matriz': return <MatrixTab />
    case 'informes': return <ReportsTab />
    case 'correcciones': return <AiFixesTab />
    default: return <SummaryTab />
  }
}

export function SecurityShell({ slug, title, intro, actions, children }: { slug: string; title?: string; intro?: ReactNode; actions?: ReactNode; children: ReactNode }) {
  const { project } = useProject()
  const meta = TABS.find((t) => t.slug === slug) ?? TABS[0]
  // S14-3: la cobertura ampliada es del plan Empresa; sin ella la pestaña no se muestra.
  const coverage = useAppearance().plan?.features?.coverage !== false
  return (
    <ProjectShell
      title={title ?? meta.title}
      actions={actions}
      tabs={
        <nav className="tabs" aria-label="Pestañas de Seguridad">
          {TABS.filter((t) => coverage || t.slug !== 'cobertura' || t.slug === slug).map((t) => (
            <NavLink key={t.slug} end={t.slug !== 'hallazgos'} to={`/proyectos/${project.key}/seguridad${t.slug ? `/${t.slug}` : ''}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>
              {t.label}
            </NavLink>
          ))}
        </nav>
      }
    >
      {intro && <div className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>{intro}</div>}
      {children}
    </ProjectShell>
  )
}

function StatCard({ value, label, sub, color }: { value: ReactNode; label: string; sub?: ReactNode; color: string }) {
  return (
    <div className="card kpi" style={{ boxShadow: `inset 0 3px 0 ${color}` }}>
      <b>{value}</b>
      <span>{label}</span>
      {sub && <small className="muted" style={{ fontSize: 12 }}>{sub}</small>}
    </div>
  )
}

// ---------- Resumen ----------

type Summary = { open: Record<'critica' | 'alta' | 'media' | 'baja', number>; kev: number; last_scan_at: string | null; verified_month: number; reopened: number; overdue: number; due_soon: number; assets: (Asset & { last: JobSummary | null })[]; can: Can }

function SummaryTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<Summary>(`/proyectos/${project.key}/seguridad`)
  const [toast, setToast] = useState<string | null>(null)
  const total = data ? Object.values(data.open).reduce((a, b) => a + b, 0) : 0

  const scanAll = async () => {
    if (!data) return
    let ok = 0
    const problems: string[] = []
    for (const a of data.assets) {
      try {
        await api.post(`/proyectos/${project.key}/seguridad/escaneos`, { asset_id: a.id })
        ok++
      } catch (e) {
        problems.push(`${a.name}: ${readError(e).message}`)
      }
    }
    setToast(`${ok} escaneos en cola.${problems.length ? ' ' + problems.join(' ') : ''}`)
    await reload()
  }

  const cols: Column<Summary['assets'][number]>[] = [
    { key: 'a', title: 'Activo', render: (a) => <><b>{a.name}</b><div className="muted" style={{ fontSize: 12 }}>{NEEDS_LETTER.includes(a.kind) ? (a.authorization?.required === false && !a.authorization.current ? 'sin carta (la organización no la pide)' : a.authorization?.valid ? `carta de autorización vigente hasta ${dateEs(a.authorization.expires_on)}` : a.kind === 'servidor' ? 'sin carta vigente: no se revisa desde fuera' : 'sin carta vigente: ZAP deshabilitado') : a.branch ? `rama ${a.branch}` : a.ref}</div></> },
    { key: 't', title: 'Tipo', render: (a) => KIND[a.kind] },
    { key: 'c', title: 'Criticidad', render: (a) => <Chip tone={LEVEL[a.criticality][1]}>{LEVEL[a.criticality][0]}</Chip> },
    { key: 'u', title: 'Último escaneo', render: (a) => (a.last ? <>{when(a.last.finished_at)}<div className="muted" style={{ fontSize: 12 }}>{a.last.summary?.motores?.join(', ')}</div></> : <span className="muted">Nunca</span>) },
    { key: 'r', title: 'Resultado', render: (a) => (a.last ? result(a.last.summary) : '—') },
    { key: 'o', title: 'Abiertos', render: (a) => <b>{a.open}</b> },
  ]

  return (
    <SecurityShell
      slug=""
      intro={data && <>Estado de seguridad de los {data.assets.length} activos del proyecto. Último escaneo completo: {data.last_scan_at ? when(data.last_scan_at) : 'todavía no'}.</>}
      actions={
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Link className="btn" to={`/proyectos/${project.key}/seguridad/escaneos`}>Ver escaneos</Link>
          {data?.can.scan && data.assets.length > 0 && <Button variant="accent" onClick={() => void scanAll()}>Escanear todo</Button>}
        </div>
      }
    >
      <div className="grid-kpi">
        <Link className="kpi-link" to={`/proyectos/${project.key}/seguridad/hallazgos?priority=critica`}><StatCard color="#E5484D" value={data?.open.critica ?? '—'} label="Críticos abiertos" sub={data ? `${data.kev} en catálogo KEV` : undefined} /></Link>
        <Link className="kpi-link" to={`/proyectos/${project.key}/seguridad/hallazgos?priority=alta`}><StatCard color="#F59E0B" value={data?.open.alta ?? '—'} label="Altos abiertos" /></Link>
        <Link className="kpi-link" to={`/proyectos/${project.key}/seguridad/hallazgos?sla=vencidos`}><StatCard color="#E5484D" value={data?.overdue ?? '—'} label="SLA vencidos" /></Link>
        <Link className="kpi-link" to={`/proyectos/${project.key}/seguridad/hallazgos?sla=7dias`}><StatCard color="#F59E0B" value={data?.due_soon ?? '—'} label="Vencen en 7 días" /></Link>
        <Link className="kpi-link" to={`/proyectos/${project.key}/seguridad/hallazgos?status=cerrado`}><StatCard color="#22A55A" value={data?.verified_month ?? '—'} label="Cerrados este mes" sub={data ? `${data.reopened} reabiertos` : undefined} /></Link>
      </div>
      <Card title="Hallazgos abiertos por prioridad">
        {(['critica', 'alta', 'media', 'baja'] as const).map((p) => (
          <div key={p} style={{ display: 'grid', gridTemplateColumns: '80px 1fr 40px', gap: 10, alignItems: 'center', fontSize: 14 }}>
            <Link to={`/proyectos/${project.key}/seguridad/hallazgos?priority=${p}`}>{LEVEL[p][0]}</Link>
            <div className="bar" role="progressbar" aria-label={`Prioridad ${LEVEL[p][0]}`} aria-valuenow={data?.open[p] ?? 0} aria-valuemin={0} aria-valuemax={total || 1}>
              <i style={{ width: `${total && data?.open[p] ? Math.max(2, (100 * data.open[p]) / total) : 0}%`, background: `var(--chip-${p === 'critica' ? 'crit' : p})` }} />
            </div>
            <b style={{ textAlign: 'right' }}>{data?.open[p] ?? 0}</b>
          </div>
        ))}
        <span className="muted" style={{ fontSize: 12.5 }}>La prioridad combina la severidad, la probabilidad de explotación (EPSS), el catálogo KEV y la criticidad del activo.</span>
      </Card>
      <Card title="Entrega de la versión">
        <span className="muted" style={{ fontSize: 13.5 }}>El semáforo de la versión con el Estándar mínimo está en <Link to={`/proyectos/${project.key}/entrega`}>Entrega</Link>.</span>
      </Card>
      <Card title="Último escaneo por activo">
        <Table columns={cols} rows={data?.assets ?? []} rowKey={(a) => a.id} empty={data ? 'Todavía no hay activos.' : 'Cargando…'} state={{ loading, error, reload }} />
        <Link to={`/proyectos/${project.key}/seguridad/activos`} style={{ fontSize: 13.5 }}>Administrar activos</Link>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

// ---------- Activos ----------

type AssetsData = { assets: (Asset & { last_scan_at: string | null; profile: Profile | null })[]; repository: { full_name: string; has_token: boolean } | null; can: Can }

function AssetsTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<AssetsData>(`/proyectos/${project.key}/seguridad/activos`)
  const [modal, setModal] = useState<null | { type: 'new' } | { type: 'letter' | 'file' | 'creds' | 'domain' | 'policy' | 'session' | 'script' | 'ssh'; asset: Asset }>(null)
  const [consoleJob, setConsoleJob] = useState<number | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const done = (m: string) => { setModal(null); setToast(m); void reload() }

  const auth = (a: Asset) => {
    if (a.internal) return <><Chip tone="crit">Dirección interna</Chip><div className="muted" style={{ fontSize: 12 }}>No se escanea</div></>
    if (!NEEDS_LETTER.includes(a.kind) || !a.authorization) return <span className="muted">No aplica</span>
    const domain = a.domain && (
      <div className="muted" style={{ fontSize: 12 }}>
        {a.domain.verified ? `${a.kind === 'servidor' ? 'Servidor' : 'Dominio'} verificado (${a.domain.method === 'dns' ? 'DNS' : 'archivo'})` : a.domain.allows_scan && a.domain.grace_until ? `Dominio sin verificar · plazo hasta ${dateEs(a.domain.grace_until)}` : a.kind === 'servidor' ? 'Servidor sin verificar: no se revisa desde fuera' : 'Dominio sin verificar: ZAP bloqueado'}
      </div>
    )
    if (a.authorization.required === false && !a.authorization.current) return <><Chip tone={a.domain && !a.domain.allows_scan ? 'media' : 'ok'}>Sin carta (no se pide)</Chip>{domain}</>
    if (a.authorization.valid) return <><Chip tone={a.domain && !a.domain.allows_scan ? 'media' : 'ok'}>Vigente · {dateEs(a.authorization.expires_on)}</Chip>{domain}</>
    return <><Chip tone="crit">{a.authorization.has ? `Vencida · ${dateEs(a.authorization.expires_on)}` : 'Falta la carta'}</Chip><div className="muted" style={{ fontSize: 12 }}>{a.kind === 'servidor' ? 'No se revisa desde fuera' : 'ZAP deshabilitado'}</div></>
  }

  const cols: Column<AssetsData['assets'][number]>[] = [
    { key: 'a', title: 'Activo', render: (a) => <><b style={a.active ? undefined : { textDecoration: 'line-through' }}>{a.name}</b><div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{a.ref}{a.branch ? ` · rama ${a.branch}` : ''}{!a.active && ' · retirado'}</div></> },
    { key: 't', title: 'Tipo', render: (a) => KIND_SHORT[a.kind] },
    { key: 'c', title: 'Criticidad', render: (a) => LEVEL[a.criticality][0] },
    { key: 'e', title: 'Entorno', render: (a) => (a.environment ? ENV[a.environment] : '—') },
    { key: 'z', title: 'Autorización', render: auth },
    { key: 'o', title: 'Abiertos', render: (a) => a.open },
    { key: 'u', title: 'Último escaneo', render: (a) => (a.last_scan_at ? when(a.last_scan_at) : '—') },
    {
      key: 'x',
      title: '',
      render: (a) =>
        a.active && (
          <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
            <Link className="btn s" to={`/proyectos/${project.key}/seguridad/escaneos?activo=${a.id}`}>Perfil</Link>
            {data?.can.manage && NEEDS_LETTER.includes(a.kind) && <Button small onClick={() => setModal({ type: 'letter', asset: a })}>{a.authorization?.has ? 'Renovar carta' : 'Subir carta'}</Button>}
            {data?.can.manage && a.domain && !a.internal && <Button small onClick={() => setModal({ type: 'domain', asset: a })}>{a.kind === 'servidor' ? (a.domain.verified ? 'Verificación' : 'Verificar servidor') : a.domain.verified ? 'Dominio' : 'Verificar dominio'}</Button>}
            {data?.can.manage && a.kind === 'servidor' && <Button small onClick={() => setModal({ type: 'ssh', asset: a })}>{a.ssh?.has ? (a.ssh.fingerprint ? 'Acceso SSH' : 'Acceso SSH · confirmar huella') : 'Acceso SSH'}</Button>}
            {data?.can.manage && a.kind === 'servidor' && <Button small onClick={() => setModal({ type: 'script', asset: a })}>Script del servidor</Button>}
            {NEEDS_LETTER.includes(a.kind) && !a.internal && <Button small onClick={() => setModal({ type: 'policy', asset: a })}>Política</Button>}
            {a.kind === 'url' && !a.internal && <Button small onClick={() => setModal({ type: 'session', asset: a })}>Sesión de ZAP</Button>}
            {data?.can.manage && WITH_FILE.includes(a.kind) && <Button small onClick={() => setModal({ type: 'file', asset: a })}>{a.file?.has ? FILE_LABEL[a.kind]?.change : FILE_LABEL[a.kind]?.new}</Button>}
            {data?.can.manage && (a.kind === 'nube' || a.kind === 'api') && <Button small onClick={() => setModal({ type: 'creds', asset: a })}>{a.credentials?.has ? (a.kind === 'nube' ? 'Cambiar credenciales' : 'Cambiar usuario de prueba') : a.kind === 'nube' ? 'Credenciales' : 'Usuario de prueba'}</Button>}
            {data?.can.manage && <Button small onClick={async () => { if (!window.confirm(`¿Retirar el activo ${a.name}? Deja de escanearse; sus hallazgos se conservan.`)) return; try { setToast((await api.patch<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${a.id}`, { active: false })).data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>Retirar</Button>}
          </div>
        ),
    },
  ]

  return (
    <SecurityShell
      slug="activos"
      intro="Lo que se evalúa: repositorios, imágenes, direcciones web, archivos ZIP, API, apps móviles, nube y servidores. Una dirección web, una API o un servidor solo se revisa desde fuera con la carta de autorización del dueño vigente."
      actions={data?.can.manage ? <Button variant="accent" onClick={() => setModal({ type: 'new' })}>+ Nuevo activo</Button> : <></>}
    >
      <Card title="Activos">
        <Table columns={cols} rows={data?.assets ?? []} rowKey={(a) => a.id} empty={data ? 'Todavía no hay activos. Empieza por el repositorio del proyecto.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
      {modal?.type === 'new' && <NewAssetModal repo={data?.repository ?? null} onClose={() => setModal(null)} onDone={done} />}
      {modal && (modal.type === 'letter' || modal.type === 'file') && <FileModal kind={modal.type} asset={modal.asset} onClose={() => setModal(null)} onDone={done} />}
      {modal?.type === 'creds' && <CredentialsModal asset={modal.asset} onClose={() => setModal(null)} onDone={done} />}
      {modal?.type === 'domain' && <DomainModal asset={modal.asset} onClose={() => setModal(null)} onDone={done} />}
      {modal?.type === 'script' && <ServerScriptModal asset={modal.asset} onClose={() => setModal(null)} />}
      {modal?.type === 'ssh' && <SshModal asset={data?.assets.find((a) => a.id === modal.asset.id) ?? modal.asset} onClose={() => setModal(null)} onDone={done} onConsole={(id) => { setModal(null); setConsoleJob(id) }} />}
      {consoleJob && <ScanConsole jobId={consoleJob} onClose={() => { setConsoleJob(null); void reload() }} />}
      {modal?.type === 'session' && <ZapSessionModal assetId={modal.asset.id} assetName={modal.asset.name} onClose={() => setModal(null)} onDone={done} />}
      {modal?.type === 'policy' && <PolicyModal assetId={modal.asset.id} assetName={modal.asset.name} onClose={() => setModal(null)} onDone={done} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

function NewAssetModal({ repo, onClose, onDone }: { repo: AssetsData['repository']; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ kind: 'repo' as Kind, name: '', ref: repo ? `https://github.com/${repo.full_name}` : '', branch: '', criticality: 'alta', environment: '' })
  const form = useSubmit()
  return (
    <Modal
      title="Nuevo activo"
      open
      onClose={onClose}
      footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !v.ref} onClick={() => form.run(async () => onDone((await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/activos`, { ...v, name: v.name || null, branch: v.branch || null, environment: v.environment || null })).data.message))}>Guardar</Button></>}
    >
      <SelectField label="Tipo" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value as Kind, ref: '' })}>
        {(Object.keys(KIND) as Kind[]).map((k) => <option key={k} value={k}>{KIND[k]}</option>)}
      </SelectField>
      <TextField label={REF[v.kind][0]} placeholder={REF[v.kind][1]} value={v.ref} onChange={(e) => setV({ ...v, ref: e.target.value })} error={form.field('ref')} />
      <TextField label="Nombre (opcional)" placeholder="Si lo dejas vacío, se usa la referencia" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
      {v.kind === 'repo' && <TextField label="Rama (opcional)" placeholder="main" value={v.branch} onChange={(e) => setV({ ...v, branch: e.target.value })} error={form.field('branch')} />}
      <SelectField label="Criticidad" value={v.criticality} onChange={(e) => setV({ ...v, criticality: e.target.value })}>
        <option value="critica">Crítica</option><option value="alta">Alta</option><option value="media">Media</option><option value="baja">Baja</option>
      </SelectField>
      <SelectField label="Entorno" value={v.environment} onChange={(e) => setV({ ...v, environment: e.target.value })}>
        <option value="">—</option>{Object.entries(ENV).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </SelectField>
      {v.kind === 'url' && <Notice tone="info">Antes de usar ZAP hay que verificar el dominio. Si tu organización pide carta de autorización (Configuración › Seguridad y entrega), súbela después de guardar: la carta y quién la subió quedan en la bitácora.</Notice>}
      {v.kind === 'zip' && <Notice tone="info">Después de guardar, sube el archivo ZIP (hasta 50 MB).</Notice>}
      {v.kind === 'api' && <Notice tone="info">Después de guardar, sube la definición OpenAPI y la carta de autorización. ZAP prueba cada ruta de la API, no solo las páginas.</Notice>}
      {v.kind === 'movil' && <Notice tone="info">Después de guardar, sube el APK o IPA (hasta 150 MB). Se analiza con MobSF dentro del servidor y el archivo se borra al terminar.</Notice>}
      {v.kind === 'nube' && <Notice tone="info">Escribe aws:, azure: o gcp: y la cuenta. Después guarda credenciales de solo lectura: se guardan cifradas y solo se usan durante el escaneo.</Notice>}
      {v.kind === 'servidor' && <Notice tone="info">Escribe solo el nombre o la IP pública, sin https:// ni puerto. Se revisa de dos formas: desde fuera (puertos abiertos y servicios con vulnerabilidades conocidas), después de verificarlo (y con la carta del dueño si tu organización la pide); y desde dentro, con un script que corre en el servidor (paquetes del sistema y configuración). Los servidores internos solo se revisan desde dentro.</Notice>}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

export function FileModal({ kind, asset, onClose, onDone }: { kind: 'letter' | 'file'; asset: Asset; onClose: () => void; onDone: (m: string) => void }) {
  const label = FILE_LABEL[asset.kind] ?? FILE_LABEL.zip!
  const { project } = useProject()
  const [file, setFile] = useState<File | null>(null)
  const [expires, setExpires] = useState('')
  const form = useSubmit()
  const send = () =>
    form.run(async () => {
      const body = new FormData()
      if (file) body.append('file', file)
      if (kind === 'letter') body.append('expires_on', expires)
      const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${asset.id}/${kind === 'letter' ? 'carta' : 'archivo'}`, body)
      onDone(data.message)
    })
  return (
    <Modal title={kind === 'letter' ? `Carta de autorización · ${asset.name}` : `${label.title} · ${asset.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !file || (kind === 'letter' && !expires)} onClick={() => void send()}>Subir</Button></>}>
      <label className="fl">
        {kind === 'letter' ? 'Carta de autorización (PDF, hasta 10 MB)' : label.field}
        <input className="in" type="file" accept={kind === 'letter' ? 'application/pdf,.pdf' : label.accept} onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        {form.field('file') && <span className="field-error">{form.field('file')}</span>}
      </label>
      {kind === 'letter' && <TextField label="Vigente hasta" type="date" value={expires} onChange={(e) => setExpires(e.target.value)} error={form.field('expires_on')} />}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

const CRED_FIELDS: Record<string, [string, string, boolean][]> = {
  aws: [['access_key_id', 'Identificador de acceso (Access key ID)', false], ['secret_access_key', 'Secreto (Secret access key)', true]],
  azure: [['tenant_id', 'Inquilino (Tenant ID)', false], ['client_id', 'Aplicación (Client ID)', false], ['client_secret', 'Secreto de la aplicación', true], ['subscription_id', 'Suscripción (opcional)', false]],
  gcp: [['service_account_json', 'Cuenta de servicio (JSON completo)', true]],
}

/** S13 · Credenciales que el runner usa solo durante el escaneo. Nunca se muestran después de guardar. */
export function CredentialsModal({ asset, onClose, onDone }: { asset: Asset; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const provider = asset.credentials?.provider ?? (asset.ref.split(':')[0] || 'aws')
  const fields: [string, string, boolean][] = asset.kind === 'api' ? [['auth_header', 'Cabecera de sesión del usuario de prueba (valor de Authorization)', true]] : CRED_FIELDS[provider] ?? CRED_FIELDS.aws
  const [v, setV] = useState<Record<string, string>>({})
  const form = useSubmit()
  const url = `/proyectos/${project.key}/seguridad/activos/${asset.id}/credenciales`
  const body = Object.fromEntries(Object.entries(v).filter(([, x]) => x.trim() !== ''))
  return (
    <Modal
      title={`${asset.kind === 'api' ? 'Usuario de prueba' : 'Credenciales de solo lectura'} · ${asset.name}`}
      open
      onClose={onClose}
      footer={
        <>
          {asset.credentials?.has && <Button onClick={() => form.run(async () => onDone((await api.put<{ message: string }>(url, { remove: true })).data.message))}>Quitar</Button>}
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || Object.keys(body).length === 0} onClick={() => form.run(async () => onDone((await api.put<{ message: string }>(url, body)).data.message))}>Guardar</Button>
        </>
      }
    >
      {asset.credentials?.has && <Notice tone="ok">{asset.kind === 'api' ? 'Usuario de prueba guardado.' : 'Credenciales guardadas.'} No se vuelven a mostrar: escribe otras para cambiarlas.</Notice>}
      {asset.kind === 'nube' && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Proveedor: <b>{({ aws: 'AWS', azure: 'Azure', gcp: 'Google Cloud' } as Record<string, string>)[provider] ?? provider}</b>. Usa una credencial de solo lectura (en AWS, SecurityAudit o ReadOnlyAccess): en el primer escaneo se comprueba que no pueda escribir.</p>}
      {asset.kind === 'api' && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Pega el valor completo, por ejemplo «Bearer eyJ…», de un usuario de prueba (nunca de una persona real). ZAP lo usa en las rutas con sesión.</p>}
      {fields.map(([key, label, secret]) =>
        key === 'service_account_json' ? (
          <label key={key} className="fl">{label}<textarea className="in" rows={6} autoComplete="off" spellCheck={false} value={v[key] ?? ''} onChange={(e) => setV({ ...v, [key]: e.target.value })} />{form.field(key) && <span className="field-error">{form.field(key)}</span>}</label>
        ) : (
          <TextField key={key} label={label} type={secret ? 'password' : 'text'} autoComplete="off" value={v[key] ?? ''} onChange={(e) => setV({ ...v, [key]: e.target.value })} error={form.field(key)} />
        ),
      )}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

// ---------- Perfiles y escaneos ----------

type Job = JobSummary & { asset: { id: number; name: string; kind: Kind } | null; runner: string | null; requested_by: string | null; log: string | null }
type Profile = { engines: string[]; schedule: string; run_hour: number; run_weekday: number; timeout_min: number; zap_mode: string }

function ScansTab() {
  const { project, can: canProject } = useProject()
  const assets = useApi<AssetsData>(`/proyectos/${project.key}/seguridad/activos`)
  const jobs = useApi<{ jobs: Job[]; can: Can }>(`/proyectos/${project.key}/seguridad/escaneos`)
  // S41: el análisis con IA se lanza también desde aquí (solo para quien ve el código, porque cita código).
  const ai = useApi<AiData>(canProject('code_view') ? `/proyectos/${project.key}/verificacion-ia` : '')
  const aiReload = ai.reload
  const aiRunning = ai.data?.runs.some((r) => r.status === 'en_cola' || r.status === 'corriendo')
  useEffect(() => {
    if (!aiRunning) return
    const t = setInterval(() => void aiReload(), 6000)
    return () => clearInterval(t)
  }, [aiRunning, aiReload])
  const [params, setParams] = useSearchParams()
  const [upload, setUpload] = useState(false)
  const [consoleJob, setConsoleJob] = useState<number | null>(null)
  const [compare, setCompare] = useState<Job | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const active = (assets.data?.assets ?? []).filter((a) => a.active)
  const selected = active.find((a) => String(a.id) === params.get('activo')) ?? active[0]
  const can = jobs.data?.can

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await jobs.reload()
  }

  const cols: Column<Job>[] = [
    { key: 's', title: 'Estado', render: (j) => <Chip tone={STATUS[j.status]?.[1] ?? 'gris'}>{STATUS[j.status]?.[0] ?? j.status}</Chip> },
    { key: 'o', title: 'Origen', render: (j) => <>{SOURCE[j.source] ?? j.source} · {when(j.finished_at ?? j.queued_at)}{j.scope === 'rama' && <div><Chip tone="lila">{branchLabel(j)}</Chip></div>}{j.commit && <div className="muted" style={{ fontSize: 12 }}><code>{j.commit}</code>{j.branch && j.scope !== 'rama' ? ` · ${j.branch}` : ''}</div>}</> },
    { key: 'a', title: 'Activo', render: (j) => j.asset?.name ?? '—' },
    {
      key: 'r',
      title: 'Resultado',
      render: (j) => (
        <>
          {j.status === 'terminado' ? result(j.summary, j.scope) : j.status === 'en_cola' ? 'Esperando un runner libre' : j.error ?? '—'}
          <div className="muted" style={{ fontSize: 12 }}>{[j.engines.map((e) => (e === 'ssh_prueba' ? 'prueba de conexión SSH' : e === 'ssh' ? 'SSH (Lynis y Trivy)' : e)).join(', '), j.zap_mode && j.engines.some((e) => e === 'zap' || e === 'naabu' || e === 'nuclei') ? (j.asset?.kind === 'servidor' ? `intensidad ${j.zap_mode === 'activo' ? 'completa' : 'suave'}` : `ZAP ${j.zap_mode}`) : '', dur(j.duration_seconds), j.runner].filter(Boolean).join(' · ')}</div>
        </>
      ),
    },
    {
      key: 'x',
      title: '',
      render: (j) => (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          {can?.scan && j.status === 'en_cola' && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/seguridad/escaneos/${j.id}/cancelar`))}>Cancelar</Button>}
          {can?.manage && j.status === 'corriendo' && <Button small onClick={() => window.confirm('¿Detener este escaneo ahora? El runner lo corta en menos de un minuto.') && void act(() => api.post(`/proyectos/${project.key}/seguridad/escaneos/${j.id}/detener`))}>Detener ahora</Button>}
          {can?.scan && ['fallo', 'cancelado'].includes(j.status) && !['ci', 'subido'].includes(j.source) && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/seguridad/escaneos/${j.id}/reintentar`))}>Reintentar</Button>}
          {can?.manage && ['fallo', 'cancelado'].includes(j.status) && <Button small aria-label={`Eliminar el escaneo ${j.id}`} onClick={() => window.confirm('¿Eliminar este escaneo del historial? No se puede deshacer.\n\nLos hallazgos del proyecto y la bitácora se conservan.') && void act(() => api.delete(`/proyectos/${project.key}/seguridad/escaneos/${j.id}`))}>Eliminar</Button>}
          {j.scope === 'rama' && j.status === 'terminado' && <Button small onClick={() => setCompare(j)}>Comparación</Button>}
          {j.status === 'terminado' && <PdfLinks url={`/api/proyectos/${project.key}/seguridad/escaneos/${j.id}/informe.pdf`} files={j.pdf_files} what={`del escaneo ${j.id}`} />}
          {(j.log || ['en_cola', 'corriendo', 'procesando'].includes(j.status)) && <Button small onClick={() => setConsoleJob(j.id)} aria-label={`Consola del escaneo ${j.id}`}>Consola</Button>}
        </div>
      ),
    },
  ]

  return (
    <SecurityShell slug="escaneos">
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(460px, 100%), 1fr))', gap: 20, alignItems: 'start' }}>
      {selected ? (
        <ProfileCard
          key={selected.id}
          asset={selected}
          assets={active}
          can={can ?? { scan: false, manage: false }}
          onPick={(id) => setParams({ activo: String(id) })}
          onSaved={(m) => { setToast(m); void assets.reload() }}
          onQueued={(m, id) => { setToast(m); void jobs.reload(); if (id) setConsoleJob(id) }}
          ai={canProject('code_view') ? ai.data : undefined}
          onAiStarted={async (m) => { setToast(m); await ai.reload() }}
        />
      ) : (
        <Card title="Perfil de escaneo"><span className="muted">{assets.data ? <>Primero registra un activo en <Link to={`/proyectos/${project.key}/seguridad/activos`}>Activos</Link>.</> : 'Cargando…'}</span></Card>
      )}
      <Card title="Historial de escaneos">
        {can?.scan && active.length > 0 && <div><Button small onClick={() => setUpload(true)}>Subir archivo de resultados</Button></div>}
        <Table columns={cols} rows={jobs.data?.jobs ?? []} rowKey={(j) => j.id} empty={jobs.data ? 'Todavía no hay escaneos.' : 'Cargando…'} />
      </Card>
      {ai.data && <AiRunsCard data={ai.data} onDone={async (m) => { setToast(m); await ai.reload() }} />}
      </div>
      {upload && <UploadModal assets={active} onClose={() => setUpload(false)} onDone={(m) => { setUpload(false); setToast(m); setTimeout(() => void jobs.reload(), 1500) }} />}
      {compare && <CompareModal job={compare} onClose={() => setCompare(null)} />}
      {consoleJob && <ScanConsole jobId={consoleJob} onClose={() => { setConsoleJob(null); void jobs.reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}

/** D-SRV-2 · Script para revisar el servidor desde dentro (Trivy y Lynis), con el token del CI del proyecto. */
function ServerScriptModal({ asset, onClose }: { asset: Asset; onClose: () => void }) {
  const { project } = useProject()
  const url = `/api/proyectos/${project.key}/seguridad/activos/${asset.id}/script-servidor`
  const file = `gestivapro-servidor-${asset.id}.sh`
  return (
    <Modal title={`Revisar desde dentro · ${asset.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button><a className="btn p" href={url} download>Bajar el script</a></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Sirve también para servidores internos, que no se pueden revisar desde fuera. El script corre en el propio servidor:</p>
      <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 6, fontSize: 13.5 }}>
        <li><b>Trivy</b> revisa los paquetes del sistema con vulnerabilidades conocidas (CVE).</li>
        <li><b>Lynis</b> revisa la configuración y el endurecimiento (SSH, contraseñas, cortafuegos…).</li>
        <li>Solo envía esos dos informes: ni claves ni archivos del servidor.</li>
      </ul>
      <ol style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 8, fontSize: 13.5 }}>
        <li>Instala Lynis (<code>apt install lynis</code> o <code>dnf install lynis</code>) y Trivy (<a href="https://trivy.dev/latest/getting-started/installation/" target="_blank" rel="noreferrer">instrucciones</a>).</li>
        <li>Crea un token en <Link to={`/proyectos/${project.key}/seguridad/ci`}>Conectar CI</Link>: solo sirve para enviar resultados.</li>
        <li>Baja el script, cópialo al servidor y córrelo como root:<pre className="code-block" style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: '6px 0 0' }}>{`sudo GESTIVAPRO_TOKEN='tfc_…' bash ${file}`}</pre></li>
        <li>Para repetirlo cada semana, ponlo en el cron del servidor con el token en un archivo que solo lea root.</li>
      </ol>
      <span className="muted" style={{ fontSize: 12.5 }}>El resultado aparece en el historial de escaneos como «Desde el servidor».</span>
    </Modal>
  )
}

/** S26 (SEC-16): cómo verificar el dominio de un sitio o API antes de usar ZAP. */
function DomainModal({ asset, onClose, onDone }: { asset: Asset; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const form = useSubmit()
  const d = asset.domain
  if (!d) return null
  return (
    <Modal title={`${asset.kind === 'servidor' ? 'Verificar servidor' : 'Verificar dominio'} · ${d.host}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button><Button variant="primary" disabled={form.busy} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${asset.id}/dominio`)).data.message; onDone(m); return m })}>{form.busy ? 'Comprobando…' : 'Comprobar ahora'}</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{asset.kind === 'servidor' ? 'Demuestra que el servidor es tuyo (o de tu cliente) antes de revisarlo desde fuera. Si es una IP, usa el archivo: se busca por https y, si no hay, por http.' : 'Demuestra que el sitio es tuyo (o de tu cliente) antes de atacarlo con ZAP.'} Usa una de las dos formas; se vuelve a revisar sola cada 30 días. Cada nombre se verifica aparte: <b>{d.host}</b> no cubre sus subdominios.</p>
      <ol style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 8, fontSize: 13.5 }}>
        <li>Registro DNS de tipo <b>TXT</b> en <code>{d.host}</code> con este valor:<pre className="code-block" style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: '6px 0 0' }}>{d.token}</pre></li>
        <li>O un archivo de texto con ese mismo valor en:<pre className="code-block" style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: '6px 0 0' }}>{d.file}</pre></li>
      </ol>
      {d.verified && <Notice tone="ok">Verificado {d.method === 'dns' ? 'por DNS' : 'con el archivo'}{d.checked_at ? ` · última revisión ${new Date(d.checked_at).toLocaleDateString('es-PE')}` : ''}.</Notice>}
      {!d.verified && d.error && <Notice>Última revisión: {d.error}.</Notice>}
      {!d.verified && d.grace_until && d.allows_scan && <Notice tone="info">Este sitio ya estaba registrado: ZAP sigue funcionando hasta el {dateEs(d.grace_until)}. Después se bloquea hasta verificar.</Notice>}
      <Notice>{form.error ? form.error.message : null}</Notice>
    </Modal>
  )
}

type DiffItem = { title: string; severity?: string; priority?: string; engine: string; file?: string | null; line?: number | null; location?: string | null; id?: number }
type JobDetail = JobSummary & { asset: { name: string; branch: string | null } | null; diff: null | { new_count: number; gone_count: number; new: DiffItem[]; gone: DiffItem[] } }

/** S25 (SEC-17): lo que trae una rama o un pull request frente a la rama principal (no cambia sus hallazgos). */
function CompareModal({ job, onClose }: { job: Job; onClose: () => void }) {
  const { project } = useProject()
  const { data, error } = useApi<JobDetail>(`/proyectos/${project.key}/seguridad/escaneos/${job.id}`)
  const where = (i: DiffItem) => (i.file ? `${i.file}${i.line ? `:${i.line}` : ''}` : i.location ?? '')
  const level = (i: DiffItem) => LEVEL[i.severity ?? i.priority ?? '']?.[0] ?? i.severity ?? i.priority ?? ''
  const list = (items: DiffItem[], link: boolean) => (
    <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 6, fontSize: 13.5 }}>
      {items.map((i, n) => (
        <li key={n}>
          {link && i.id ? <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${i.id}`}>{i.title}</Link> : <b>{i.title}</b>}
          <span className="muted"> · {level(i)} · {i.engine}{where(i) ? ` · ${where(i)}` : ''}</span>
        </li>
      ))}
    </ul>
  )
  const main = data?.asset?.branch ?? 'la rama principal'
  return (
    <Modal title={`Comparación · ${branchLabel(job)}`} open onClose={onClose} footer={<Button onClick={onClose}>Cerrar</Button>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
        Este escaneo no cambia los hallazgos de {main}: no crea, no cierra ni reabre, y no cuenta para plazos, Estándar ni puertas. Al fusionar, el escaneo de {main} los registra de verdad.
      </p>
      {!data ? <LoadState loading={!error} error={error} /> : !data.diff ? <p className="muted">Este escaneo no tiene comparación.</p> : (
        <>
          <h3 style={{ margin: '8px 0 0', fontSize: 15 }}>{newCount(data.diff.new_count)} respecto a {main}</h3>
          {data.diff.new.length ? list(data.diff.new, false) : <span className="muted">Ninguno: no agrega problemas.</span>}
          <h3 style={{ margin: '8px 0 0', fontSize: 15 }}>{goneCount(data.diff.gone_count)}</h3>
          {data.diff.gone.length ? list(data.diff.gone, true) : <span className="muted">Ninguno.</span>}
          {(data.diff.new_count > data.diff.new.length || data.diff.gone_count > data.diff.gone.length) && <span className="muted" style={{ fontSize: 12.5 }}>Se muestran los primeros 200 de cada lista.</span>}
        </>
      )}
    </Modal>
  )
}

function ProfileCard({ asset, assets, can, onPick, onSaved, onQueued, ai, onAiStarted }: { asset: Asset & { profile: Profile | null }; assets: Asset[]; can: Can; onPick: (id: number) => void; onSaved: (m: string) => void; onQueued: (m: string, jobId?: number) => void; ai?: AiData | null; onAiStarted: (m: string) => Promise<void> }) {
  const { project } = useProject()
  const [mode, setMode] = useState<'motores' | 'ia'>('motores')
  const p = asset.profile
  const [v, setV] = useState<Profile>({ engines: p?.engines ?? ENGINES_FOR[asset.kind], schedule: p?.schedule ?? 'manual', run_hour: p?.run_hour ?? 2, run_weekday: p?.run_weekday ?? 1, timeout_min: p?.timeout_min ?? 30, zap_mode: p?.zap_mode ?? 'pasivo' })
  const form = useSubmit()
  const queue = useSubmit()
  const allowed = ENGINES_FOR[asset.kind]

  return (
    <Card title="Perfil de escaneo">
      {ai !== undefined && (
        <div className="scan-mode" role="radiogroup" aria-label="Tipo de escaneo">
          {([['motores', 'Motores del runner', 'Opengrep, Trivy, ZAP y los demás, con perfil y frecuencia'], ['ia', 'Escaneo con IA', 'La IA revisa hallazgos, código o pantallas, con otras IA']] as const).map(([k, title, help]) => (
            <button key={k} type="button" role="radio" aria-checked={mode === k} className={mode === k ? 'on' : ''} onClick={() => setMode(k)}>
              <b>{title}</b><span>{help}</span>
            </button>
          ))}
        </div>
      )}
      <SelectField label="Activo" value={asset.id} onChange={(e) => onPick(Number(e.target.value))}>
        {assets.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
      </SelectField>
      {mode === 'ia' && ai !== undefined ? <AiScanPanel data={ai} assetId={asset.id} onStarted={async (m) => { await onAiStarted(m) }} /> : <>
      <fieldset style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 6 }}>
        <legend className="fl" style={{ marginBottom: 4 }}>Motores</legend>
        {Object.entries(ENGINES).map(([k, label]) => (
          <label key={k} className="check" style={{ border: '1px solid var(--border)', borderRadius: 10, padding: '10px 12px', alignItems: 'flex-start', ...(allowed.includes(k) ? {} : { opacity: 0.5 }) }}>
            <input type="checkbox" style={{ marginTop: 3 }} disabled={!can.manage || !allowed.includes(k)} checked={v.engines.includes(k)} onChange={(e) => setV({ ...v, engines: e.target.checked ? [...v.engines, k] : v.engines.filter((x) => x !== k) })} />
            <span><b>{label.split(' · ')[0]}</b> · {label.split(' · ').slice(1).join(' · ')}</span>
          </label>
        ))}
      </fieldset>
      <div className="grid-form">
        <SelectField label="Frecuencia" value={v.schedule} disabled={!can.manage} onChange={(e) => setV({ ...v, schedule: e.target.value })}>
          <option value="manual">Manual</option><option value="diario">Diario</option><option value="semanal">Semanal</option>
        </SelectField>
        {v.schedule !== 'manual' && (
          <SelectField label="Hora" value={v.run_hour} disabled={!can.manage} onChange={(e) => setV({ ...v, run_hour: Number(e.target.value) })}>
            {Array.from({ length: 24 }, (_, h) => <option key={h} value={h}>{String(h).padStart(2, '0')}:00</option>)}
          </SelectField>
        )}
        {v.schedule === 'semanal' && (
          <SelectField label="Día" value={v.run_weekday} disabled={!can.manage} onChange={(e) => setV({ ...v, run_weekday: Number(e.target.value) })}>
            {['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'].map((d, i) => <option key={d} value={i + 1}>{d}</option>)}
          </SelectField>
        )}
        <SelectField label="Tiempo máximo" value={v.timeout_min} disabled={!can.manage} onChange={(e) => setV({ ...v, timeout_min: Number(e.target.value) })}>
          <option value={15}>15 minutos</option><option value={30}>30 minutos</option><option value={60}>60 minutos</option>
        </SelectField>
        {asset.kind === 'url' && (
          <SelectField label="Modo de ZAP" value={v.zap_mode} disabled={!can.manage} onChange={(e) => setV({ ...v, zap_mode: e.target.value })}>
            <option value="pasivo">Pasivo (rápido, solo observa)</option><option value="activo">Activo (completo, envía ataques de prueba)</option>
          </SelectField>
        )}
        {asset.kind === 'servidor' && (
          <SelectField label="Intensidad" value={v.zap_mode} disabled={!can.manage} onChange={(e) => setV({ ...v, zap_mode: e.target.value })}>
            <option value="pasivo">Suave (1000 puertos comunes, sin pruebas intrusivas)</option><option value="activo">Completa (todos los puertos; pide la política de pruebas activas)</option>
          </SelectField>
        )}
      </div>
      <span className="muted" style={{ fontSize: 12.5 }}>«En cada push» se hace desde el CI del equipo (pestaña Conectar CI). Con el aviso de GitHub (D-01) también podrá hacerlo el runner.</span>
      <Notice tone="ok">{form.ok ?? queue.ok}</Notice>
      <Notice>{form.error?.message ?? queue.error?.message ?? null}</Notice>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        {can.manage && <Button variant="primary" disabled={form.busy || v.engines.length === 0} onClick={() => void form.run(async () => { const { data } = await api.put<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${asset.id}/perfil`, v); onSaved(data.message) })}>Guardar perfil</Button>}
        {can.scan && <Button disabled={queue.busy} onClick={() => void queue.run(async () => { const { data } = await api.post<{ data: { id: number }; message: string }>(`/proyectos/${project.key}/seguridad/escaneos`, { asset_id: asset.id }); onQueued(data.message, data.data?.id) })}>Escanear ahora</Button>}
      </div>
      </>}
    </Card>
  )
}

function UploadModal({ assets, onClose, onDone }: { assets: Asset[]; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [assetId, setAssetId] = useState(String(assets[0]?.id ?? ''))
  const [files, setFiles] = useState<File[]>([])
  const form = useSubmit()
  return (
    <Modal
      title="Subir archivo de resultados"
      open
      onClose={onClose}
      footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || files.length === 0} onClick={() => form.run(async () => { const body = new FormData(); body.append('asset_id', assetId); files.forEach((f) => body.append('files[]', f)); onDone((await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/escaneos/subir`, body)).data.message) })}>Subir</Button></>}
    >
      <SelectField label="Activo" value={assetId} onChange={(e) => setAssetId(e.target.value)}>
        {assets.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
      </SelectField>
      <label className="fl">
        Archivos (hasta 10, de 20 MB cada uno)
        <input className="in" type="file" multiple accept=".sarif,.json" onChange={(e) => setFiles(Array.from(e.target.files ?? []))} />
      </label>
      <span className="muted" style={{ fontSize: 12.5 }}>Se aceptan SARIF 2.1 (Opengrep, Semgrep, Gitleaks, Trivy), JSON de Trivy, JSON de ZAP y SBOM CycloneDX o SPDX. Los secretos que traigan se borran antes de guardar.</span>
      <Notice>{form.error ? form.error.message : null}</Notice>
    </Modal>
  )
}

// ---------- Conectar CI ----------

function Step({ n, title, children }: { n: number; title: string; children: ReactNode }) {
  return (
    <section className="card card-sec" aria-label={`Paso ${n}`}>
      <div style={{ display: 'flex', gap: 12, alignItems: 'flex-start' }}>
        <span className="av" style={{ flex: 'none' }}>{n}</span>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 10, minWidth: 0, flex: 1 }}>
          <h2 style={{ fontSize: 16 }}>{title}</h2>
          {children}
        </div>
      </div>
    </section>
  )
}

type CiData = { url: string; project: string; tokens: { id: number; name: string; prefix: string; expires_at: string; last_used_at: string | null; revoked: boolean; usable: boolean; created_by: string | null }[]; last: (JobSummary & { files: number }) | null; can: Can }

function CiTab() {
  const { project } = useProject()
  const { data, reload } = useApi<CiData>(`/proyectos/${project.key}/seguridad/ci`)
  const [ci, setCi] = useState<'gh' | 'gl'>('gh')
  const [name, setName] = useState('GitHub Actions')
  const [token, setToken] = useState<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()
  const template = ci === 'gh' ? githubActions(project.key) : gitlabCi(project.key)

  return (
    <SecurityShell slug="ci" intro="Con esto, cada cambio en el repositorio se escanea en el CI del equipo y los resultados llegan solos a este proyecto. El código no sale del CI: solo se envían los resultados.">
      <Step n={1} title="Crea un token del proyecto">
        <span className="muted" style={{ fontSize: 13.5 }}>Solo sirve para enviar resultados a este proyecto, vence en 1 año y se puede revocar. Se muestra una sola vez.</span>
        {data?.can.manage ? (
          <>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <div style={{ flex: '1 1 220px' }}><TextField label="Nombre del token" value={name} onChange={(e) => setName(e.target.value)} error={form.field('name')} /></div>
              <Button variant="primary" disabled={form.busy || !name.trim()} onClick={() => void form.run(async () => { const { data: r } = await api.post<{ data: { token: string }; message: string }>(`/proyectos/${project.key}/seguridad/ci/tokens`, { name }); setToken(r.data.token); await reload(); return r.message })}>Crear token</Button>
            </div>
            {token && <Notice tone="info">Token (cópialo ahora, no se vuelve a mostrar): <code style={{ overflowWrap: 'anywhere' }}>{token}</code></Notice>}
            <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
            {data.tokens.length > 0 && (
              <Table
                columns={[
                  { key: 'n', title: 'Token', render: (t) => <><b>{t.name}</b><div className="muted" style={{ fontSize: 12 }}><code>{t.prefix}…</code>{t.created_by ? ` · ${t.created_by}` : ''}</div></> },
                  { key: 'e', title: 'Estado', render: (t) => (t.revoked ? <Chip tone="gris">Revocado</Chip> : t.usable ? <Chip tone="ok">Vigente hasta {new Date(t.expires_at).toLocaleDateString('es-PE')}</Chip> : <Chip tone="crit">Vencido</Chip>) },
                  { key: 'u', title: 'Último uso', render: (t) => (t.last_used_at ? when(t.last_used_at) : 'Nunca') },
                  { key: 'x', title: '', render: (t) => t.usable && <Button small onClick={async () => { if (!window.confirm(`¿Revocar el token «${t.name}»? El CI que lo use dejará de enviar resultados.`)) return; try { setToast((await api.delete<{ message: string }>(`/proyectos/${project.key}/seguridad/ci/tokens/${t.id}`)).data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>Revocar</Button> },
                ] satisfies Column<CiData['tokens'][number]>[]}
                rows={data.tokens}
                rowKey={(t) => t.id}
              />
            )}
          </>
        ) : (
          <span className="muted" style={{ fontSize: 13.5 }}>Pídele el token a quien administra la seguridad del proyecto.</span>
        )}
      </Step>
      <Step n={2} title="Guárdalo como secreto del repositorio">
        <div style={{ display: 'grid', gridTemplateColumns: 'minmax(140px, max-content) 1fr', gap: '6px 12px', fontSize: 13.5 }}>
          <code>GESTIVAPRO_URL</code><code style={{ overflowWrap: 'anywhere' }}>{data?.url ?? '…'}</code>
          <code>GESTIVAPRO_TOKEN</code><span>el token del paso 1</span>
        </div>
        <span className="muted" style={{ fontSize: 12.5 }}>La plantilla ya indica el proyecto ({project.key}). Si tu CI ya usa los nombres anteriores <code>TASKFLOW_URL</code> y <code>TASKFLOW_TOKEN</code>, sigue funcionando.</span>
      </Step>
      <Step n={3} title="Copia la plantilla en tu repositorio">
        <div className="tabs" role="tablist" style={{ gap: 16 }}>
          <button type="button" role="tab" aria-selected={ci === 'gh'} className={`tb${ci === 'gh' ? ' on' : ''}`} onClick={() => setCi('gh')}>GitHub Actions</button>
          <button type="button" role="tab" aria-selected={ci === 'gl'} className={`tb${ci === 'gl' ? ' on' : ''}`} onClick={() => setCi('gl')}>GitLab CI</button>
        </div>
        <span style={{ fontSize: 13.5 }}>Archivo: <code>{ci === 'gh' ? '.github/workflows/gestivapro.yml' : '.gitlab-ci.yml (agrega este trabajo)'}</code></span>
        <pre style={{ margin: 0, padding: 12, background: 'var(--surface-alt)', border: '1px solid var(--border)', borderRadius: 10, fontSize: 12, overflowX: 'auto', maxHeight: 360 }}>{template}</pre>
        <span className="muted" style={{ fontSize: 12.5 }}>Cada motor va fijado por versión y huella SHA-256, y la acción de checkout por su commit (después del ataque a Trivy de 2026 no se usan etiquetas sueltas).</span>
        <span className="muted" style={{ fontSize: 12.5 }}>En un pull request (o merge request) se envía el commit real del PR, su número y la rama de origen: el resultado se compara con la rama principal y no cierra ni reabre sus hallazgos. Para esperar el resultado, el CI puede consultar <code>GET $GESTIVAPRO_URL/api/v1/escaneos/NÚMERO</code> con el mismo token.</span>
        <div><Button small onClick={() => void navigator.clipboard.writeText(template).then(() => setToast('Plantilla copiada.'))}>Copiar plantilla completa</Button></div>
      </Step>
      <Step n={4} title="Comprueba el primer envío">
        {data?.last ? (
          <span style={{ fontSize: 13.5 }}>
            <Chip tone={STATUS[data.last.status]?.[1] ?? 'gris'}>{STATUS[data.last.status]?.[0] ?? data.last.status}</Chip> Último envío desde el CI: {when(data.last.queued_at)} · {data.last.files} archivo(s) · {data.last.scope === 'rama' ? `${branchLabel(data.last)} · ` : ''}{data.last.status === 'terminado' ? result(data.last.summary, data.last.scope) : data.last.error ?? 'procesando'}
          </span>
        ) : (
          <span className="muted" style={{ fontSize: 13.5 }}>Todavía no llegó ningún envío del CI.</span>
        )}
        <div><Button small onClick={() => void reload()}>Volver a revisar</Button></div>
      </Step>
      <Toast message={toast} onDone={() => setToast(null)} />
    </SecurityShell>
  )
}
