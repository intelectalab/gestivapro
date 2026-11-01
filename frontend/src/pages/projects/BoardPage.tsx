import { DndContext, KeyboardSensor, PointerSensor, useDraggable, useDroppable, useSensor, useSensors, type DragEndEvent } from '@dnd-kit/core'
import { useState } from 'react'
import { Link } from 'react-router'
import { Toast } from '../../components/feedback'
import { EmptyState } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { rankBetween, useProject, type IssueRow, type State } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { ProjectShell } from './ProjectRoute'
import { Avatar, PriorityChip, TypeDot } from './shared'
import { useIssues } from './useIssues'
import './planning.css'

function Card({ issue, projectKey }: { issue: IssueRow; projectKey: string }) {
  const { attributes, listeners, setNodeRef, transform, isDragging } = useDraggable({ id: issue.id })
  // La tarjeta también recibe otras: al soltar una encima, queda antes de ella (ordenar dentro de la columna).
  const drop = useDroppable({ id: `card-${issue.id}` })
  const style = transform ? { transform: `translate(${transform.x}px, ${transform.y}px)`, zIndex: 20, opacity: isDragging ? 0.85 : 1 } : undefined

  return (
    <div ref={(el) => { setNodeRef(el); drop.setNodeRef(el) }} className={`kb-card${drop.isOver && !isDragging ? ' drop-before' : ''}`} style={style} {...attributes} {...listeners} aria-label={`${issue.key} ${issue.title}. Arrastra o usa espacio y flechas para moverla.`}>
      <div style={{ display: 'flex', gap: 6, alignItems: 'flex-start' }}>
        <TypeDot type={issue.type} />
        <span style={{ flex: 1 }}>{issue.title}</span>
      </div>
      <div style={{ display: 'flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}>
        <Link className="chip c-baja" to={`/proyectos/${projectKey}/incidencias/${issue.number}`} onPointerDown={(e) => e.stopPropagation()} style={{ textDecoration: 'none' }}>
          {issue.key}
        </Link>
        <PriorityChip value={issue.priority} />
        {issue.points != null && <span className="chip c-gris">{issue.points} pts</span>}
        <span style={{ flex: 1 }} />
        {issue.assignee && <Avatar name={issue.assignee.name} />}
      </div>
      {issue.labels.length > 0 && (
        <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
          {issue.labels.map((l) => <span key={l.id} className="chip" style={{ background: 'var(--surface-alt)', color: l.color, fontSize: 11 }}>{l.name}</span>)}
        </div>
      )}
    </div>
  )
}

function Column({ state, issues, projectKey }: { state: State; issues: IssueRow[]; projectKey: string }) {
  const { setNodeRef, isOver } = useDroppable({ id: `col-${state.id}` })
  const full = state.wip_limit != null && issues.length >= state.wip_limit

  return (
    <section ref={setNodeRef} className={`kb-col${isOver ? ' over' : ''}`} aria-label={state.name}>
      <div className="kb-head">
        <span>{state.name}</span>
        <span className={`chip ${full ? 'c-alta' : 'c-gris'}`} title={state.wip_limit ? `Límite: ${state.wip_limit}` : undefined}>
          {issues.length}{state.wip_limit ? ` / ${state.wip_limit}` : ''}
        </span>
      </div>
      {issues.map((i) => <Card key={i.id} issue={i} projectKey={projectKey} />)}
    </section>
  )
}

/** Proyecto · Tablero: incidencias por estado. En Scrum, las del sprint activo. */
export function BoardPage() {
  const { project } = useProject()
  const { me } = useSession()
  const [mine, setMine] = useState(false)
  const scrum = project.methodology === 'scrum'
  const { issues, setIssues } = useIssues(project.key, scrum ? { sprint: 'activo' } : {})
  const [toast, setToast] = useState<string | null>(null)
  const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 6 } }), useSensor(KeyboardSensor))

  const visible = (issues ?? []).filter((i) => !mine || i.assignee?.id === me?.user.id)

  const onDragEnd = async ({ active, over }: DragEndEvent) => {
    const issue = issues?.find((i) => i.id === active.id)
    if (!issue || !over) return
    const overId = String(over.id)
    const target = overId.startsWith('card-') ? issues?.find((i) => i.id === Number(overId.slice(5))) : undefined
    const stateId = target ? target.status_id : Number(overId.replace('col-', ''))
    if (!stateId || target?.id === issue.id) return
    const patch: { status_id?: number; rank?: number } = {}
    if (stateId !== issue.status_id) patch.status_id = stateId
    if (target) {
      const column = (issues ?? []).filter((i) => i.status_id === stateId && i.id !== issue.id).sort((a, b) => a.rank - b.rank)
      const at = column.findIndex((i) => i.id === target.id)
      patch.rank = rankBetween(column[at - 1]?.rank, target.rank)
    }
    if (!Object.keys(patch).length) return
    const previous = issues
    setIssues((list) => list?.map((i) => (i.id === issue.id ? { ...i, ...patch } : i)) ?? null)
    try {
      await api.patch(`/proyectos/${project.key}/incidencias/${issue.number}`, patch)
      setToast(patch.status_id ? `${issue.key} pasó a «${project.states.find((s) => s.id === stateId)?.name}».` : `${issue.key} cambió de orden.`)
    } catch (e) {
      setIssues(previous)
      setToast(readError(e).message)
    }
  }

  return (
    <ProjectShell title="Tablero">
      <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
        <p className="muted" style={{ margin: 0, fontSize: 14, flex: 1 }}>
          {scrum ? 'Incidencias del sprint activo por estado.' : 'Todas las incidencias por estado.'} Arrastra una tarjeta a otra columna, o sobre otra tarjeta para ordenarla.
        </p>
        <label className="check"><input type="checkbox" checked={mine} onChange={(e) => setMine(e.target.checked)} /> Solo las mías</label>
      </div>
      {scrum && issues && issues.length === 0 ? (
        <EmptyState title="No hay un sprint activo con incidencias">
          <p className="muted">Planifica e inicia un sprint en Backlog y sprints.</p>
          <Link className="btn" to={`/proyectos/${project.key}/backlog`}>Ir al backlog</Link>
        </EmptyState>
      ) : (
        <DndContext sensors={sensors} onDragEnd={(e) => void onDragEnd(e)}>
          <div className="kb">
            {project.states.map((s) => <Column key={s.id} state={s} projectKey={project.key} issues={visible.filter((i) => i.status_id === s.id).sort((a, b) => a.rank - b.rank)} />)}
          </div>
        </DndContext>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}
