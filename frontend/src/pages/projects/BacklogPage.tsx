import { closestCenter, DndContext, KeyboardSensor, PointerSensor, useSensor, useSensors, type DragEndEvent } from '@dnd-kit/core'
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import { useState } from 'react'
import { Link } from 'react-router'
import { Modal, Toast } from '../../components/feedback'
import { SelectField } from '../../components/forms'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { kitTitleStyle, rankBetween, shortDate, useProject, type IssueRow, type SprintInfo } from '../../lib/projects'
import { NewIssueModal } from './NewIssueModal'
import { ProjectShell } from './ProjectRoute'
import { Avatar, KitTag, PriorityChip, TypeDot } from './shared'
import { notifyIssuesChanged } from './projectHooks'
import { useIssues } from './useIssues'

type RowProps = { issue: IssueRow; sprints: SprintInfo[]; canEdit: boolean; onMove: (issue: IssueRow, sprintId: number | null) => void }

function Row({ issue, sprints, canEdit, onMove }: RowProps) {
  const { project } = useProject()
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: issue.id, disabled: !canEdit })

  return (
    <tr ref={setNodeRef} style={{ transform: CSS.Transform.toString(transform), transition, opacity: isDragging ? 0.6 : 1, background: isDragging ? 'var(--surface-alt)' : undefined }}>
      <td style={{ width: 28 }}>
        {canEdit && (
          <button type="button" className="drag" aria-label={`Reordenar ${issue.key}`} {...attributes} {...listeners}>
            ⠿
          </button>
        )}
      </td>
      <td><Link to={`/proyectos/${project.key}/incidencias/${issue.number}`}><b>{issue.key}</b></Link></td>
      <td><span style={{ display: 'inline-flex', gap: 6, alignItems: 'center' }}><TypeDot type={issue.type} /><KitTag issue={issue} /><span style={kitTitleStyle(issue)}>{issue.title}</span></span></td>
      <td><PriorityChip value={issue.priority} /></td>
      <td>{issue.points ?? '—'}</td>
      <td>{issue.labels.map((l) => <span key={l.id} className="chip c-gris" style={{ color: l.color, marginRight: 4 }}>{l.name}</span>)}{issue.labels.length === 0 && '—'}</td>
      <td>{issue.assignee ? <Avatar name={issue.assignee.name} /> : '—'}</td>
      <td>
        {canEdit && (
          <select className="in" style={{ padding: '4px 6px', fontSize: 12.5 }} aria-label={`Mover ${issue.key} a`} value={issue.sprint_id ?? ''} onChange={(e) => onMove(issue, e.target.value ? Number(e.target.value) : null)}>
            <option value="">Backlog</option>
            {sprints.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        )}
      </td>
    </tr>
  )
}

function IssueTable({ rows, sprints, canEdit, onMove, onReorder }: { rows: IssueRow[]; sprints: SprintInfo[]; canEdit: boolean; onMove: RowProps['onMove']; onReorder: (rows: IssueRow[], moved: IssueRow) => void }) {
  const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 4 } }), useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }))

  const onDragEnd = ({ active, over }: DragEndEvent) => {
    if (!over || active.id === over.id) return
    const from = rows.findIndex((r) => r.id === active.id)
    const to = rows.findIndex((r) => r.id === over.id)
    const next = arrayMove(rows, from, to)
    onReorder(next, next[to])
  }

  if (rows.length === 0) return <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Sin incidencias.</p>
  return (
    <div className="t-wrap">
      <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={onDragEnd}>
        <SortableContext items={rows.map((r) => r.id)} strategy={verticalListSortingStrategy}>
          <table className="t">
            <thead>
              <tr><th aria-label="Ordenar" /><th>Clave</th><th>Título</th><th>Prioridad</th><th>Puntos</th><th>Etiquetas</th><th>Responsable</th><th>Sprint</th></tr>
            </thead>
            <tbody>
              {rows.map((r) => <Row key={r.id} issue={r} sprints={sprints} canEdit={canEdit} onMove={onMove} />)}
            </tbody>
          </table>
        </SortableContext>
      </DndContext>
    </div>
  )
}

