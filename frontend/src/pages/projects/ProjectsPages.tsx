import { useCallback, useEffect, useState } from 'react'
import { Link, NavLink } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Kpi, KpiGrid, ProgressBar, Table, type Column } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { METHODOLOGY, useProject } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'
import { dmy, LIGHT_SHORT, useDeliveryLights } from '../delivery/shared'
import '../delivery/delivery.css'
import { NewProjectModal } from './NewProjectModal'
import { ProjectShell } from './ProjectRoute'

type ProjectRow = { key: string; name: string; methodology: string; status: string; visibility: string; lead: string | null; progress: number }

function ProjectsTabs() {
  return (
    <nav className="tabs" aria-label="Proyectos">
      <NavLink end to="/proyectos" className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>Proyectos</NavLink>
      <NavLink to="/proyectos/plantillas" className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>Plantillas propias</NavLink>
    </nav>
  )
}

const STATUS_TONE: Record<string, 'ok' | 'media' | 'gris'> = { activo: 'ok', pausado: 'media', finalizado: 'gris', archivado: 'gris' }

/** Proyectos: todos los que la persona puede ver, con su avance. */
export function ProjectsPage() {
  const [rows, setRows] = useState<ProjectRow[] | null>(null)
  const [q, setQ] = useState('')
  const lights = useDeliveryLights()

  useEffect(() => {
    let alive = true
    api.get<{ data: ProjectRow[] }>('/proyectos').then(({ data }) => alive && setRows(data.data))
    return () => {
      alive = false
    }
  }, [])

  const visible = (rows ?? []).filter((r) => !q || `${r.name} ${r.key}`.toLowerCase().includes(q.toLowerCase()))
  const cols: Column<ProjectRow>[] = [
    { key: 'name', title: 'Proyecto', render: (r) => (<><Link to={`/proyectos/${r.key}/resumen`}><b>{r.name}</b></Link><div className="muted" style={{ fontSize: 12 }}>{r.key} · {METHODOLOGY[r.methodology]}{r.visibility === 'organizacion' ? ' · visible para la organización' : ''}</div></>) },
    { key: 'progress', title: 'Avance', render: (r) => <div style={{ minWidth: 120 }}><ProgressBar value={r.progress} /></div> },
    { key: 'pct', title: '%', render: (r) => `${r.progress}%` },
    {
      key: 'delivery', title: 'Entrega', render: (r) => {
        const l = lights[r.key]
        return l
          ? <Link to={`/proyectos/${r.key}/entrega`} title={`Versión ${l.version ?? '—'} · ${l.pass_count} de 21 puntos`} style={{ display: 'inline-flex', alignItems: 'center', gap: 6, whiteSpace: 'nowrap' }}><span className={`dl-dot ${l.light}`} /> {LIGHT_SHORT[l.light]}</Link>
          : <span className="muted" title="Sin Estándar mínimo o sin permiso para ver la seguridad del proyecto">—</span>
      },
    },
    { key: 'status', title: 'Estado', render: (r) => <Chip tone={STATUS_TONE[r.status] ?? 'gris'}>{r.status}</Chip> },
    { key: 'lead', title: 'Líder', render: (r) => r.lead ?? '—' },
    { key: 'board', title: '', render: (r) => <Link className="btn s" to={`/proyectos/${r.key}/tablero`}>Tablero</Link> },
  ]

  return (
    <AppShell crumb="Proyectos" title="Proyectos" tabs={<ProjectsTabs />}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Todos los proyectos que puedes ver, con su avance y el semáforo de su próxima entrega.
      </p>
      <Card title={rows ? `${rows.length} proyectos` : 'Proyectos'}>
        <input className="in" placeholder="Filtrar por nombre o clave…" aria-label="Filtrar proyectos" value={q} onChange={(e) => setQ(e.target.value)} />
        {rows ? <Table columns={cols} rows={visible} rowKey={(r) => r.key} empty="Todavía no participas en ningún proyecto." /> : <p className="muted">Cargando…</p>}
      </Card>
    </AppShell>
  )
}

