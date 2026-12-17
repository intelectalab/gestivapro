import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { NavLink } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Table, type ChipTone, type Column } from '../../components/ui'
import { shortDate } from '../../lib/projects'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { useAppearance } from '../../lib/useAppearance'
import { useSubmit } from '../../lib/useSubmit'

const TABS: { slug: string; label: string; sprint?: string; commercial?: boolean }[] = [
  { slug: 'general', label: 'General', sprint: 'S46' },
  { slug: 'organizaciones', label: 'Organizaciones' },
  { slug: 'usuarios', label: 'Usuarios' },
  { slug: 'actividad', label: 'Actividad' },
  { slug: 'incidentes', label: 'Incidentes' },
  { slug: 'auditoria', label: 'Auditoría global' },
  { slug: 'runners', label: 'Runners' },
  { slug: 'operacion', label: 'Operación', sprint: 'S51' },
  { slug: 'copias', label: 'Copias de seguridad' },
  { slug: 'negocio', label: 'Negocio y planes', sprint: 'S14', commercial: true },
  { slug: 'cobros', label: 'Cobros y facturación', sprint: 'S14', commercial: true },
  { slug: 'correo', label: 'Correo' },
]

const KIND: Record<string, string> = { interna: 'Interna', saas: 'SaaS', dedicada: 'Dedicada' }

