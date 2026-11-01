import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link, Outlet, useParams } from 'react-router'
import { EmptyState } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { projectNav } from '../../layout/navigation'
import { api, readError } from '../../lib/api'
import { METHODOLOGY, ProjectContext, useProject, type ProjectDetail } from '../../lib/projects'
import { initials } from '../../lib/session'
import { useAppearance } from '../../lib/useAppearance'
import { NewIssueButton } from './NewIssueModal'

/** Carga el proyecto de la dirección (/proyectos/PCL/…) y lo comparte con todas sus pantallas. */
export function ProjectRoute() {
  const { key = '' } = useParams()
  const [project, setProject] = useState<ProjectDetail | null>(null)
  const [error, setError] = useState<string | null>(null)

  const reload = useCallback(async () => {
    const { data } = await api.get<{ data: ProjectDetail }>(`/proyectos/${encodeURIComponent(key)}`)
    setProject(data.data)
  }, [key])

  useEffect(() => {
    let alive = true
    api
      .get<{ data: ProjectDetail }>(`/proyectos/${encodeURIComponent(key)}`)
      .then(({ data }) => alive && (setProject(data.data), setError(null)))
      .catch((e) => alive && setError(readError(e).message))
    return () => {
      alive = false
    }
  }, [key])

  const value = useMemo(() => (project ? { project, reload, can: (p: string) => project.permissions.includes(p) } : null), [project, reload])

  if (error) {
    return (
      <AppShell crumb="Proyectos" title="Proyecto">
        <EmptyState title={error}>
          <p className="muted">Puede que no exista, que esté en la papelera o que no seas parte de él.</p>
          <Link className="btn" to="/proyectos">← Todos los proyectos</Link>
        </EmptyState>
      </AppShell>
    )
  }
  if (!value || value.project.key !== key) return <div className="muted" style={{ padding: 40 }}>Cargando…</div>

  return (
    <ProjectContext.Provider value={value}>
      <Outlet />
    </ProjectContext.Provider>
  )
}

/** Marco de las pantallas de un proyecto: menú del proyecto, miga «Proyectos › nombre» y botón «+ Nueva incidencia». */
export function ProjectShell({ title, tabs, actions, children }: { title: string; tabs?: ReactNode; actions?: ReactNode; children: ReactNode }) {
  const { project } = useProject()
  const { display_name } = useAppearance()

  return (
    <AppShell
      crumb={`Proyectos › ${project.name}`}
      title={title}
      tabs={tabs}
      nav={projectNav(project.key)}
      navContext={
        <Link className="tf-ctx" to={`/proyectos/${project.key}/resumen`}>
          <span className="av">{initials(project.name)}</span>
          <span>
            <b style={{ fontSize: 14 }}>{project.name}</b>
            <small>
              Proyecto {METHODOLOGY[project.methodology]}
              {project.status !== 'activo' ? ` · ${project.status}` : ''}
            </small>
          </span>
        </Link>
      }
      actions={actions ?? <NewIssueButton />}
    >
      {project.status === 'archivado' && (
        <div className="notice notice-info">Este proyecto está archivado: es de solo lectura en {display_name}.</div>
      )}
      {children}
    </AppShell>
  )
}
