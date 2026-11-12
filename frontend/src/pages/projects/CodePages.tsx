import { useState, type ReactNode } from 'react'
import { Link, NavLink, useParams } from 'react-router'
import { LoadState, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Kpi, KpiGrid, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from './ProjectRoute'

/** Proyecto · Código (GitHub): evaluación, pull requests, commits, CI, releases, contribuidores y conexión. */

const TABS = [
  { slug: '', label: 'Evaluación', title: 'Código (GitHub)', intro: 'Repositorio conectado, PR, CI y métricas DORA.' },
  { slug: 'pr', label: 'Pull requests', title: 'Pull requests', intro: 'PR abiertos y cerrados, vinculados a incidencias por la clave en el título o la rama.' },
  { slug: 'commits', label: 'Commits', title: 'Commits', intro: 'Commits recientes de la rama principal.' },
  { slug: 'ci', label: 'CI / Builds', title: 'CI / Builds', intro: 'Ejecuciones de integración continua (GitHub Actions). Para que el CI envíe sus escaneos, ve a Seguridad › Conectar CI.' },
  { slug: 'releases', label: 'Releases', title: 'Releases', intro: 'Releases publicados en GitHub y su versión en el proyecto.' },
  { slug: 'contribuidores', label: 'Contribuidores', title: 'Contribuidores', intro: 'Quién aporta código y cuánto revisa (últimos 30 días).' },
  { slug: 'conexion', label: 'Conexión', title: 'Conexión', intro: 'Repositorio de GitHub conectado y opciones de vinculación.' },
]

type Repo = { full_name: string; default_branch: string; url: string; has_token: boolean; sync_enabled: boolean; last_synced_at: string | null; last_sync_error: string | null; large_pr_lines: number } | null

type PrRow = { number: number; title: string; author: string | null; state: 'abierto' | 'fusionado' | 'cerrado'; size: number; large: boolean; ci: string | null; review_state: string; at: string | null; url: string | null; issues: string[] }

const CI: Record<string, [string, ChipTone]> = { correcto: ['Verde', 'ok'], falla: ['Falla', 'crit'], en_curso: ['En curso', 'baja'], cancelado: ['Cancelado', 'gris'] }
const REVIEW: Record<string, [string, ChipTone | null]> = { pendiente: ['Pendiente', null], aprobada: ['Aprobada', null], cambios: ['Pide cambios', 'alta'], sin_revision: ['Sin revisión', 'crit'] }
const PR_STATE: Record<string, [string, ChipTone]> = { abierto: ['Abierto', 'baja'], fusionado: ['Fusionado', 'lila'], cerrado: ['Cerrado', 'gris'] }

export function CodeRoute() {
  const { tab = '' } = useParams()
  const { can } = useProject()
  const meta = TABS.find((t) => t.slug === tab) ?? TABS[0]

  if (!can('code_view')) {
    return (
      <CodeShell slug={meta.slug}>
        <EmptyState title="Tu rol no ve el código del proyecto">
          <p className="muted">Puedes ver las versiones y en qué entorno está cada una en Ciclo de vida › Entornos y despliegues.</p>
        </EmptyState>
      </CodeShell>
    )
  }
  switch (meta.slug) {
    case 'pr': return <PullRequestsTab />
    case 'commits': return <CommitsTab />
    case 'ci': return <CiTab />
    case 'releases': return <ReleasesTab />
    case 'contribuidores': return <PeopleTab />
    case 'conexion': return <ConnectionTab />
    default: return <OverviewTab />
  }
}

function CodeShell({ slug, children }: { slug: string; children: ReactNode }) {
  const { project } = useProject()
  const meta = TABS.find((t) => t.slug === slug) ?? TABS[0]
  return (
    <ProjectShell
      title={meta.title}
      tabs={
        <nav className="tabs" aria-label="Pestañas">
          {TABS.map((t) => (
            <NavLink key={t.slug} end to={`/proyectos/${project.key}/codigo${t.slug ? `/${t.slug}` : ''}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>
              {t.label}
            </NavLink>
          ))}
        </nav>
      }
    >
      <p className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>{meta.intro}</p>
      {children}
    </ProjectShell>
  )
}

/** Aviso cuando no hay repositorio, o datos del repositorio y botón «Sincronizar ahora». */
function RepoBar({ repo, onSynced }: { repo: Repo; onSynced?: () => void }) {
  const { project, can } = useProject()
  const [toast, setToast] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  if (!repo) {
    return (
      <Notice tone="info">
        Este proyecto todavía no tiene un repositorio conectado.{' '}
        {can('manage') ? <Link to={`/proyectos/${project.key}/codigo/conexion`}>Conéctalo en la pestaña Conexión</Link> : 'Pídele al líder que lo conecte.'}
      </Notice>
    )
  }
  const sync = async () => {
    setBusy(true)
    try {
      setToast((await api.post<{ message: string }>(`/proyectos/${project.key}/codigo/sincronizar`)).data.message)
      onSynced?.()
    } catch (e) {
      setToast(readError(e).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap', fontSize: 13.5 }}>
      <a href={repo.url} target="_blank" rel="noreferrer noopener"><b>{repo.full_name}</b></a>
      <span className="muted">rama principal {repo.default_branch}</span>
      <span className="muted">· {repo.has_token ? (repo.last_synced_at ? `leído ${dateTime(repo.last_synced_at)}` : 'sin leer todavía') : 'datos de demostración (sin token)'}</span>
      {repo.last_sync_error && <Chip tone="crit">{repo.last_sync_error}</Chip>}
      {repo.has_token && project.status !== 'archivado' && <Button small disabled={busy} onClick={() => void sync()}>{busy ? 'Sincronizando…' : 'Sincronizar ahora'}</Button>}
      <Toast message={toast} onDone={() => setToast(null)} />
    </div>
  )
}

const prColumns = (withSize: boolean): Column<PrRow>[] => [
  { key: 'n', title: 'PR', render: (p) => (p.url ? <a href={p.url} target="_blank" rel="noreferrer noopener">#{p.number}</a> : `#${p.number}`) },
  { key: 't', title: 'Título', render: (p) => <>{p.title}{!withSize && p.large ? ` (${p.size} líneas)` : ''}<IssueLinks keys={p.issues} /></> },
  { key: 'a', title: 'Autor', render: (p) => p.author ?? '—' },
  ...(withSize ? [{ key: 's', title: 'Tamaño', render: (p: PrRow) => <span style={p.large ? { color: 'var(--chip-crit)', fontWeight: 600 } : undefined}>{p.size} líneas</span> }, { key: 'e', title: 'Estado', render: (p: PrRow) => <Chip tone={PR_STATE[p.state][1]}>{PR_STATE[p.state][0]}</Chip> }] : []),
  { key: 'ci', title: 'CI', render: (p) => (p.ci ? <Chip tone={CI[p.ci][1]}>{CI[p.ci][0]}</Chip> : <span className="muted">—</span>) },
  { key: 'r', title: 'Revisión', render: (p) => { const [label, tone] = REVIEW[p.review_state] ?? [p.review_state, null]; return tone ? <Chip tone={tone}>{label}</Chip> : label } },
]

function IssueLinks({ keys }: { keys: string[] }) {
  const { project } = useProject()
  if (!keys.length) return null
  return (
    <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', marginTop: 4 }}>
      {keys.map((k) => <Link key={k} to={`/proyectos/${project.key}/incidencias/${k.split('-').pop()}`} style={{ fontSize: 12 }}>{k}</Link>)}
    </div>
  )
}

type Dora = { deploy_frequency: number | null; lead_time_hours: number | null; change_failure_pct: number | null; large_unreviewed_pct: number | null; large_pr_lines: number; prod_deployments: number; large_prs: number }

// Con coma decimal, como el prototipo (4,2 / día).
const num = (n: number) => n.toLocaleString('es', { maximumFractionDigits: 1 })

function OverviewTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; dora: Dora; pull_requests: PrRow[] }>(`/proyectos/${project.key}/codigo`)
  const d = data?.dora
  const none = 'Sin datos todavía'
  return (
    <CodeShell slug="">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <KpiGrid>
        <Kpi color="#22A55A" value={d?.deploy_frequency != null ? `${num(d.deploy_frequency)} / día` : none} label="Frecuencia de despliegue" />
        <Kpi color="#2F80D1" value={d?.lead_time_hours != null ? `${num(d.lead_time_hours)} h` : none} label="Tiempo de cambio" />
        <Kpi color="#F4B400" value={d?.change_failure_pct != null ? `${d.change_failure_pct}%` : none} label="Fallos de cambio" />
        <Kpi color="#E5484D" value={d?.large_unreviewed_pct != null ? `${d.large_unreviewed_pct}%` : none} label="PR grandes sin revisión" />
      </KpiGrid>
      {d && <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Últimos 30 días: {d.prod_deployments} despliegues a Producción y {d.large_prs} PR fusionados de más de {d.large_pr_lines} líneas.</p>}
      <Card title="Pull requests recientes">
        <Table columns={prColumns(false)} rows={data?.pull_requests ?? []} rowKey={(p) => p.number} empty={data ? 'Todavía no hay pull requests.' : 'Cargando…'} state={{ loading, error, reload }} />
        <Link to={`/proyectos/${project.key}/seguridad/riesgo-ia`} style={{ fontSize: 13 }}>Ver el riesgo del código hecho con IA</Link>
      </Card>
    </CodeShell>
  )
}

function PullRequestsTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; pull_requests: PrRow[] }>(`/proyectos/${project.key}/codigo/pr`)
  return (
    <CodeShell slug="pr">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <Card title="Pull requests">
        <Table columns={prColumns(true)} rows={data?.pull_requests ?? []} rowKey={(p) => p.number} empty={data ? 'Todavía no hay pull requests.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </CodeShell>
  )
}

type CommitRow = { sha: string; short: string; message: string; author: string | null; at: string | null; url: string | null; issues: string[] }

function CommitsTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; commits: CommitRow[] }>(`/proyectos/${project.key}/codigo/commits`)
  const cols: Column<CommitRow>[] = [
    { key: 'c', title: 'Commit', render: (c) => <code>{c.url ? <a href={c.url} target="_blank" rel="noreferrer noopener">{c.short}</a> : c.short}</code> },
    { key: 'm', title: 'Mensaje', render: (c) => <>{c.message}<IssueLinks keys={c.issues} /></> },
    { key: 'a', title: 'Autor', render: (c) => c.author ?? '—' },
    { key: 'w', title: 'Cuándo', render: (c) => <span style={{ whiteSpace: 'nowrap' }}>{when(c.at)}</span> },
  ]
  return (
    <CodeShell slug="commits">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <Card title={data?.repository?.default_branch ?? 'main'}>
        <Table columns={cols} rows={data?.commits ?? []} rowKey={(c) => c.sha} empty={data ? 'Todavía no hay commits.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </CodeShell>
  )
}

type Run = { id: number; number: number; name: string | null; branch: string | null; steps: string[]; result: string; summary: string | null; duration_seconds: number | null; at: string | null; url: string | null }

function CiTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; runs: Run[] }>(`/proyectos/${project.key}/codigo/ci`)
  const cols: Column<Run>[] = [
    { key: 'n', title: 'Ejecución', render: (r) => (r.url ? <a href={r.url} target="_blank" rel="noreferrer noopener">#{r.number}</a> : `#${r.number}`) },
    { key: 'b', title: 'Rama', render: (r) => r.branch ?? '—' },
    { key: 's', title: 'Pasos', render: (r) => r.steps.length ? r.steps.join(' · ') : '—' },
    { key: 'r', title: 'Resultado', render: (r) => <Chip tone={CI[r.result]?.[1] ?? 'gris'}>{r.result === 'correcto' ? 'Correcto' : (r.summary ?? CI[r.result]?.[0] ?? r.result)}</Chip> },
    { key: 'd', title: 'Duración', render: (r) => (r.duration_seconds != null ? `${Math.max(1, Math.round(r.duration_seconds / 60))} min` : '—') },
  ]
  return (
    <CodeShell slug="ci">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <Card title="Ejecuciones">
        <Table columns={cols} rows={data?.runs ?? []} rowKey={(r) => r.id} empty={data ? 'Todavía no hay ejecuciones de GitHub Actions.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </CodeShell>
  )
}

type ReleaseRow = { id: number; tag: string; name: string | null; at: string | null; url: string | null; version: { id: number; name: string } | null; version_manual: boolean }

function ReleasesTab() {
  const { project, can } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; releases: ReleaseRow[]; versions: { id: number; name: string }[] }>(`/proyectos/${project.key}/codigo/releases`)
  const [toast, setToast] = useState<string | null>(null)
  const manage = can('manage') && project.status !== 'archivado'
  const setVersion = async (r: ReleaseRow, versionId: string) => {
    try {
      setToast((await api.patch<{ message: string }>(`/proyectos/${project.key}/codigo/releases/${r.id}`, { version_id: versionId ? Number(versionId) : null })).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  const cols: Column<ReleaseRow>[] = [
    { key: 't', title: 'Release', render: (r) => (r.url ? <a href={r.url} target="_blank" rel="noreferrer noopener">{r.tag}</a> : r.tag) },
    { key: 'f', title: 'Fecha', render: (r) => (r.at ? new Date(r.at).toLocaleDateString('es-PE') : '—') },
    {
      key: 'v',
      title: 'Versión del proyecto',
      render: (r) =>
        manage ? (
          <select className="in" style={{ padding: '5px 8px' }} aria-label={`Versión de ${r.tag}`} value={r.version?.id ?? ''} onChange={(e) => void setVersion(r, e.target.value)}>
            <option value="">Sin versión</option>
            {data?.versions.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
          </select>
        ) : (r.version?.name ?? '—'),
    },
    { key: 'e', title: 'Estándar mínimo', render: (r) => (r.version ? <Link to={`/proyectos/${project.key}/entrega`}>Ver semáforo</Link> : <span className="muted">—</span>) },
  ]
  return (
    <CodeShell slug="releases">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <Card title="Releases">
        <Table columns={cols} rows={data?.releases ?? []} rowKey={(r) => r.id} empty={data ? 'Todavía no hay releases publicados.' : 'Cargando…'} state={{ loading, error, reload }} />
        <span className="muted" style={{ fontSize: 13 }}>La versión se enlaza sola por el nombre (v2.3.0 → 2.3); si no coincide, elígela a mano.</span>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </CodeShell>
  )
}

type Person = { name: string; login: string | null; commits: number; pull_requests: number; reviews: number }

function PeopleTab() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<{ repository: Repo; people: Person[] }>(`/proyectos/${project.key}/codigo/contribuidores`)
  const cols: Column<Person>[] = [
    { key: 'n', title: 'Persona', render: (p) => <>{p.name}{p.login && p.login !== p.name && <div className="muted" style={{ fontSize: 12 }}>@{p.login}</div>}</> },
    { key: 'c', title: 'Commits', render: (p) => p.commits },
    { key: 'p', title: 'PR', render: (p) => p.pull_requests },
    { key: 'r', title: 'Revisiones', render: (p) => p.reviews },
  ]
  return (
    <CodeShell slug="contribuidores">
      {data && <RepoBar repo={data.repository} onSynced={() => void reload()} />}
      <Card title="Últimos 30 días">
        <Table columns={cols} rows={data?.people ?? []} rowKey={(p) => p.login ?? p.name} empty={data ? 'Sin actividad en los últimos 30 días.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
    </CodeShell>
  )
}

type Connection = {
  repository: null | {
    full_name: string
    default_branch: string
    has_token: boolean
    token_hint: string | null
    token_can_write: boolean
    options: { branch_state_id: number | null; pr_open_state_id: number | null; pr_merged_state_id: number | null }
    large_pr_lines: number
    sync_enabled: boolean
    last_synced_at: string | null
    last_sync_error: string | null
    hook_url: string
    has_hook_secret: boolean
    last_hook_at: string | null
  }
  states: { id: number; name: string }[]
}

function ConnectionTab() {
  const { project, can } = useProject()
  if (!can('manage')) {
    return (
      <CodeShell slug="conexion">
        <EmptyState title="Solo quien administra el proyecto conecta el repositorio" />
      </CodeShell>
    )
  }
  return <ConnectionForm key={project.key} />
}

function ConnectionForm() {
  const { project } = useProject()
  const { data, reload, error, loading } = useApi<Connection>(`/proyectos/${project.key}/codigo/conexion`)
  if (!data) return <CodeShell slug="conexion"><LoadState loading={loading} error={error} onRetry={() => void reload()} /></CodeShell>
  return <ConnectionEditor data={data} reload={reload} />
}

function ConnectionEditor({ data, reload }: { data: Connection; reload: () => Promise<void> }) {
  const { project } = useProject()
  const repo = data.repository
  const byName = (re: RegExp) => data.states.find((s) => re.test(s.name))?.id ?? data.states[1]?.id ?? null
  const [v, setV] = useState({
    repository: repo?.full_name ?? '',
    token: '',
    branch_on: !!repo?.options.branch_state_id,
    branch_state_id: repo?.options.branch_state_id ?? byName(/progreso/i),
    pr_open_on: !!repo?.options.pr_open_state_id,
    pr_open_state_id: repo?.options.pr_open_state_id ?? byName(/revisi/i),
    pr_merged_on: !!repo?.options.pr_merged_state_id,
    pr_merged_state_id: repo?.options.pr_merged_state_id ?? data.states[data.states.length - 1]?.id ?? null,
    large_pr_lines: repo?.large_pr_lines ?? 400,
    sync_enabled: repo?.sync_enabled ?? true,
  })
  const [hook, setHook] = useState<{ url: string; secret: string } | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()
  const archived = project.status === 'archivado'

  const save = () =>
    form.run(async () => {
      const { data: res } = await api.put<{ message: string }>(`/proyectos/${project.key}/codigo/conexion`, {
        repository: v.repository.trim(),
        token: v.token.trim() || null,
        branch_state_id: v.branch_on ? v.branch_state_id : null,
        pr_open_state_id: v.pr_open_on ? v.pr_open_state_id : null,
        pr_merged_state_id: v.pr_merged_on ? v.pr_merged_state_id : null,
        large_pr_lines: v.large_pr_lines,
        sync_enabled: v.sync_enabled,
      })
      setV((x) => ({ ...x, token: '' }))
      await reload()
      return res.message
    })

  const stateSelect = (label: string, key: 'branch_state_id' | 'pr_open_state_id' | 'pr_merged_state_id', on: 'branch_on' | 'pr_open_on' | 'pr_merged_on') => (
    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', fontSize: 14 }}>
      <label className="check" style={{ margin: 0 }}>
        <input type="checkbox" checked={v[on]} disabled={archived} onChange={(e) => setV({ ...v, [on]: e.target.checked })} /> {label}
      </label>
      <select className="in" style={{ padding: '5px 8px' }} aria-label={`Estado para «${label}»`} disabled={archived || !v[on]} value={v[key] ?? ''} onChange={(e) => setV({ ...v, [key]: Number(e.target.value) })}>
        {data.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
      </select>
    </div>
  )

  return (
    <CodeShell slug="conexion">
      <Card title="Repositorio">
        <div className="grid-form">
          <TextField label="Repositorio" placeholder="dueño/nombre, por ejemplo pcl/portal-pagos" value={v.repository} disabled={archived} onChange={(e) => setV({ ...v, repository: e.target.value })} error={form.field('repository')} />
          <TextField
            label="Token de GitHub"
            type="password"
            autoComplete="off"
            placeholder={repo?.has_token ? `Guardado (termina en ${repo.token_hint}). Déjalo vacío para conservarlo.` : 'github_pat_…'}
            value={v.token}
            disabled={archived}
            onChange={(e) => setV({ ...v, token: e.target.value })}
            error={form.field('token')}
            hint="Token «fine-grained» solo para este repositorio, con permiso de lectura de contenido, PR, Actions y deployments. Se guarda cifrado y no se vuelve a mostrar."
          />
          <TextField label="PR grande desde (líneas)" type="number" min={50} max={5000} value={v.large_pr_lines} disabled={archived} onChange={(e) => setV({ ...v, large_pr_lines: Number(e.target.value) })} error={form.field('large_pr_lines')} />
          <label className="check" style={{ alignSelf: 'end' }}>
            <input type="checkbox" checked={v.sync_enabled} disabled={archived} onChange={(e) => setV({ ...v, sync_enabled: e.target.checked })} /> Sincronizar cada 5 minutos
          </label>
        </div>
        <h3 style={{ fontSize: 14, margin: '6px 0 0' }}>Automatismos (respetan las reglas del flujo)</h3>
        {stateSelect('Crear rama al mover a', 'branch_state_id', 'branch_on')}
        {v.branch_on && repo && !repo.token_can_write && <Notice tone="info">Para crear ramas el token necesita permiso de escritura de contenido («Contents: Read and write»).</Notice>}
        {stateSelect('Mover al abrir un PR a', 'pr_open_state_id', 'pr_open_on')}
        {stateSelect('Mover al fusionar el PR a', 'pr_merged_state_id', 'pr_merged_on')}
        <Notice tone="ok">{form.ok}</Notice>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
        {!archived && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <Button variant="primary" disabled={form.busy || !v.repository} onClick={() => void save()}>{form.busy ? 'Probando el token…' : 'Guardar'}</Button>
            {repo && (
              <Button onClick={async () => { if (!window.confirm(`¿Desconectar ${repo.full_name}? Se borra lo leído de GitHub (commits, PR, CI y releases).`)) return; try { setToast((await api.delete<{ message: string }>(`/proyectos/${project.key}/codigo/conexion`)).data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>
                Desconectar
              </Button>
            )}
          </div>
        )}
      </Card>
      {repo && (
        <Card title="Estado">
          <div style={{ fontSize: 14, display: 'flex', flexDirection: 'column', gap: 4 }}>
            <span>Última lectura: {repo.last_synced_at ? dateTime(repo.last_synced_at) : 'todavía no'}{repo.last_sync_error && <> · <Chip tone="crit">{repo.last_sync_error}</Chip></>}</span>
            <span>Rama principal: {repo.default_branch} · el token {repo.token_can_write ? 'puede crear ramas' : 'solo lee'}</span>
          </div>
        </Card>
      )}
      {repo && (
        <Card title="Aviso instantáneo de GitHub (webhook)">
          <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
            Con el webhook, GitHub avisa al instante y no hay que esperar 5 minutos. Necesita que GestivaPro tenga una dirección pública: se activa cuando haya dominio (D-01). Hasta entonces funciona la sincronización periódica.
          </p>
          <div style={{ fontSize: 13.5 }}>Dirección: <code style={{ overflowWrap: 'anywhere' }}>{repo.hook_url}</code></div>
          <div style={{ fontSize: 13.5 }}>{repo.has_hook_secret ? 'Secreto guardado.' : 'Sin secreto todavía.'} {repo.last_hook_at && `Último aviso: ${dateTime(repo.last_hook_at)}.`}</div>
          {hook && <Notice tone="info">Secreto (cópialo ahora, no se vuelve a mostrar): <code style={{ overflowWrap: 'anywhere' }}>{hook.secret}</code></Notice>}
          {!archived && <Button small onClick={async () => { try { const { data: r } = await api.post<{ data: { url: string; secret: string }; message: string }>(`/proyectos/${project.key}/codigo/webhook-secreto`); setHook(r.data); setToast(r.message); await reload() } catch (e) { setToast(readError(e).message) } }}>{repo.has_hook_secret ? 'Cambiar el secreto' : 'Generar secreto'}</Button>}
        </Card>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </CodeShell>
  )
}
