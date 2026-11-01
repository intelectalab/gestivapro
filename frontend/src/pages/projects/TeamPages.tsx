import { useCallback, useEffect, useState } from 'react'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject } from '../../lib/projects'
import { useSubmit } from '../../lib/useSubmit'
import { TeamInviteCard } from '../collab/CollabPages'
import { ProjectShell } from './ProjectRoute'
import type { Member } from './projectHooks'

type Role = { id: number; key: string; name: string }

/** Proyecto · Equipo: integrantes y su rol en el proyecto. */
export function TeamPage() {
  const { project, can } = useProject()
  const [data, setData] = useState<{ members: Member[]; roles: Role[] } | null>(null)
  const [open, setOpen] = useState(false)
  const [v, setV] = useState({ email: '', role_id: '' })
  const [people, setPeople] = useState<{ id: number; name: string; email: string }[]>([])
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()
  const manage = can('manage')

  const reload = useCallback(() => api.get<{ data: { members: Member[]; roles: Role[] } }>(`/proyectos/${project.key}/equipo`).then(({ data }) => setData(data.data)), [project.key])
  useEffect(() => void reload(), [reload])

  useEffect(() => {
    if (!open || !manage) return
    const t = setTimeout(() => {
      api.get<{ data: { id: number; name: string; email: string }[] }>(`/proyectos/${project.key}/personas`, { params: { q: v.email } }).then(({ data }) => setPeople(data.data)).catch(() => undefined)
    }, 250)
    return () => clearTimeout(t)
  }, [open, v.email, manage, project.key])

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
      await reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const defaultRole = data?.roles.find((r) => r.key === 'dev')?.id
  const cols: Column<Member>[] = [
    { key: 'name', title: 'Persona', render: (m) => (<><b>{m.name}</b>{m.is_lead && <span className="chip c-lila" style={{ marginLeft: 6 }}>Líder</span>}<div className="muted" style={{ fontSize: 12 }}>{m.email}</div></>) },
    {
      key: 'role',
      title: 'Rol en el proyecto',
      render: (m) =>
        manage && !m.is_lead ? (
          <select className="in" style={{ padding: '5px 8px' }} aria-label={`Rol de ${m.name}`} value={m.role.id} onChange={(e) => void act(() => api.patch(`/proyectos/${project.key}/equipo/${m.id}`, { role_id: Number(e.target.value) }))}>
            {data?.roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </select>
        ) : (m.role.name),
    },
    { key: 'since', title: 'Desde', render: (m) => new Date(m.since).toLocaleDateString('es-PE') },
    { key: 'act', title: '', render: (m) => manage && !m.is_lead && <Button small onClick={() => window.confirm(`¿Quitar a ${m.name} del proyecto?`) && void act(() => api.delete(`/proyectos/${project.key}/equipo/${m.id}`))}>Quitar</Button> },
  ]

  return (
    <ProjectShell title="Equipo" actions={manage ? <Button variant="accent" onClick={() => { setV({ email: '', role_id: String(defaultRole ?? '') }); setOpen(true) }}>+ Invitar al proyecto</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Integrantes del proyecto y su rol. Se puede invitar por correo.</p>
      <Card title="Integrantes">{data ? <Table columns={cols} rows={data.members} rowKey={(m) => m.id} /> : <p className="muted">Cargando…</p>}</Card>
      {data && <TeamInviteCard roles={data.roles} onDone={async (m) => { setToast(m); await reload() }} />}
      <Modal
        title="Invitar al proyecto"
        open={open}
        onClose={() => setOpen(false)}
        footer={
          <>
            <Button onClick={() => setOpen(false)}>Cancelar</Button>
            <Button variant="primary" disabled={form.busy || !v.email || !v.role_id} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/equipo`, { email: v.email, role_id: Number(v.role_id) }); setOpen(false); setToast(data.message); await reload() })}>
              Invitar
            </Button>
          </>
        }
      >
        <TextField label="Correo" type="email" value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} list="tf-people" error={form.field('email')} hint="Si la persona no está en la organización, le llega una invitación y al aceptarla queda en el proyecto." />
        <datalist id="tf-people">{people.map((p) => <option key={p.id} value={p.email}>{p.name}</option>)}</datalist>
        <SelectField label="Rol en el proyecto" value={v.role_id} onChange={(e) => setV({ ...v, role_id: e.target.value })}>
          {data?.roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
        </SelectField>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

type Act = { id: number; at: string; user: string; summary: string }

/** Proyecto · Actividad: todo lo que pasó, de lo más reciente a lo más antiguo. */
export function ActivityPage() {
  const { project } = useProject()
  const [rows, setRows] = useState<Act[]>([])
  const [meta, setMeta] = useState({ page: 0, pages: 1 })

  const load = useCallback(async (page: number) => {
    const { data } = await api.get<{ data: Act[]; meta: { page: number; pages: number } }>(`/proyectos/${project.key}/actividad`, { params: { page } })
    setRows((r) => (page === 1 ? data.data : [...r, ...data.data]))
    setMeta(data.meta)
  }, [project.key])

  useEffect(() => {
    let alive = true
    api.get<{ data: Act[]; meta: { page: number; pages: number } }>(`/proyectos/${project.key}/actividad`, { params: { page: 1 } }).then(({ data }) => {
      if (!alive) return
      setRows(data.data)
      setMeta(data.meta)
    })
    return () => {
      alive = false
    }
  }, [project.key])

  return (
    <ProjectShell title="Actividad">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Todo lo que pasó en el proyecto, de lo más reciente a lo más antiguo.</p>
      <Card title="Actividad">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Cuándo</th><th>Quién</th><th>Qué</th></tr></thead>
            <tbody>
              {rows.map((a) => <tr key={a.id}><td style={{ whiteSpace: 'nowrap' }}>{dateTime(a.at)}</td><td>{a.user}</td><td>{a.summary}</td></tr>)}
              {meta.page > 0 && rows.length === 0 && <tr><td colSpan={3} className="muted">Sin actividad todavía.</td></tr>}
            </tbody>
          </table>
        </div>
        {meta.page < meta.pages && <div><Button small onClick={() => void load(meta.page + 1)}>Ver más</Button></div>}
      </Card>
    </ProjectShell>
  )
}
