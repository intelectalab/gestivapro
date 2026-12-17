import { useState } from 'react'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, when } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from '../config/ConfigLayout'
import { PlatformLayout } from './PlatformPages'

/**
 * Runners (S4 · paso 2) en Plataforma (superadministrador) y en Configuración › Integraciones externas
 * (Administrador de la organización), y el estado de EPSS, KEV, OSV y la base de Trivy.
 */

/** Nombre sugerido, variable del token en runner/.env y cómo se levanta cada clase de runner. */
const RUNNER_SETUP: Record<string, { name: string; env: string; up: string }> = {
  codigo: { name: 'runner-codigo-1', env: 'TFA_RUNNER_TOKEN', up: 'up -d --scale runner-codigo=2' },
  dast: { name: 'runner-dast', env: 'TFA_DAST_TOKEN', up: '--profile dast up -d runner-dast' },
  // D-SRV-7: la imagen se construye con las huellas de naabu y Nuclei (ver runner/Dockerfile.servers).
  serv: { name: 'runner-servidores', env: 'TFA_SERV_TOKEN', up: '--profile servidores up -d runner-servidores' },
}

type Runner = { id: number; name: string; kind: 'codigo' | 'dast' | 'nube' | 'ia' | 'serv'; engines: string[]; prefix: string; scope: string | null; status: string; online: boolean; version: string | null; last_seen_at: string | null; last_ip: string | null; jobs_today: number }

const ENGINE_NAMES: Record<string, string> = { opengrep: 'Opengrep', gitleaks: 'Gitleaks', trivy: 'Trivy', syft: 'Syft', zap: 'ZAP' }

function runnerColumns(onRevoke: (r: Runner) => void): Column<Runner>[] {
  return [
    { key: 'n', title: 'Runner', render: (r) => <><b>{r.name}</b><div className="muted" style={{ fontSize: 12 }}><code>{r.prefix}…</code>{r.version ? ` · versión ${r.version}` : ''}</div></> },
    { key: 'a', title: 'Alcance', render: (r) => r.scope ?? 'Plataforma' },
    { key: 'm', title: 'Motores', render: (r) => r.engines.map((e) => ENGINE_NAMES[e] ?? e).join(', ') },
    { key: 'e', title: 'Estado', render: (r) => (r.status === 'revocado' ? <Chip tone="gris">Revocado</Chip> : r.online ? <Chip tone="ok">Activo</Chip> : <Chip tone="media">Sin contacto</Chip>) },
    { key: 'u', title: 'Último contacto', render: (r) => <>{r.last_seen_at ? when(r.last_seen_at) : 'Nunca'}{r.last_ip && <div className="muted" style={{ fontSize: 12 }}>{r.last_ip}</div>}</> },
    { key: 't', title: 'Trabajos hoy', render: (r) => r.jobs_today },
    { key: 'x', title: '', render: (r) => r.status !== 'revocado' && <Button small onClick={() => onRevoke(r)}>Revocar</Button> },
  ]
}

