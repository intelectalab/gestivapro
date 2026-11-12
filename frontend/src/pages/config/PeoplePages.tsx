import { useCallback, useEffect, useState } from 'react'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from './ConfigLayout'

type Member = { id: number; name: string; email: string; role: { id: number; key: string; name: string }; status: string; mfa: boolean; locked: boolean; last_login_at: string | null }
type Invitation = { id: number; email: string; role: string; status: string; expires_at: string }
type Role = { id: number; key: string; scope: 'org' | 'project'; name: string; description: string | null; is_system: boolean; locked: boolean; permissions: string[] }
type Perm = { key: string; name: string; description: string }

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '—')

function useRoles() {
  const [data, setData] = useState<{ roles: Role[]; catalog: Record<'org' | 'project', Perm[]> } | null>(null)
  const reload = useCallback(() => api.get<{ data: { roles: Role[]; catalog: Record<'org' | 'project', Perm[]> } }>('/org/roles').then(({ data }) => setData(data.data)), [])
  useEffect(() => void reload(), [reload])
  return { data, reload }
}

/** Configuración · Usuarios: personas, invitaciones, rol y suspensión. */
export function UsersPage() {
  const { me } = useSession()
  const [data, setData] = useState<{ members: Member[]; invitations: Invitation[] } | null>(null)
  const { data: roles } = useRoles()
  const [inviteOpen, setInviteOpen] = useState(false)
  const [email, setEmail] = useState('')
  const [roleId, setRoleId] = useState('')
  const [toast, setToast] = useState<string | null>(null)
  const invite = useSubmit()

  const reload = useCallback(() => api.get<{ data: { members: Member[]; invitations: Invitation[] } }>('/org/usuarios').then(({ data }) => setData(data.data)), [])
  useEffect(() => void reload(), [reload])

  const orgRoles = roles?.roles.filter((r) => r.scope === 'org') ?? []
  // Rol elegido; mientras no se elija otro, «Usuario» (aunque los roles lleguen después de abrir la ventana).
  const selectedRole = roleId || String(orgRoles.find((r) => r.key === 'usuario')?.id ?? '')

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const memberCols: Column<Member>[] = [
    { key: 'name', title: 'Usuario', render: (m) => (<><b>{m.name}</b><div className="muted" style={{ fontSize: 12.5 }}>{m.email}</div></>) },
    {
      key: 'role',
      title: 'Rol',
      render: (m) =>
        m.email === me?.user.email ? (
          m.role.name
        ) : (
          <select className="in" style={{ padding: '5px 8px' }} aria-label={`Rol de ${m.name}`} value={m.role.id} onChange={(e) => void act(() => api.patch(`/org/usuarios/${m.id}`, { role_id: Number(e.target.value) }))}>
            {orgRoles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </select>
        ),
    },
    { key: 'mfa', title: 'Segundo factor', render: (m) => <Chip tone={m.mfa ? 'ok' : 'gris'}>{m.mfa ? 'Activo' : 'No'}</Chip> },
    { key: 'status', title: 'Estado', render: (m) => (m.locked ? <Chip tone="alta">Bloqueado por intentos</Chip> : <Chip tone={m.status === 'activa' ? 'ok' : 'crit'}>{m.status === 'activa' ? 'Activo' : 'Desactivado'}</Chip>) },
    { key: 'last', title: 'Último ingreso', render: (m) => date(m.last_login_at) },
    {
      key: 'actions',
      title: '',
      render: (m) =>
        m.email !== me?.user.email && (
          <Button small onClick={() => void act(() => api.patch(`/org/usuarios/${m.id}`, { status: m.status === 'activa' ? 'suspendida' : 'activa' }))}>
            {m.status === 'activa' ? 'Desactivar' : 'Reactivar'}
          </Button>
        ),
    },
  ]

  const inviteCols: Column<Invitation>[] = [
    { key: 'email', title: 'Correo', render: (i) => i.email },
    { key: 'role', title: 'Rol', render: (i) => i.role },
    { key: 'status', title: 'Estado', render: (i) => <Chip tone={i.status === 'pendiente' ? 'media' : 'gris'}>{i.status}</Chip> },
    { key: 'expires', title: 'Vence', render: (i) => date(i.expires_at) },
    {
      key: 'actions',
      title: '',
      render: (i) => (
        <div style={{ display: 'flex', gap: 6 }}>
          {i.status !== 'anulada' && <Button small onClick={() => void act(() => api.post(`/org/invitaciones/${i.id}/reenviar`))}>Reenviar</Button>}
          {i.status === 'pendiente' && <Button small onClick={() => void act(() => api.delete(`/org/invitaciones/${i.id}`))}>Anular</Button>}
        </div>
      ),
    },
  ]

  return (
    <ConfigLayout
      title="Usuarios y roles"
      intro="Usuarios, invitaciones y su rol en la organización. El rol dentro de cada proyecto se asigna en el proyecto."
      actions={
        <Button variant="accent" onClick={() => { setInviteOpen(true); setRoleId('') }}>
          + Invitar usuario
        </Button>
      }
    >
      <Card title="Usuarios">{data ? <Table columns={memberCols} rows={data.members} rowKey={(m) => m.id} /> : <p className="muted">Cargando…</p>}</Card>
      {data && data.invitations.length > 0 && <Card title="Invitaciones">{<Table columns={inviteCols} rows={data.invitations} rowKey={(i) => i.id} />}</Card>}

      <Modal
        title="Invitar usuario"
        open={inviteOpen}
        onClose={() => setInviteOpen(false)}
        footer={
          <>
            <Button onClick={() => setInviteOpen(false)}>Cancelar</Button>
            <Button
              variant="primary"
              disabled={invite.busy || !email || !selectedRole}
              onClick={() =>
                invite.run(async () => {
                  const { data } = await api.post<{ message: string }>('/org/usuarios/invitar', { email, role_id: Number(selectedRole) })
                  setInviteOpen(false)
                  setEmail('')
                  setToast(data.message)
                  await reload()
                })
              }
            >
              Enviar invitación
            </Button>
          </>
        }
      >
        <TextField label="Correo" type="email" value={email} onChange={(e) => setEmail(e.target.value)} error={invite.field('email')} />
        <SelectField label="Rol en la organización" value={selectedRole} onChange={(e) => setRoleId(e.target.value)} error={invite.field('role_id')}>
          {orgRoles.map((r) => <option key={r.id} value={r.id}>{r.name} — {r.description}</option>)}
        </SelectField>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>Le llegará un enlace que vale 72 horas y sirve una sola vez.</p>
        <Notice>{invite.error && !Object.keys(invite.error.fields).length ? invite.error.message : null}</Notice>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigLayout>
  )
}

/** Configuración · Roles y permisos: roles de proyecto y de organización con su matriz editable. */
export function RolesPage() {
  const { can } = useSession()
  const { data, reload } = useRoles()
  const [toast, setToast] = useState<string | null>(null)
  const [newOpen, setNewOpen] = useState<null | 'org' | 'project'>(null)
  const [name, setName] = useState('')
  const create = useSubmit()
  const editable = can('roles_manage')
  const [search, setSearch] = useState('')
  const [cmp, setCmp] = useState<{ a: string; b: string }>({ a: '', b: '' })
  const match = (p: { name: string; description: string; key: string }) => { const s = search.trim().toLowerCase(); return !s || `${p.name} ${p.description} ${p.key}`.toLowerCase().includes(s) }

  const toggle = async (role: Role, perm: string) => {
    const permissions = role.permissions.includes(perm) ? role.permissions.filter((p) => p !== perm) : [...role.permissions, perm]
    try {
      setToast((await api.put<{ message: string }>(`/org/roles/${role.id}`, { permissions })).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const matrix = (scope: 'org' | 'project') => {
    if (!data) return null
    const roles = data.roles.filter((r) => r.scope === scope)
    return (
      <div className="t-wrap">
        <table className="t matrix">
          <thead>
            <tr>
              <th scope="col">Permiso</th>
              {roles.map((r) => (
                <th key={r.id} scope="col" title={r.description ?? ''}>
                  {r.name}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {data.catalog[scope].filter(match).map((p) => (
              <tr key={p.key}>
                <td title={p.description}>
                  {p.name}
                  <div className="muted" style={{ fontSize: 12 }}>{p.description}</div>
                </td>
                {roles.map((r) => (
                  <td key={r.id}>
                    <input
                      type="checkbox"
                      aria-label={`${p.name} para ${r.name}`}
                      checked={r.permissions.includes(p.key)}
                      disabled={!editable || r.locked}
                      onChange={() => void toggle(r, p.key)}
                    />
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    )
  }

  return (
    <ConfigLayout title="Roles y permisos" intro="Roles de proyecto y de la organización, con sus permisos. El servidor revisa estos permisos en cada acción.">
      <Card title="Buscar y comparar">
        <input className="in" type="search" placeholder="Buscar un permiso (por ejemplo «seguridad» o «aprobar»)…" aria-label="Buscar permiso" value={search} onChange={(e) => setSearch(e.target.value)} />
        {data && <RoleCompare roles={data.roles} catalog={data.catalog} value={cmp} onChange={setCmp} />}
      </Card>
      <Card title="Roles de proyecto">
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>Se asignan a cada persona dentro de cada proyecto (desde S2).</p>
        {matrix('project') ?? <p className="muted">Cargando…</p>}
        {editable && <div><Button onClick={() => setNewOpen('project')}>Nuevo rol</Button></div>}
      </Card>
      <Card title="Roles de la organización">
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>
          El superadministrador administra toda la instalación y la Plataforma. El Administrador siempre tiene todos los permisos de su organización.
        </p>
        {matrix('org')}
        {editable && <div><Button onClick={() => setNewOpen('org')}>Nuevo rol</Button></div>}
      </Card>
      <Modal
        title={newOpen === 'org' ? 'Nuevo rol de la organización' : 'Nuevo rol de proyecto'}
        open={newOpen !== null}
        onClose={() => setNewOpen(null)}
        footer={
          <>
            <Button onClick={() => setNewOpen(null)}>Cancelar</Button>
            <Button variant="primary" disabled={create.busy || name.trim().length < 2} onClick={() => create.run(async () => { await api.post('/org/roles', { scope: newOpen, name, permissions: [] }); setNewOpen(null); setName(''); setToast('Rol creado. Marca sus permisos en la tabla.'); await reload() })}>
              Crear rol
            </Button>
          </>
        }
      >
        <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} error={create.field('name')} />
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigLayout>
  )
}

/** S33b (UX-03): compara dos roles del mismo alcance y muestra solo lo que cambia. */
function RoleCompare({ roles, catalog, value, onChange }: { roles: Role[]; catalog: Record<'org' | 'project', { key: string; name: string; description: string }[]>; value: { a: string; b: string }; onChange: (v: { a: string; b: string }) => void }) {
  const a = roles.find((r) => String(r.id) === value.a)
  const b = roles.find((r) => String(r.id) === value.b)
  const sameScope = a && b && a.scope === b.scope
  const list = sameScope ? catalog[a.scope as 'org' | 'project'] : []
  const onlyA = list.filter((p) => a!.permissions.includes(p.key) && !b!.permissions.includes(p.key))
  const onlyB = list.filter((p) => b!.permissions.includes(p.key) && !a!.permissions.includes(p.key))
  const both = list.filter((p) => a!.permissions.includes(p.key) && b!.permissions.includes(p.key))
  const options = (exclude?: string) => roles.filter((r) => String(r.id) !== exclude).map((r) => <option key={r.id} value={r.id}>{r.name} ({r.scope === 'org' ? 'organización' : 'proyecto'})</option>)
  return (
    <div style={{ display: 'grid', gap: 10 }}>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
        <b style={{ fontSize: 14 }}>Comparar</b>
        <select className="in" style={{ width: 'auto' }} aria-label="Primer rol" value={value.a} onChange={(e) => onChange({ ...value, a: e.target.value })}><option value="">Elige un rol…</option>{options(value.b)}</select>
        <span className="muted">con</span>
        <select className="in" style={{ width: 'auto' }} aria-label="Segundo rol" value={value.b} onChange={(e) => onChange({ ...value, b: e.target.value })}><option value="">Elige otro rol…</option>{options(value.a)}</select>
      </div>
      {a && b && !sameScope && <p className="muted" style={{ margin: 0 }}>Solo se comparan roles del mismo tipo (los dos de proyecto o los dos de la organización).</p>}
      {sameScope && (
        <div className="role-compare">
          <div><b>Solo {a!.name} ({onlyA.length})</b><ul>{onlyA.map((p) => <li key={p.key}>{p.name}</li>)}</ul>{!onlyA.length && <span className="muted">Nada.</span>}</div>
          <div><b>Solo {b!.name} ({onlyB.length})</b><ul>{onlyB.map((p) => <li key={p.key}>{p.name}</li>)}</ul>{!onlyB.length && <span className="muted">Nada.</span>}</div>
          <div><b>Los dos ({both.length})</b><ul>{both.map((p) => <li key={p.key}>{p.name}</li>)}</ul></div>
        </div>
      )}
    </div>
  )
}

type LogRow = { id: number; at: string; user: string; action: string; summary: string; before: Record<string, unknown> | null; after: Record<string, unknown> | null; ip: string | null }
type LogFilters = { q: string; usuario: string; modulo: string; desde: string; hasta: string }

const show = (v: Record<string, unknown> | null) =>
  v ? Object.entries(v).map(([k, x]) => `${k}: ${typeof x === 'object' ? JSON.stringify(x) : String(x)}`).join(' · ') : '—'

/** Configuración · Auditoría: bitácora de acciones de la organización. */
export function AuditLogPage() {
  const [rows, setRows] = useState<LogRow[] | null>(null)
  const [meta, setMeta] = useState({ page: 1, pages: 1, total: 0 })
  const [f, setF] = useState<LogFilters>({ q: '', usuario: '', modulo: '', desde: '', hasta: '' })
  const [options, setOptions] = useState<{ modules: Record<string, string>; users: { id: number; name: string }[] }>({ modules: {}, users: [] })
  const [loadError, setLoadError] = useState<string | null>(null)
  const [check, setCheck] = useState<{ ok: boolean; message: string } | null>(null)
  const [checking, setChecking] = useState(false)

  const verify = async () => {
    setChecking(true)
    try {
      setCheck({ ok: true, message: (await api.post<{ message: string }>('/org/bitacora/verificar')).data.message })
    } catch (e) {
      setCheck({ ok: false, message: readError(e).message })
    } finally {
      setChecking(false)
    }
  }

  const params = (filters: LogFilters) => Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== ''))
  const load = useCallback((page: number, filters: LogFilters) =>
    api.get<{ data: LogRow[]; meta: typeof meta; filters: typeof options }>('/org/bitacora', { params: { page, ...params(filters) } })
      .then(({ data }) => { setRows(data.data); setMeta(data.meta); setOptions(data.filters); setLoadError(null) })
      .catch((e) => setLoadError(readError(e).message)), [])

  useEffect(() => {
    const t = setTimeout(() => void load(1, f), 250)
    return () => clearTimeout(t)
  }, [f, load])

  const exportCsv = async () => {
    try {
      const res = await api.get<Blob>('/org/bitacora/exportar', { params: params(f), responseType: 'blob' })
      const a = document.createElement('a')
      a.href = URL.createObjectURL(res.data)
      a.download = 'bitacora.csv'
      a.click()
      URL.revokeObjectURL(a.href)
    } catch (e) {
      setLoadError(readError(e).message)
    }
  }

  const cols: Column<LogRow>[] = [
    { key: 'at', title: 'Fecha', render: (r) => date(r.at) },
    { key: 'user', title: 'Usuario', render: (r) => r.user },
    { key: 'summary', title: 'Acción', render: (r) => r.summary },
    { key: 'before', title: 'Antes', render: (r) => <small>{show(r.before)}</small> },
    { key: 'after', title: 'Después', render: (r) => <small>{show(r.after)}</small> },
  ]

  return (
    <ConfigLayout title="Auditoría" intro="Bitácora de acciones de la organización: quién, qué, cuándo, valor anterior y nuevo. No se puede modificar ni borrar.">
      <Card title="Integridad">
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Cada registro guarda la huella del anterior: si alguien cambiara o borrara uno por fuera del sistema, la cadena se rompe en ese punto. Se revisa sola cada día.</p>
        <div><Button small disabled={checking} onClick={() => void verify()}>{checking ? 'Verificando…' : 'Verificar ahora'}</Button></div>
        {check && <Notice tone={check.ok ? 'ok' : 'error'}>{check.message}</Notice>}
      </Card>
      <Card title="Bitácora">
        <div className="log-filters">
          <input className="in" placeholder="Buscar en la acción…" aria-label="Buscar" value={f.q} onChange={(e) => setF({ ...f, q: e.target.value })} />
          <select className="in" aria-label="Usuario" value={f.usuario} onChange={(e) => setF({ ...f, usuario: e.target.value })}>
            <option value="">Todas las personas</option>
            {options.users.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select>
          <select className="in" aria-label="Módulo" value={f.modulo} onChange={(e) => setF({ ...f, modulo: e.target.value })}>
            <option value="">Todos los módulos</option>
            {Object.entries(options.modules).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
          <label className="log-date">Desde <input className="in" type="date" value={f.desde} onChange={(e) => setF({ ...f, desde: e.target.value })} /></label>
          <label className="log-date">Hasta <input className="in" type="date" value={f.hasta} onChange={(e) => setF({ ...f, hasta: e.target.value })} /></label>
          <Button small onClick={() => void exportCsv()}>Exportar CSV</Button>
        </div>
        <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>La exportación incluye la huella de cada registro y la del anterior, para que un auditor externo compruebe la cadena.</p>
        <Table columns={cols} rows={rows ?? []} rowKey={(r) => r.id} empty="No hay acciones con estos filtros." state={{ loading: !rows && !loadError, error: loadError, reload: () => load(1, f) }} />
        {meta.pages > 1 && (
          <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
            <Button small disabled={meta.page <= 1} onClick={() => void load(meta.page - 1, f)}>Anterior</Button>
            <span className="muted" style={{ fontSize: 13 }}>Página {meta.page} de {meta.pages} · {meta.total} acciones</span>
            <Button small disabled={meta.page >= meta.pages} onClick={() => void load(meta.page + 1, f)}>Siguiente</Button>
          </div>
        )}
      </Card>
    </ConfigLayout>
  )
}
