import { useMemo, useState, type FormEvent } from 'react'
import { Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { toCsv } from '../../lib/csv'
import { dateTime, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { PlatformLayout } from './PlatformPages'

/**
 * Plataforma (S9, solo superadministrador): actividad por organización, incidentes con IP bloqueadas
 * y bitácora global. Los datos se leen con el usuario de base de solo lectura.
 */

const KIND: Record<string, string> = { interna: 'Interna', saas: 'SaaS', dedicada: 'Dedicada' }
const STATUS: Record<string, string> = { activa: 'Activa', suspendida: 'Suspendida' }

function size(bytes: number): string {
  if (!bytes) return '0 KB'
  if (bytes >= 1073741824) return `${(bytes / 1073741824).toFixed(1).replace('.', ',')} GB`
  if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB`
  return `${Math.max(1, Math.round(bytes / 1024))} KB`
}

function saveCsv(rows: (string | number | null)[][], name: string) {
  const blob = new Blob([toCsv(rows)], { type: 'text/csv;charset=utf-8' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = name
  a.click()
  URL.revokeObjectURL(a.href)
}

// ---------- Actividad ----------

type ActivityRow = { id: string; name: string; kind: string; status: string; members: number; active_users: number; issues_created: number; scans: number; storage_bytes: number; last_login: string | null }

export function ActivityPage() {
  const { data, error } = useApi<{ rows: ActivityRow[]; since: string; read_only: boolean }>('/plataforma/actividad')
  const cols: Column<ActivityRow>[] = [
    { key: 'name', title: 'Organización', render: (r) => <b>{r.name}</b> },
    { key: 'kind', title: 'Tipo', render: (r) => KIND[r.kind] ?? r.kind },
    { key: 'status', title: 'Estado', render: (r) => <Chip tone={r.status === 'activa' ? 'ok' : 'gris'}>{STATUS[r.status] ?? r.status}</Chip> },
    { key: 'users', title: 'Usuarios activos', render: (r) => `${r.active_users} de ${r.members}` },
    { key: 'issues', title: 'Incidencias creadas', render: (r) => r.issues_created },
    { key: 'scans', title: 'Escaneos', render: (r) => r.scans },
    { key: 'storage', title: 'Espacio usado', render: (r) => size(r.storage_bytes) },
    { key: 'last', title: 'Último ingreso', render: (r) => when(r.last_login) },
  ]
  const exportCsv = () => data && saveCsv([
    ['Organización', 'Tipo', 'Estado', 'Usuarios activos', 'Usuarios', 'Incidencias creadas', 'Escaneos', 'Espacio (bytes)', 'Último ingreso'],
    ...data.rows.map((r) => [r.name, KIND[r.kind] ?? r.kind, STATUS[r.status] ?? r.status, r.active_users, r.members, r.issues_created, r.scans, r.storage_bytes, r.last_login ? dateTime(r.last_login) : '']),
  ], 'actividad-organizaciones.csv')

  return (
    <PlatformLayout title="Actividad" intro="Uso por organización." actions={<Button onClick={exportCsv} disabled={!data}>Exportar CSV</Button>}>
      {error && <Notice>{error}</Notice>}
      <Card title="Últimos 30 días">
        <Table columns={cols} rows={data?.rows ?? []} rowKey={(r) => r.id} empty={data ? 'No hay organizaciones.' : 'Cargando…'} />
        <p className="muted" style={{ fontSize: 13, margin: '12px 0 0' }}>
          Solo números: el contenido de los proyectos de cada organización no se ve aquí.
          {data?.read_only && ' Lectura con usuario de base de solo lectura.'}
        </p>
      </Card>
    </PlatformLayout>
  )
}

// ---------- Incidentes ----------

type Incident = { id: number; kind: string; kind_name: string; severity: 'info' | 'alerta' | 'grave'; ip: string | null; organization: string | null; detail: string; count: number; first_at: string; last_at: string }
type Block = { id: number; cidr: string; reason: string; until: string | null; by: string | null; at: string }
type IncidentsData = { rows: Incident[]; blocks: Block[]; kinds: { key: string; name: string }[]; your_ip: string }

const SEVERITY: Record<Incident['severity'], { label: string; tone: ChipTone }> = {
  grave: { label: 'Grave', tone: 'crit' },
  alerta: { label: 'Alerta', tone: 'media' },
  info: { label: 'Info', tone: 'gris' },
}

export function IncidentsPage() {
  const [kind, setKind] = useState('')
  const [severity, setSeverity] = useState('')
  const url = useMemo(() => {
    const q = new URLSearchParams()
    if (kind) q.set('kind', kind)
    if (severity) q.set('severity', severity)
    const s = q.toString()
    return `/plataforma/incidentes${s ? `?${s}` : ''}`
  }, [kind, severity])
  const { data, error, reload } = useApi<IncidentsData>(url)
  const [v, setV] = useState({ cidr: '', duration: '24h', reason: '' })
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()

  const block = (e: FormEvent) => {
    e.preventDefault()
    void form.run(async () => {
      const { data: res } = await api.post<{ message: string }>('/plataforma/ip-bloqueadas', v)
      setToast(res.message)
      setV({ cidr: '', duration: '24h', reason: '' })
      await reload()
    })
  }
  const unblock = async (b: Block) => {
    if (!window.confirm(`¿Desbloquear ${b.cidr}?`)) return
    try {
      setToast((await api.delete<{ message: string }>(`/plataforma/ip-bloqueadas/${b.id}`)).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const cols: Column<Incident>[] = [
    { key: 'at', title: 'Fecha', render: (r) => when(r.last_at) },
    { key: 'kind', title: 'Tipo', render: (r) => r.kind_name },
    { key: 'sev', title: 'Gravedad', render: (r) => <Chip tone={SEVERITY[r.severity]?.tone ?? 'gris'}>{SEVERITY[r.severity]?.label ?? r.severity}</Chip> },
    { key: 'ip', title: 'IP', render: (r) => r.ip ?? '—' },
    { key: 'org', title: 'Organización', render: (r) => r.organization ?? '—' },
    { key: 'detail', title: 'Detalle', render: (r) => r.detail },
    { key: 'count', title: 'Veces', render: (r) => r.count },
  ]
  const blockCols: Column<Block>[] = [
    { key: 'cidr', title: 'IP o rango', render: (b) => <code>{b.cidr}</code> },
    { key: 'reason', title: 'Motivo', render: (b) => b.reason },
    { key: 'until', title: 'Hasta', render: (b) => (b.until ? dateTime(b.until) : 'Hasta desbloquear') },
    { key: 'by', title: 'Quién', render: (b) => b.by ?? '—' },
    { key: 'act', title: '', render: (b) => <Button onClick={() => void unblock(b)}>Desbloquear</Button> },
  ]

  return (
    <PlatformLayout title="Incidentes" intro="Ingresos bloqueados, errores y eventos de seguridad de la instalación.">
      {error && <Notice>{error}</Notice>}
      <Card title="Incidentes">
        <div className="form-grid" style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', marginBottom: 12 }}>
          <SelectField label="Tipo" value={kind} onChange={(e) => setKind(e.target.value)}>
            <option value="">Todos</option>
            {data?.kinds.map((k) => <option key={k.key} value={k.key}>{k.name}</option>)}
          </SelectField>
          <SelectField label="Gravedad" value={severity} onChange={(e) => setSeverity(e.target.value)}>
            <option value="">Todas</option>
            <option value="grave">Grave</option>
            <option value="alerta">Alerta</option>
            <option value="info">Info</option>
          </SelectField>
        </div>
        <Table columns={cols} rows={data?.rows ?? []} rowKey={(r) => r.id} empty={data ? 'Sin incidentes con estos filtros.' : 'Cargando…'} />
      </Card>
      <Card title="IP bloqueadas">
        <Table columns={blockCols} rows={data?.blocks ?? []} rowKey={(b) => b.id} empty="No hay IP bloqueadas a mano." />
      </Card>
      <Card title="Bloquear IP o rango">
        <form onSubmit={block} style={{ display: 'grid', gap: 12 }}>
          {form.error && <Notice>{form.error.message}</Notice>}
          <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))' }}>
            <TextField label="IP o rango" placeholder="190.12.3.4 o 190.12.3.0/24" value={v.cidr} onChange={(e) => setV({ ...v, cidr: e.target.value })} error={form.field('cidr')} hint={data ? `Tu IP: ${data.your_ip}` : undefined} required />
            <SelectField label="Duración" value={v.duration} onChange={(e) => setV({ ...v, duration: e.target.value })}>
              <option value="24h">24 horas</option>
              <option value="7d">7 días</option>
              <option value="indefinido">Hasta desbloquear</option>
            </SelectField>
          </div>
          <TextField label="Motivo" value={v.reason} onChange={(e) => setV({ ...v, reason: e.target.value })} error={form.field('reason')} required />
          <div><Button variant="primary" type="submit" disabled={form.busy}>Bloquear</Button></div>
        </form>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}

// ---------- Auditoría global ----------

type AuditRow = { id: number; at: string; organization: string; user: string; action: string; summary: string; before: unknown; after: unknown; ip: string | null }
type AuditData = { total: number; rows: AuditRow[]; orgs: { id: string; name: string }[] }

export function GlobalAuditPage() {
  const [f, setF] = useState({ org_id: '', user: '', action: '', from: '', to: '' })
  const [applied, setApplied] = useState(f)
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<number | null>(null)
  const query = useMemo(() => {
    const q = new URLSearchParams()
    Object.entries(applied).forEach(([k, val]) => val && q.set(k, val))
    return q
  }, [applied])
  const { data, error } = useApi<AuditData>(`/plataforma/bitacora?${query.toString()}&page=${page}`)
  const [busy, setBusy] = useState(false)
  const [csvError, setCsvError] = useState<string | null>(null)
  const [chain, setChain] = useState<{ ok: boolean; message: string } | null>(null)

  const verifyChains = async () => {
    setBusy(true)
    try {
      setChain({ ok: true, message: (await api.post<{ message: string }>('/plataforma/bitacora/verificar')).data.message })
    } catch (e) {
      setChain({ ok: false, message: readError(e).message })
    } finally {
      setBusy(false)
    }
  }

  const download = async () => {
    setBusy(true)
    setCsvError(null)
    try {
      const res = await api.get<Blob>(`/plataforma/bitacora?${query.toString()}&csv=1`, { responseType: 'blob' })
      const a = document.createElement('a')
      a.href = URL.createObjectURL(res.data)
      a.download = 'bitacora-global.csv'
      a.click()
      URL.revokeObjectURL(a.href)
    } catch (e) {
      setCsvError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  const pages = data ? Math.max(1, Math.ceil(data.total / 50)) : 1
  const cols: Column<AuditRow>[] = [
    { key: 'at', title: 'Fecha', render: (r) => when(r.at) },
    { key: 'org', title: 'Organización', render: (r) => r.organization },
    { key: 'user', title: 'Usuario', render: (r) => r.user },
    {
      key: 'action',
      title: 'Acción',
      render: (r) => (
        <div>
          <div>{r.summary}</div>
          {(r.before != null || r.after != null) && (
            <button type="button" className="link-btn" onClick={() => setOpen(open === r.id ? null : r.id)} aria-expanded={open === r.id} style={{ background: 'none', border: 0, padding: 0, color: 'var(--link, var(--primary))', cursor: 'pointer', fontSize: 13 }}>
              {open === r.id ? 'Ocultar detalle' : 'Ver antes y después'}
            </button>
          )}
          {open === r.id && (
            <div style={{ display: 'grid', gap: 8, gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', marginTop: 6 }}>
              <div><div className="muted" style={{ fontSize: 12 }}>Antes</div><pre className="code-block" style={{ whiteSpace: 'pre-wrap', wordBreak: 'break-word', fontSize: 12, margin: 0 }}>{r.before == null ? '—' : JSON.stringify(r.before, null, 2)}</pre></div>
              <div><div className="muted" style={{ fontSize: 12 }}>Después</div><pre className="code-block" style={{ whiteSpace: 'pre-wrap', wordBreak: 'break-word', fontSize: 12, margin: 0 }}>{r.after == null ? '—' : JSON.stringify(r.after, null, 2)}</pre></div>
            </div>
          )}
        </div>
      ),
    },
  ]

  return (
    <PlatformLayout title="Auditoría global" intro="Bitácora de todas las organizaciones (solo superadministrador)." actions={<><Button onClick={() => void verifyChains()} disabled={busy}>Verificar integridad</Button><Button onClick={() => void download()} disabled={busy}>Descargar CSV</Button></>}>
      {error && <Notice>{error}</Notice>}
      {chain && <Notice tone={chain.ok ? 'ok' : 'error'}>{chain.message}</Notice>}
      {csvError && <Notice>{csvError}</Notice>}
      <Card title="Bitácora global">
        <form
          onSubmit={(e) => {
            e.preventDefault()
            setPage(1)
            setApplied(f)
          }}
          style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', alignItems: 'end', marginBottom: 12 }}
        >
          <SelectField label="Organización" value={f.org_id} onChange={(e) => setF({ ...f, org_id: e.target.value })}>
            <option value="">Todas</option>
            {data?.orgs.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
          </SelectField>
          <TextField label="Persona" value={f.user} onChange={(e) => setF({ ...f, user: e.target.value })} />
          <TextField label="Acción o texto" value={f.action} onChange={(e) => setF({ ...f, action: e.target.value })} />
          <TextField label="Desde" type="date" value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} />
          <TextField label="Hasta" type="date" value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} />
          <div><Button type="submit" variant="primary">Filtrar</Button></div>
        </form>
        <Table columns={cols} rows={data?.rows ?? []} rowKey={(r) => r.id} empty={data ? 'Sin registros con estos filtros.' : 'Cargando…'} />
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', marginTop: 12 }}>
          <span className="muted" style={{ fontSize: 13 }}>{data ? `${data.total} registros · página ${page} de ${pages}` : ''}</span>
          <span style={{ display: 'flex', gap: 8 }}>
            <Button onClick={() => setPage(page - 1)} disabled={page <= 1}>Anterior</Button>
            <Button onClick={() => setPage(page + 1)} disabled={page >= pages}>Siguiente</Button>
          </span>
        </div>
        <p className="muted" style={{ fontSize: 13, margin: '12px 0 0' }}>Cada consulta a esta bitácora queda registrada.</p>
      </Card>
    </PlatformLayout>
  )
}