/** Proyecto · Backlog y sprints: priorizar arrastrando, planificar sprints, iniciarlos y cerrarlos. */
export function BacklogPage() {
  const { project, can, reload: reloadProject } = useProject()
  const { issues, setIssues, sprints, reload } = useIssues(project.key)
  const [toast, setToast] = useState<string | null>(null)
  const [newIn, setNewIn] = useState<number | null | undefined>(undefined)
  const [closing, setClosing] = useState<SprintInfo | null>(null)
  const [closeTo, setCloseTo] = useState('')
  const canEdit = can('edit_all')
  const manage = can('manage')
  const scrum = project.methodology === 'scrum'

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
      await Promise.all([reload(), reloadProject()])
      notifyIssuesChanged()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const move = (issue: IssueRow, sprintId: number | null) => void act(() => api.patch(`/proyectos/${project.key}/incidencias/${issue.number}`, { sprint_id: sprintId }))

  const reorder = async (section: IssueRow[], moved: IssueRow) => {
    const i = section.findIndex((r) => r.id === moved.id)
    const rank = rankBetween(section[i - 1]?.rank, section[i + 1]?.rank)
    setIssues((list) => list?.map((x) => (x.id === moved.id ? { ...x, rank } : x)).sort((a, b) => a.rank - b.rank) ?? null)
    try {
      await api.patch(`/proyectos/${project.key}/incidencias/${moved.number}`, { rank })
    } catch (e) {
      setToast(readError(e).message)
      await reload()
    }
  }

  const of = (sprintId: number | null) => (issues ?? []).filter((i) => i.sprint_id === sprintId)

  return (
    <ProjectShell title="Backlog y sprints">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Historias priorizadas{scrum ? ' y sprints' : ''}. Arrastra con ⠿ para cambiar el orden. Las incidencias creadas desde hallazgos llevan la etiqueta «seguridad».
      </p>
      {!issues ? (
        <p className="muted">Cargando…</p>
      ) : (
        <>
          {scrum &&
            sprints.map((s) => (
              <Card key={s.id} title={`${s.name}${s.starts_on ? ` · ${shortDate(s.starts_on)} – ${shortDate(s.ends_on)}` : ''}`}>
                <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                  <Chip tone={s.status === 'activo' ? 'ok' : 'gris'}>{s.status === 'activo' ? 'Activo' : 'Planificado'}</Chip>
                  {s.goal && <span className="muted" style={{ fontSize: 13.5 }}>{s.goal}</span>}
                  <span className="muted" style={{ fontSize: 13 }}>{of(s.id).length} incidencias · {of(s.id).reduce((n, i) => n + (i.points ?? 0), 0)} puntos</span>
                  <span style={{ flex: 1 }} />
                  {manage && s.status === 'planificado' && <Button small onClick={() => void act(() => api.patch(`/proyectos/${project.key}/sprints/${s.id}`, { action: 'start' }))}>Iniciar sprint</Button>}
                  {manage && s.status === 'activo' && <Button small onClick={() => { setClosing(s); setCloseTo('') }}>Cerrar sprint</Button>}
                  {manage && s.status === 'planificado' && <Button small onClick={() => void act(() => api.delete(`/proyectos/${project.key}/sprints/${s.id}`))}>Eliminar</Button>}
                  {can('create') && <Button small onClick={() => setNewIn(s.id)}>+ Incidencia</Button>}
                </div>
                <IssueTable rows={of(s.id)} sprints={sprints} canEdit={canEdit} onMove={move} onReorder={(rows, m) => void reorder(rows, m)} />
              </Card>
            ))}
          <Card title="Backlog">
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              {scrum && manage && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/sprints`, {}))}>Crear sprint</Button>}
              {can('create') && <Button small onClick={() => setNewIn(null)}>+ Incidencia</Button>}
            </div>
            <IssueTable rows={of(null)} sprints={scrum ? sprints : []} canEdit={canEdit} onMove={move} onReorder={(rows, m) => void reorder(rows, m)} />
          </Card>
        </>
      )}
      {newIn !== undefined && <NewIssueModal sprintId={newIn} onClose={() => setNewIn(undefined)} />}
      <Modal
        title={`Cerrar ${closing?.name ?? 'sprint'}`}
        open={!!closing}
        onClose={() => setClosing(null)}
        footer={
          <>
            <Button onClick={() => setClosing(null)}>Cancelar</Button>
            <Button variant="primary" onClick={() => { const s = closing!; setClosing(null); void act(() => api.patch(`/proyectos/${project.key}/sprints/${s.id}`, { action: 'close', move_to_sprint_id: closeTo ? Number(closeTo) : null })) }}>
              Cerrar sprint
            </Button>
          </>
        }
      >
        <p style={{ margin: 0 }}>Lo que no esté en un estado terminado pasará a:</p>
        <SelectField label="Destino" value={closeTo} onChange={(e) => setCloseTo(e.target.value)}>
          <option value="">Backlog</option>
          {sprints.filter((s) => s.status === 'planificado').map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </SelectField>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}