type Templates = { system: unknown[]; own: { id: string; template_id: number; name: string; description: string | null; created_by: string | null; created_at: string; issues: number }[] }

/** Proyectos · Plantillas propias: guardar un proyecto como plantilla y usarla. */
export function TemplatesPage() {
  const { can } = useSession()
  const [data, setData] = useState<Templates | null>(null)
  const [projects, setProjects] = useState<ProjectRow[]>([])
  const [use, setUse] = useState<string | null>(null)
  const [saveOpen, setSaveOpen] = useState(false)
  const [v, setV] = useState({ project: '', name: '', description: '', include_issues: false })
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()

  const reload = useCallback(() => api.get<{ data: Templates }>('/plantillas').then(({ data }) => setData(data.data)), [])
  useEffect(() => {
    void reload()
    api.get<{ data: ProjectRow[] }>('/proyectos').then(({ data }) => setProjects(data.data))
  }, [reload])

  const cols: Column<Templates['own'][number]>[] = [
    { key: 'name', title: 'Plantilla', render: (t) => (<><b>{t.name}</b>{t.description && <div className="muted" style={{ fontSize: 12 }}>{t.description}</div>}</>) },
    { key: 'by', title: 'Creada por', render: (t) => t.created_by ?? '—' },
    { key: 'at', title: 'Fecha', render: (t) => new Date(t.created_at).toLocaleDateString('es-PE') },
    { key: 'content', title: 'Contenido', render: (t) => (t.issues ? `Con incidencias (${t.issues})` : 'Solo configuración') },
    {
      key: 'act',
      title: '',
      render: (t) => (
        <div style={{ display: 'flex', gap: 6 }}>
          {can('projects_create') && <Button small onClick={() => setUse(t.id)}>Usar</Button>}
          <Button small onClick={async () => { try { setToast((await api.delete<{ message: string }>(`/plantillas/${t.template_id}`)).data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>Eliminar</Button>
        </div>
      ),
    },
  ]

  return (
    <AppShell crumb="Proyectos › Plantillas propias" title="Plantillas propias" tabs={<ProjectsTabs />}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Proyectos guardados como plantilla para crear otros iguales.</p>
      <Card title={data ? `${data.own.length} plantillas propias` : 'Plantillas propias'}>
        <div><Button onClick={() => setSaveOpen(true)}>Guardar un proyecto como plantilla</Button></div>
        {data ? <Table columns={cols} rows={data.own} rowKey={(t) => t.id} empty="Todavía no hay plantillas propias." /> : <p className="muted">Cargando…</p>}
      </Card>
      <Card title="Qué cambia con Sello de Software" isNew>
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
          Al crear un proyecto desde una plantilla propia también se puede aplicar el Estándar mínimo de entrega (casilla marcada por defecto). Las puertas de seguridad no se copian dentro de la plantilla: se crean siempre con la lista vigente de la organización (desde S5).
        </p>
      </Card>
      <Modal
        title="Guardar proyecto como plantilla"
        open={saveOpen}
        onClose={() => setSaveOpen(false)}
        footer={
          <>
            <Button onClick={() => setSaveOpen(false)}>Cancelar</Button>
            <Button variant="primary" disabled={form.busy || !v.project || v.name.trim().length < 2} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string }>(`/proyectos/${v.project}/plantilla`, v); setSaveOpen(false); setToast(data.message); await reload() })}>
              Guardar
            </Button>
          </>
        }
      >
        <SelectField label="Proyecto" value={v.project} onChange={(e) => setV({ ...v, project: e.target.value })}>
          <option value="">Elige un proyecto</option>
          {projects.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}
        </SelectField>
        <TextField label="Nombre de la plantilla" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <TextField label="Descripción" value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} />
        <label className="check"><input type="checkbox" checked={v.include_issues} onChange={(e) => setV({ ...v, include_issues: e.target.checked })} /> Incluir las incidencias (sin comentarios ni tiempos)</label>
        <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Solo puedes guardar proyectos que administras.</p>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      </Modal>
      {use && <NewProjectModal open initialTemplate={use} onClose={() => setUse(null)} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

/** Proyecto · Resumen: indicadores, sprint activo y próxima entrega. */
export function SummaryPage() {
  const { project } = useProject()
  const s = project.summary
  const delivery = useDeliveryLights()[project.key]

  return (
    <ProjectShell title="Resumen">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Indicadores del proyecto: avance, vencimientos, seguridad y próxima entrega.</p>
      <KpiGrid>
        <Kpi value={`${s.progress}%`} label="Completado" color="var(--chip-ok)" />
        <Kpi value={s.in_progress} label="En curso" color="var(--info)" />
        <Kpi value={s.open} label="Abiertas" color="var(--accent)" />
        <Kpi value={s.overdue} label="Atrasadas" color="var(--danger)" />
        <Kpi value={delivery ? delivery.findings : '—'} label="Hallazgos que bloquean la entrega" color="var(--warning)" />
      </KpiGrid>
      <div className="grid-form" style={{ alignItems: 'start' }}>
        {s.sprint ? (
          <Card title={s.sprint.name}>
            {s.sprint.goal && <p style={{ margin: 0 }}>{s.sprint.goal}</p>}
            <ProgressBar value={s.sprint.issues ? (100 * s.sprint.issues_done) / s.sprint.issues : 0} />
            <p className="muted" style={{ margin: 0, fontSize: 13 }}>
              Incidencias {s.sprint.issues_done}/{s.sprint.issues} · Puntos {s.sprint.points_done}/{s.sprint.points}
              {s.sprint.days_total ? ` · ${s.sprint.days_elapsed} de ${s.sprint.days_total} días` : ''}
            </p>
            <Link to={`/proyectos/${project.key}/tablero`}>Ver tablero del sprint</Link>
          </Card>
        ) : (
          <Card title={project.methodology === 'scrum' ? 'Sin sprint activo' : 'Flujo continuo'}>
            <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
              {project.methodology === 'scrum' ? 'Inicia un sprint desde Backlog y sprints.' : `Este proyecto usa ${METHODOLOGY[project.methodology]}: el trabajo avanza en el tablero sin sprints.`}
            </p>
            <Link to={`/proyectos/${project.key}/${project.methodology === 'scrum' ? 'backlog' : 'tablero'}`}>{project.methodology === 'scrum' ? 'Ir al backlog' : 'Ver tablero'}</Link>
          </Card>
        )}
        <Card title="Próxima entrega">
          <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
            {!project.apply_delivery_standard
              ? 'Este proyecto no aplica el Estándar mínimo de entrega.'
              : delivery
                ? <><span className={`dl-dot ${delivery.light}`} /> <b>{LIGHT_SHORT[delivery.light]}</b> · versión {delivery.version ?? '—'}{delivery.date ? ` · ${dmy(delivery.date)}` : ''} · {delivery.pass_count} de 21 puntos</>
                : 'El semáforo lo ven quienes tienen acceso a la seguridad del proyecto.'}
          </p>
          {project.apply_delivery_standard && delivery && <Link to={`/proyectos/${project.key}/entrega`}>Ver el Estándar mínimo</Link>}
        </Card>
      </div>
      {s.total === 0 && (
        <EmptyState title="Todavía no hay incidencias">
          <p className="muted">Crea la primera con «+ Nueva incidencia».</p>
        </EmptyState>
      )}
      <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>
        Líder: {project.lead?.name ?? '—'} · Tu rol: {project.my_role ?? 'sin rol en el proyecto'}
      </p>
    </ProjectShell>
  )
}
