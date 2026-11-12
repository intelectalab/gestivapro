import { useMemo, useState } from 'react'
import { Link, useParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Kpi, KpiGrid, Table, Tabs } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import type { Priority } from '../../lib/projects'
import { when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { Avatar, PriorityChip } from '../projects/shared'
import './people.css'

// ---------- Ficha de la persona ----------

type Person = {
  id: number
  name: string
  email: string | null
  role: string | null
  github_login: string | null
  github_verified?: boolean
  teams: { id: number; name: string }[]
  metrics: { open_issues: number; load: { assigned: number; capacity: number } | null; findings: number | null }
  tasks: { key: string; project: string; number: number; title: string; priority: Priority; status: string | null }[]
  projects: { key: string; name: string; role: string | null; since: string | null }[]
  activity: { at: string | null; project: string | null; summary: string }[]
  commits: { sha: string; message: string; at: string | null; project: string }[]
  permissions: { key: string; name: string; view: boolean; create: boolean; edit_all: boolean; manage: boolean; sec_view: boolean }[] | null
  can_edit_github: boolean
}

const hours = (h: number) => String(Math.round(h * 10) / 10).replace('.', ',')
const mark = (v: boolean) => (v ? <span aria-label="Sí" className="pp-yes">✓</span> : <span aria-label="No" className="muted">—</span>)

/** Ficha de la persona (S7a): lo que tiene asignado, sus proyectos, su actividad y (Administrador) sus permisos. */
export function PersonPage() {
  const { id } = useParams()
  const { data, error, reload } = useApi<Person>(`/personas/${id}`)
  const [tab, setTab] = useState('resumen')
  const [toast, setToast] = useState<string | null>(null)

  if (error) {
    return (
      <AppShell crumb="Proyectos › Equipos" title="Persona" actions={<></>}>
        <EmptyState title={error} />
      </AppShell>
    )
  }
  if (!data) {
    return (
      <AppShell crumb="Proyectos › Equipos" title="Persona" actions={<></>}>
        <p className="muted">Cargando…</p>
      </AppShell>
    )
  }

  const tabs = [
    { key: 'resumen', label: 'Resumen' },
    { key: 'tareas', label: `Tareas (${data.tasks.length})` },
    { key: 'proyectos', label: `Proyectos (${data.projects.length})` },
    { key: 'actividad', label: 'Actividad' },
    ...(data.github_login ? [{ key: 'commits', label: 'Commits' }] : []),
    ...(data.permissions ? [{ key: 'permisos', label: 'Permisos' }] : []),
  ]
  const loadPct = data.metrics.load && data.metrics.load.capacity > 0 ? data.metrics.load.assigned / data.metrics.load.capacity : 0

  return (
    <AppShell crumb="Proyectos › Equipos" title={data.name} actions={<></>}>
      <p className="muted pp-intro">Ficha de la persona: lo que tiene asignado, sus proyectos, su actividad y sus permisos.</p>
      <section className="card pp-head" aria-label="Datos de la persona">
        <Avatar name={data.name} size={48} />
        <div className="pp-head-main">
          <h2>{data.name}{data.role ? <span className="muted"> · {data.role}</span> : null}</h2>
          {data.email && <span className="muted" style={{ fontSize: 13 }}>{data.email}</span>}
          {data.teams.length > 0 && (
            <div className="pp-teams">
              {data.teams.map((t) => <Chip key={t.id} tone="baja">{t.name}</Chip>)}
            </div>
          )}
        </div>
        <GithubField person={data} onSaved={(m) => (setToast(m), reload())} />
      </section>

      <Tabs items={tabs} current={tab} onChange={setTab} />

      {tab === 'resumen' && (
        <>
          <KpiGrid>
            <Kpi value={data.metrics.open_issues} label="Incidencias abiertas" />
            <Kpi value={data.metrics.load ? `${hours(data.metrics.load.assigned)} h / ${data.metrics.load.capacity} h` : '—'} label="Carga esta semana" color={loadPct > 1 ? '#D64545' : loadPct >= 0.8 ? '#F4B400' : undefined} />
            {data.metrics.findings !== null && <Kpi value={data.metrics.findings} label="Hallazgos asignados" />}
          </KpiGrid>
          <Card title="Tareas abiertas">
            <TasksTable rows={data.tasks.slice(0, 5)} />
            {data.tasks.length > 5 && <Button small onClick={() => setTab('tareas')}>Ver las {data.tasks.length}</Button>}
          </Card>
        </>
      )}
      {tab === 'tareas' && <Card><TasksTable rows={data.tasks} /></Card>}
      {tab === 'proyectos' && (
        <Card>
          <Table
            rows={data.projects}
            rowKey={(p) => p.key}
            empty="No comparten proyectos que puedas ver."
            columns={[
              { key: 'p', title: 'Proyecto', render: (p) => <Link to={`/proyectos/${p.key}/resumen`}>{p.name}</Link> },
              { key: 'r', title: 'Rol', render: (p) => p.role ?? '—' },
              { key: 's', title: 'Desde', render: (p) => (p.since ? p.since.split('-').reverse().join('/') : '—') },
            ]}
          />
        </Card>
      )}
      {tab === 'actividad' && (
        <Card>
          <Table
            rows={data.activity}
            rowKey={(a) => `${a.at}-${a.summary}`}
            empty="Sin actividad en proyectos que puedas ver."
            columns={[
              { key: 'w', title: 'Cuándo', render: (a) => <span style={{ whiteSpace: 'nowrap' }}>{when(a.at)}</span> },
              { key: 'p', title: 'Proyecto', render: (a) => a.project ?? '—' },
              { key: 's', title: 'Qué hizo', render: (a) => a.summary },
            ]}
          />
        </Card>
      )}
      {tab === 'commits' && (
        <Card>
          <p className="muted" style={{ margin: 0, fontSize: 13 }}>Commits de <b>{data.github_login}</b> en GitHub, de los proyectos donde ves el código.</p>
          <Table
            rows={data.commits}
            rowKey={(c) => c.sha}
            empty="No hay commits con ese usuario de GitHub en proyectos que puedas ver."
            columns={[
              { key: 'sha', title: 'Commit', render: (c) => <code>{c.sha}</code> },
              { key: 'm', title: 'Mensaje', render: (c) => c.message },
              { key: 'p', title: 'Proyecto', render: (c) => c.project },
              { key: 'w', title: 'Cuándo', render: (c) => <span style={{ whiteSpace: 'nowrap' }}>{when(c.at)}</span> },
            ]}
          />
        </Card>
      )}
      {tab === 'permisos' && data.permissions && (
        <Card>
          <p className="muted" style={{ margin: 0, fontSize: 13 }}>Lo que puede hacer en cada proyecto donde participa (solo lo ve el Administrador). Se cambia con su rol en el Equipo del proyecto o en Roles y permisos.</p>
          <Table
            rows={data.permissions}
            rowKey={(p) => p.key}
            empty="No participa en proyectos."
            columns={[
              { key: 'p', title: 'Proyecto', render: (p) => p.name },
              { key: 'v', title: 'Ver', render: (p) => mark(p.view) },
              { key: 'c', title: 'Crear', render: (p) => mark(p.create) },
              { key: 'e', title: 'Editar todas', render: (p) => mark(p.edit_all) },
              { key: 'm', title: 'Administrar', render: (p) => mark(p.manage) },
              { key: 's', title: 'Ver seguridad', render: (p) => mark(p.sec_view) },
            ]}
          />
        </Card>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function TasksTable({ rows }: { rows: Person['tasks'] }) {
  return (
    <Table
      rows={rows}
      rowKey={(t) => t.key}
      empty="No tiene incidencias abiertas en proyectos que puedas ver."
      columns={[
        { key: 'k', title: 'Clave', render: (t) => <Link to={`/proyectos/${t.project}/incidencias/${t.number}`}>{t.key}</Link> },
        { key: 't', title: 'Título', render: (t) => t.title },
        { key: 'p', title: 'Prioridad', render: (t) => <PriorityChip value={t.priority} /> },
        { key: 's', title: 'Estado', render: (t) => t.status ?? '—' },
      ]}
    />
  )
}

function GithubField({ person, onSaved }: { person: Person; onSaved: (m: string) => void }) {
  const [editing, setEditing] = useState(false)
  const [value, setValue] = useState(person.github_login ?? '')
  const { busy, error, run, field } = useSubmit()
  if (!person.can_edit_github) {
    return person.github_login ? <span className="muted pp-gh">GitHub: <b>{person.github_login}</b> {person.github_verified ? <Chip tone="ok">confirmada</Chip> : <Chip tone="media">sin confirmar</Chip>}</span> : null
  }
  if (!editing) {
    return (
      <div className="pp-gh">
        <span className="muted">GitHub: {person.github_login ? <><b>{person.github_login}</b> {person.github_verified ? <Chip tone="ok">confirmada</Chip> : <Chip tone="media">sin confirmar</Chip>}</> : 'sin usuario'}</span>
        <Button small onClick={() => setEditing(true)}>{person.github_login ? 'Cambiar' : 'Agregar usuario de GitHub'}</Button>
      </div>
    )
  }
  const save = () => run(async () => {
    const res = await api.put(`/personas/${person.id}/github`, { github_login: value.trim() || null })
    setEditing(false)
    onSaved(res.data.message)
  })

  return (
    <form className="pp-gh" onSubmit={(e) => (e.preventDefault(), void save())}>
      <TextField label="Usuario de GitHub" value={value} onChange={(e) => setValue(e.target.value)} placeholder="por ejemplo luis-p" error={field('github_login') ?? error?.message} hint="Para mostrar sus commits y PR a su nombre. Si la anota el Administrador queda confirmada; solo una cuenta confirmada puede aprobar expedientes." />
      <span style={{ display: 'flex', gap: 6 }}>
        <Button small type="submit" variant="primary" disabled={busy}>Guardar</Button>
        <Button small onClick={() => setEditing(false)}>Cancelar</Button>
      </span>
    </form>
  )
}

// ---------- Equipos ----------

type Team = { id: number; name: string; description: string | null; members: { id: number; name: string }[]; projects: { key: string; name: string }[] }
type TeamsData = { teams: Team[]; people: { id: number; name: string }[]; can_manage: boolean }

/** Equipos (S7a): grupos de personas para invitar a un proyecto de una vez y para la visibilidad «Equipo». */
export function TeamsPage() {
  const { data, error, reload } = useApi<TeamsData>('/equipos')
  const [editing, setEditing] = useState<Team | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  return (
    <AppShell crumb="Proyectos" title="Equipos" actions={data?.can_manage ? <Button variant="accent" onClick={() => setEditing('new')}>+ Nuevo equipo</Button> : <></>}>
      <p className="muted pp-intro">Equipos de trabajo y sus integrantes. Sirven para invitar a todo el equipo a un proyecto y para los proyectos con visibilidad «Equipo».</p>
      {error && <EmptyState title={error} />}
      {data && data.teams.length === 0 && <EmptyState title="Todavía no hay equipos.">{data.can_manage && <p className="muted">Crea el primero con «+ Nuevo equipo».</p>}</EmptyState>}
      <div className="pp-grid">
        {data?.teams.map((t) => (
          <section key={t.id} className="card pp-team" aria-label={t.name}>
            <h2>{t.name}</h2>
            <div className="pp-avs">
              {t.members.map((m) => (
                <Link key={m.id} to={`/personas/${m.id}`} aria-label={m.name} title={m.name}><Avatar name={m.name} size={32} /></Link>
              ))}
              {t.members.length === 0 && <span className="muted" style={{ fontSize: 13 }}>Sin integrantes</span>}
            </div>
            <span className="muted" style={{ fontSize: 13 }}>
              {t.members.length === 1 ? '1 integrante' : `${t.members.length} integrantes`}
              {t.projects.length > 0 ? ` · ${t.projects.map((p) => p.name).join(', ')}` : t.description ? ` · ${t.description}` : ''}
            </span>
            {data.can_manage && <span><Button small onClick={() => setEditing(t)}>Editar</Button></span>}
          </section>
        ))}
      </div>
      {editing && data && <TeamModal value={editing === 'new' ? null : editing} people={data.people} onClose={() => setEditing(null)} onSaved={(m) => (setEditing(null), setToast(m), reload())} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function TeamModal({ value, people, onClose, onSaved }: { value: Team | null; people: TeamsData['people']; onClose: () => void; onSaved: (m: string) => void }) {
  const [name, setName] = useState(value?.name ?? '')
  const [description, setDescription] = useState(value?.description ?? '')
  const [ids, setIds] = useState<number[]>(value?.members.map((m) => m.id) ?? [])
  const [q, setQ] = useState('')
  const [confirmDelete, setConfirmDelete] = useState(false)
  const { busy, error, run, field } = useSubmit()
  const shown = useMemo(() => {
    const norm = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
    return people.filter((p) => norm(p.name).includes(norm(q.trim())))
  }, [people, q])
  const save = () => run(async () => {
    const body = { name, description: description || null, member_ids: ids }
    const res = value ? await api.put(`/equipos/${value.id}`, body) : await api.post('/equipos', body)
    onSaved(res.data.message)
  })
  const remove = () => run(async () => onSaved((await api.delete(`/equipos/${value!.id}`)).data.message))

  return (
    <Modal title={value ? 'Editar equipo' : 'Nuevo equipo'} open onClose={onClose} footer={
      <>
        {value && (confirmDelete ? <Button onClick={remove} disabled={busy}>Sí, quitar el equipo</Button> : <Button onClick={() => setConfirmDelete(true)}>Quitar</Button>)}
        <Button onClick={onClose}>Cancelar</Button>
        <Button variant="primary" onClick={save} disabled={busy}>Guardar</Button>
      </>
    }>
      {error && !Object.keys(error.fields).length && <Notice>{error.message}</Notice>}
      <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} error={field('name')} />
      <TextField label="Descripción (opcional)" value={description} onChange={(e) => setDescription(e.target.value)} error={field('description')} />
      <fieldset className="pp-fs">
        <legend>Integrantes ({ids.length})</legend>
        <input className="in" placeholder="Buscar persona" aria-label="Buscar persona" value={q} onChange={(e) => setQ(e.target.value)} />
        <div className="pp-checks">
          {shown.map((p) => (
            <label key={p.id}>
              <input type="checkbox" checked={ids.includes(p.id)} onChange={(e) => setIds((all) => (e.target.checked ? [...all, p.id] : all.filter((x) => x !== p.id)))} /> {p.name}
            </label>
          ))}
          {shown.length === 0 && <span className="muted">Nadie con ese nombre.</span>}
        </div>
      </fieldset>
    </Modal>
  )
}