export function PlatformLayout({ title, intro, actions, children }: { title: string; intro: string; actions?: ReactNode; children: ReactNode }) {
  // S46 (OPI-01): en uso interno no hay pestañas comerciales.
  const internal = useAppearance().platform_mode === 'interna'
  return (
    <AppShell
      crumb="Proyectos › Plataforma"
      title={title}
      // En Plataforma no se crean proyectos: sin acción propia, la barra no muestra «+ Nuevo proyecto».
      actions={actions ?? <></>}
      tabs={
      <nav className="tabs" aria-label="Secciones de la plataforma">
          {TABS.filter((t) => !(internal && t.commercial)).map((t) => (
            <NavLink key={t.slug} to={`/plataforma/${t.slug}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>
              {t.label}
            </NavLink>
          ))}
        </nav>
      }
    >
      {intro && <p className="muted" style={{ margin: 0, fontSize: 14 }}>{intro}</p>}
      {children}
    </AppShell>
  )
}

export function PendingPlatformTab({ slug }: { slug: string }) {
  const tab = TABS.find((t) => t.slug === slug)
  return (
    <PlatformLayout title={tab?.label ?? 'Plataforma'} intro="">
      <EmptyState title="Esta sección todavía no existe">
        <p className="muted">{tab ? `Llega en el sprint ${tab.sprint}.` : 'Revisa la dirección.'}</p>
      </EmptyState>
    </PlatformLayout>
  )
}

type Org = { id: string; name: string; slug: string; kind: string; status: string; users: number; plan: string | null; billing_state: string | null; billing_label: string | null; trial_ends_on: string | null; paid_until: string | null }

const BILLING_TONE: Record<string, ChipTone> = { prueba: 'baja', activa: 'ok', atrasada: 'crit', vencida: 'alta', cerrada: 'gris' }

/** Plan y situación del cobro (S14): «Profesional · Activo hasta 25/11». */
function planCell(o: Org) {
  if (!o.billing_state) return o.plan ?? 'Uso interno'
  const until = o.billing_state === 'prueba' ? o.trial_ends_on : o.billing_state === 'activa' ? o.paid_until : null
  return (
    <span style={{ display: 'inline-flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
      {o.plan}
      <Chip tone={BILLING_TONE[o.billing_state] ?? 'gris'}>{o.billing_label}{until ? ` hasta ${shortDate(until)}` : ''}</Chip>
    </span>
  )
}

/** Plataforma · Organizaciones: la interna, los clientes SaaS y las instalaciones dedicadas. */
export function OrganizationsPage() {
  const [orgs, setOrgs] = useState<Org[] | null>(null)
  const [open, setOpen] = useState(false)
  const [v, setV] = useState({ name: '', kind: 'saas', admin_email: '' })
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()

  const reload = useCallback(() => api.get<{ data: Org[] }>('/plataforma/organizaciones').then(({ data }) => setOrgs(data.data)), [])
  useEffect(() => void reload(), [reload])

  const setStatus = async (o: Org, status: string) => {
    try {
      setToast((await api.patch<{ message: string }>(`/plataforma/organizaciones/${o.id}`, { status })).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const cols: Column<Org>[] = [
    { key: 'name', title: 'Organización', render: (o) => <b>{o.name}</b> },
    { key: 'kind', title: 'Tipo', render: (o) => KIND[o.kind] ?? o.kind },
    { key: 'plan', title: 'Plan', render: planCell },
    { key: 'status', title: 'Estado', render: (o) => <Chip tone={o.status === 'activa' ? 'ok' : 'crit'}>{o.status === 'activa' ? 'Activa' : 'Suspendida'}</Chip> },
    { key: 'users', title: 'Usuarios', render: (o) => o.users },
    { key: 'act', title: '', render: (o) => o.kind !== 'interna' && <Button small onClick={() => void setStatus(o, o.status === 'activa' ? 'suspendida' : 'activa')}>{o.status === 'activa' ? 'Suspender' : 'Reactivar'}</Button> },
  ]

  return (
    <PlatformLayout title="Organizaciones" intro="Todas las organizaciones de la instalación: la interna, los clientes SaaS y las instalaciones dedicadas." actions={<Button variant="accent" onClick={() => setOpen(true)}>+ Nueva organización</Button>}>
      <Card title="Organizaciones">{orgs ? <Table columns={cols} rows={orgs} rowKey={(o) => o.id} /> : <p className="muted">Cargando…</p>}</Card>
      <Modal
        title="Nueva organización"
        open={open}
        onClose={() => setOpen(false)}
        footer={
          <>
            <Button onClick={() => setOpen(false)}>Cancelar</Button>
            <Button variant="primary" disabled={form.busy || !v.name || !v.admin_email} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string }>('/plataforma/organizaciones', v); setOpen(false); setV({ name: '', kind: 'saas', admin_email: '' }); setToast(data.message); await reload() })}>
              Crear e invitar
            </Button>
          </>
        }
      >
        <TextField label="Nombre" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <SelectField label="Tipo" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value })}>
          <option value="saas">SaaS</option>
          <option value="dedicada">Instalación dedicada</option>
          <option value="interna">Interna</option>
        </SelectField>
        <TextField label="Correo del administrador" type="email" value={v.admin_email} onChange={(e) => setV({ ...v, admin_email: e.target.value })} error={form.field('admin_email')} hint="Le llegará la invitación como Administrador." />
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}

type PUser = { id: number; name: string; email: string; is_platform_admin: boolean; status: string; locked: boolean; mfa: boolean; organizations: { name: string; role: string; status: string }[] }

/** Plataforma · Usuarios: todas las personas de todas las organizaciones. */
export function PlatformUsersPage() {
  const [users, setUsers] = useState<PUser[] | null>(null)
  const [q, setQ] = useState('')
  const [toast, setToast] = useState<string | null>(null)

  const reload = useCallback((query: string) => api.get<{ data: PUser[] }>('/plataforma/usuarios', { params: { q: query } }).then(({ data }) => setUsers(data.data)), [])
  useEffect(() => {
    const t = setTimeout(() => void reload(q), 250)
    return () => clearTimeout(t)
  }, [q, reload])

  const act = async (u: PUser, action: string) => {
    try {
      setToast((await api.patch<{ message: string }>(`/plataforma/usuarios/${u.id}`, { action })).data.message)
      await reload(q)
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const cols: Column<PUser>[] = [
    { key: 'name', title: 'Usuario', render: (u) => (<><b>{u.name}</b><div className="muted" style={{ fontSize: 12.5 }}>{u.email}</div></>) },
    { key: 'org', title: 'Organización', render: (u) => u.organizations.map((o) => o.name).join(', ') || '—' },
    { key: 'role', title: 'Rol', render: (u) => (u.is_platform_admin ? 'Superadministrador' : u.organizations.map((o) => o.role).join(', ') || '—') },
    { key: 'status', title: 'Estado', render: (u) => (u.locked ? <Chip tone="alta">Bloqueado</Chip> : <Chip tone={u.status === 'activo' ? 'ok' : 'crit'}>{u.status === 'activo' ? 'Activo' : 'Suspendido'}</Chip>) },
    { key: 'mfa', title: '2FA', render: (u) => <Chip tone={u.mfa ? 'ok' : 'gris'}>{u.mfa ? 'Sí' : 'No'}</Chip> },
    {
      key: 'act',
      title: '',
      render: (u) => (
        <div style={{ display: 'flex', gap: 6 }}>
          {u.locked && <Button small onClick={() => void act(u, 'unlock')}>Desbloquear</Button>}
          {!u.is_platform_admin && <Button small onClick={() => void act(u, u.status === 'activo' ? 'suspend' : 'activate')}>{u.status === 'activo' ? 'Suspender' : 'Reactivar'}</Button>}
        </div>
      ),
    },
  ]

  return (
    <PlatformLayout title="Usuarios de la plataforma" intro="Todas las personas de todas las organizaciones. Los superadministradores no se listan: sus datos no se muestran.">
      <Card title="Usuarios">
        <input className="in" placeholder="Buscar por nombre o correo…" aria-label="Buscar" value={q} onChange={(e) => setQ(e.target.value)} />
        {users ? <Table columns={cols} rows={users} rowKey={(u) => u.id} /> : <p className="muted">Cargando…</p>}
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
