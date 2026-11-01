import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router'
import { Modal, Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { PRIORITIES, useProject } from '../../lib/projects'
import { useSubmit } from '../../lib/useSubmit'
import { CustomFieldInput } from './shared'
import { fieldsFor, notifyIssuesChanged, useMembers } from './projectHooks'

/** Ventana «Nueva incidencia». `sprintId` la deja dentro de un sprint (desde el backlog). */
export function NewIssueModal({ onClose, sprintId, parentId }: { onClose: () => void; sprintId?: number | null; parentId?: number }) {
  const { project } = useProject()
  const members = useMembers(project.key)
  const navigate = useNavigate()
  const form = useSubmit()
  const defaultType = project.types.find((t) => t.key === (parentId ? 'subtarea' : 'historia')) ?? project.types[0]
  const [v, setV] = useState({ type_id: defaultType?.id ?? 0, title: '', priority: 'media', assignee_id: '', sprint_id: sprintId ? String(sprintId) : '', description: '' })
  const [custom, setCustom] = useState<Record<string, unknown>>({})
  const type = project.types.find((t) => t.id === v.type_id)
  const fields = fieldsFor(project.fields, type)

  const create = (andOpen: boolean) =>
    form.run(async () => {
      const { data } = await api.post<{ data: { number: number }; message: string }>(`/proyectos/${project.key}/incidencias`, {
        ...v,
        assignee_id: v.assignee_id ? Number(v.assignee_id) : null,
        sprint_id: v.sprint_id ? Number(v.sprint_id) : null,
        parent_id: parentId ?? null,
        custom_values: custom,
      })
      notifyIssuesChanged()
      onClose()
      if (andOpen) navigate(`/proyectos/${project.key}/incidencias/${data.data.number}`)
    })

  return (
    <Modal
      title={parentId ? 'Nueva subtarea' : 'Nueva incidencia'}
      open
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button disabled={form.busy || v.title.trim().length < 2} onClick={() => void create(false)}>Crear</Button>
          <Button variant="primary" disabled={form.busy || v.title.trim().length < 2} onClick={() => void create(true)}>Crear y abrir</Button>
        </>
      }
    >
      <div className="grid-form">
        <SelectField label="Tipo" value={v.type_id} onChange={(e) => setV({ ...v, type_id: Number(e.target.value) })} error={form.field('type_id')}>
          {project.types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </SelectField>
        <SelectField label="Prioridad" value={v.priority} onChange={(e) => setV({ ...v, priority: e.target.value })}>
          {PRIORITIES.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}
        </SelectField>
      </div>
      <TextField label="Título" value={v.title} autoFocus maxLength={200} onChange={(e) => setV({ ...v, title: e.target.value })} error={form.field('title')} />
      <div className="grid-form">
        <SelectField label="Responsable" value={v.assignee_id} onChange={(e) => setV({ ...v, assignee_id: e.target.value })} error={form.field('assignee_id')}>
          <option value="">Sin asignar</option>
          {members.map((m) => <option key={m.user_id} value={m.user_id}>{m.name}</option>)}
        </SelectField>
        {project.methodology === 'scrum' && !parentId && <SprintSelect value={v.sprint_id} onChange={(s) => setV({ ...v, sprint_id: s })} />}
      </div>
      <label className="fl">
        Descripción
        <textarea className="in" rows={4} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} placeholder="Puedes usar **negrita**, listas con - y `código`." />
      </label>
      {fields.map((f) => (
        <CustomFieldInput key={f.id} field={f} value={custom[String(f.id)]} onChange={(x) => setCustom({ ...custom, [String(f.id)]: x })} error={form.field(`custom_values.${f.id}`)} />
      ))}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

function SprintSelect({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const { project } = useProject()
  const [sprints, setSprints] = useState<{ id: number; name: string }[]>([])
  useEffect(() => {
    let alive = true
    // Solo interesan los sprints abiertos: sprint=-1 no trae incidencias.
    api.get<{ data: { sprints: { id: number; name: string }[] } }>(`/proyectos/${project.key}/incidencias`, { params: { sprint: -1 } }).then(({ data }) => alive && setSprints(data.data.sprints)).catch(() => undefined)
    return () => {
      alive = false
    }
  }, [project.key])
  return (
    <SelectField label="Sprint" value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">Backlog</option>
      {sprints.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
    </SelectField>
  )
}

/** Botón «+ Nueva incidencia» de la cabecera del proyecto (si la persona puede crear). */
export function NewIssueButton() {
  const { can } = useProject()
  const [open, setOpen] = useState(false)
  if (!can('create')) return null
  return (
    <>
      <Button variant="accent" onClick={() => setOpen(true)}>
        + Nueva incidencia
      </Button>
      {open && <NewIssueModal onClose={() => setOpen(false)} />}
    </>
  )
}