function NewRunner({ endpoint, onCreated }: { endpoint: string; onCreated: () => void }) {
  const [v, setV] = useState({ name: 'runner-codigo-1', kind: 'codigo' })
  const [created, setCreated] = useState<{ token: string; kind: string } | null>(null)
  const form = useSubmit()
  return (
    <>
      <div className="grid-form">
        <TextField label="Nombre" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <SelectField label="Motores" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value, name: RUNNER_SETUP[e.target.value]?.name ?? 'runner-codigo-1' })}>
          <option value="codigo">Código: Opengrep, Gitleaks, Trivy, Syft</option>
          <option value="dast">DAST: ZAP</option>
          <option value="serv">Servidores: naabu y Nuclei</option>
        </SelectField>
      </div>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      <div><Button variant="primary" disabled={form.busy} onClick={() => void form.run(async () => { const { data } = await api.post<{ data: { token: string; kind: string } }>(endpoint, v); setCreated(data.data); onCreated() })}>Registrar runner</Button></div>
      {created && (
        <Notice tone="info">
          <b>Copia el token ahora: no se volverá a mostrar.</b>
          <pre style={{ margin: '8px 0 0', whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', fontSize: 12.5 }}>{`# En el servidor del runner, archivo runner/.env
TFA_URL=${window.location.origin.replace(':5173', ':8000')}
${(RUNNER_SETUP[created.kind] ?? RUNNER_SETUP.codigo).env}=${created.token}

# Y luego
docker compose -f runner/docker-compose.yml ${(RUNNER_SETUP[created.kind] ?? RUNNER_SETUP.codigo).up}`}</pre>
        </Notice>
      )}
    </>
  )
}

/** Plataforma › Runners (superadministrador). */
export function RunnersPage() {
  const { data, reload, error, loading } = useApi<{ runners: Runner[] }>('/plataforma/runners')
  const [open, setOpen] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const revoke = async (r: Runner) => {
    if (!window.confirm(`¿Revocar ${r.name}? Su token deja de servir y lo que tenía tomado vuelve a la cola.`)) return
    try {
      setToast((await api.delete<{ message: string }>(`/plataforma/runners/${r.id}`)).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  return (
    <PlatformLayout title="Runners" intro="Los runners ejecutan los escáneres en contenedores aislados: no llegan a la base de datos y solo hablan con GestivaPro por la API. El de código se puede multiplicar; el de DAST va siempre con su propio ZAP." actions={<Button variant="accent" onClick={() => setOpen(!open)}>+ Nuevo runner</Button>}>
      {open && <Card title="Nuevo runner"><NewRunner endpoint="/plataforma/runners" onCreated={() => void reload()} /></Card>}
      <Card title="Runners">
        <Table columns={runnerColumns((r) => void revoke(r))} rows={data?.runners ?? []} rowKey={(r) => r.id} empty={data ? 'Todavía no hay runners. Sin runners, los escaneos quedan en cola (el CI igual puede enviar resultados).' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}

type Intel = { offline: boolean; enabled: Record<string, boolean>; epss: { last_at?: string; count?: number; error?: string | null }; kev: { last_at?: string; count?: number; error?: string | null }; counts: { epss: number; kev: number } }
type OrgIntegrations = { intel: Intel; runners: Runner[]; platform_runners: number; can: { runners: boolean; platform: boolean } }

const SOURCES: { key: string; name: string; out: string }[] = [
  { key: 'epss', name: 'EPSS · probabilidad de explotación (FIRST)', out: 'nada; se descarga un archivo diario' },
  { key: 'kev', name: 'CISA KEV · vulnerabilidades que ya se explotan', out: 'nada; se descarga el catálogo' },
  { key: 'osv', name: 'OSV · vulnerabilidades por paquete (lo usa el runner)', out: 'nombres y versiones de paquetes' },
  { key: 'trivy', name: 'Base de vulnerabilidades de Trivy (la usa el runner)', out: 'nada; se descarga la base' },
]
const OPTIONAL = [
  { name: 'Asistente con IA (proveedor a elección)', out: 'solo el fragmento del hallazgo, con la clave de la organización', state: 'Apagada', note: 'D-04 · S12' },
  // S14: la pasarela y la facturación son de la plataforma (cobran el plan); se conectan en «Cobros y facturación».
  { name: 'Pasarela de pago · Mercado Pago', out: 'datos del cobro del plan (nunca la tarjeta)', state: 'De la plataforma', note: 'Se conecta en Negocio y planes › Cobros y facturación' },
  { name: 'Facturación electrónica · Mifact (PSE)', out: 'datos del comprobante del plan', state: 'De la plataforma', note: 'Apagada de fábrica; se activa en Cobros y facturación' },
]

/** Configuración › Integraciones externas. */
export function IntegrationsConfigPage() {
  const { me } = useSession()
  const { data, reload, error, loading } = useApi<OrgIntegrations>('/org/integraciones')
  const [toast, setToast] = useState<string | null>(null)
  const [newRunner, setNewRunner] = useState(false)
  const [upload, setUpload] = useState<'epss' | 'kev' | null>(null)
  const platform = !!me?.user.is_platform_admin
  const intel = data?.intel

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await reload()
  }

  const state = (key: string) => {
    if (!intel) return null
    if (intel.offline) return <Chip tone="gris">Bloqueada (sin internet)</Chip>
    if (!intel.enabled[key]) return <Chip tone="gris">Apagada</Chip>
    const info = key === 'epss' ? intel.epss : key === 'kev' ? intel.kev : null
    if (info?.error) return <Chip tone="crit">Error</Chip>
    return <Chip tone="ok">Funcionando</Chip>
  }
  const last = (key: string) => {
    const info = key === 'epss' ? intel?.epss : key === 'kev' ? intel?.kev : null
    if (!info) return 'En cada escaneo del runner'
    return <>{info.last_at ? `${dateTime(info.last_at)} · ${info.count ?? 0} CVE` : 'Todavía no'}{info.error && <div className="muted" style={{ fontSize: 12 }}>{info.error}</div>}</>
  }

  return (
    <ConfigLayout title="Integraciones externas" intro="El análisis siempre corre en tus servidores; el código nunca se envía a terceros. Con el modo sin internet, además, no sale ninguna conexión: las bases se cargan a mano.">
      <Card title="Modo sin internet">
        <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap', fontSize: 14 }}>
          {intel ? (intel.offline ? <Chip tone="media">Activado</Chip> : <Chip tone="gris">Desactivado</Chip>) : '…'}
          {platform && intel && <Button small onClick={() => void act(() => api.put('/plataforma/integraciones', { offline: !intel.offline }))}>{intel.offline ? 'Desactivar' : 'Activar'}</Button>}
          {!platform && <span className="muted" style={{ fontSize: 13 }}>Lo cambia el superadministrador (vale para toda la instalación).</span>}
        </div>
        {platform && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <Button small onClick={() => setUpload('epss')}>Subir EPSS (CSV)</Button>
            <Button small onClick={() => setUpload('kev')}>Subir KEV (JSON)</Button>
            {!intel?.offline && <Button small onClick={() => void act(() => api.post('/plataforma/integraciones/sincronizar'))}>Descargar ahora</Button>}
          </div>
        )}
        <span className="muted" style={{ fontSize: 12.5 }}>Sube los archivos de EPSS y KEV descargados en otro equipo. La prioridad de los hallazgos se recalcula al cargarlos.</span>
      </Card>
      <Card title="Necesarias · gratuitas">
        <Table
          columns={[
            { key: 'n', title: 'Integración', render: (s) => <><b>{s.name}</b><div className="muted" style={{ fontSize: 12 }}>Sale del servidor: {s.out}</div></> },
            { key: 'e', title: 'Estado', render: (s) => state(s.key) },
            { key: 'u', title: 'Última actualización', render: (s) => last(s.key) },
            { key: 'x', title: '', render: (s) => platform && intel && <label className="check" style={{ margin: 0 }}><input type="checkbox" checked={intel.enabled[s.key]} onChange={(e) => void act(() => api.put('/plataforma/integraciones', { enabled: { [s.key]: e.target.checked } }))} /> Activa</label> },
          ] satisfies Column<(typeof SOURCES)[number]>[]}
          rows={SOURCES}
          rowKey={(s) => s.key}
        />
      </Card>
      <Card title="Opcionales · apagadas por defecto">
        <Table
          columns={[
            { key: 'n', title: 'Integración', render: (s) => <><b>{s.name}</b><div className="muted" style={{ fontSize: 12 }}>Sale del servidor: {s.out}</div></> },
            { key: 'e', title: 'Estado', render: (s) => <Chip tone="gris">{s.state}</Chip> },
            { key: 'p', title: 'Nota', render: (s) => <span className="muted">{s.note}</span> },
          ] satisfies Column<(typeof OPTIONAL)[number]>[]}
          rows={OPTIONAL}
          rowKey={(s) => s.name}
        />
      </Card>
      <Card title="Runners de la organización">
        <span className="muted" style={{ fontSize: 13.5 }}>Además de los {data?.platform_runners ?? 0} runners de la plataforma, puedes registrar runners propios (por ejemplo, en una instalación dedicada) que solo atienden a tu organización.</span>
        {data?.can.runners && <div><Button small onClick={() => setNewRunner(!newRunner)}>+ Runner propio</Button></div>}
        {newRunner && <NewRunner endpoint="/org/runners" onCreated={() => void reload()} />}
        <Table columns={runnerColumns((r) => { if (window.confirm(`¿Revocar ${r.name}?`)) void act(() => api.delete(`/org/runners/${r.id}`)) })} rows={data?.runners ?? []} rowKey={(r) => r.id} empty={data ? 'Sin runners propios.' : 'Cargando…'} state={{ loading, error, reload }} />
      </Card>
      {upload && <IntelUpload source={upload} onClose={() => setUpload(null)} onDone={(m) => { setUpload(null); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigLayout>
  )
}

function IntelUpload({ source, onClose, onDone }: { source: 'epss' | 'kev'; onClose: () => void; onDone: (m: string) => void }) {
  const [file, setFile] = useState<File | null>(null)
  const form = useSubmit()
  return (
    <Modal title={source === 'epss' ? 'Subir EPSS' : 'Subir catálogo KEV'} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !file} onClick={() => form.run(async () => { const body = new FormData(); if (file) body.append('file', file); onDone((await api.post<{ message: string }>(`/plataforma/integraciones/${source}/archivo`, body)).data.message) })}>Subir</Button></>}>
      <label className="fl">
        {source === 'epss' ? 'Archivo epss_scores-current.csv (o .csv.gz)' : 'Archivo known_exploited_vulnerabilities.json'}
        <input className="in" type="file" accept={source === 'epss' ? '.csv,.gz' : '.json'} onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </label>
      <Notice>{form.error ? form.error.message : null}</Notice>
    </Modal>
  )
}
