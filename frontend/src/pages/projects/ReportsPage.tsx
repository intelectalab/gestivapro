import { useProject } from '../../lib/projects'
import { ProjectReportsBody } from '../reports/ReportsPages'
import { ProjectShell } from './ProjectRoute'

/** Proyecto · Informes (S8): burndown, velocidad, incidencias por tipo y hallazgos por prioridad. */
export function ProjectReportsPage() {
  const { project } = useProject()

  return (
    <ProjectShell title="Informes">
      <ProjectReportsBody projectKey={project.key} />
    </ProjectShell>
  )
}
