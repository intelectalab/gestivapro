import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router'
import { Modal, Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { suggestKey } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'

type Templates = { system: { id: string; name: string; description: string }[]; own: { id: string; name: string; description: string | null }[] }

/** Ventana «Nuevo proyecto», como la del prototipo. */
export function NewProjectModal({ open, onClose, initialTemplate }: { open: boolean; onClose: () => void; initialTemplate?: string }) {
  const navigate = useNavigate()
  const [templates, setTemplates] = useState<Templates | null>(null)
  const [v, setV] = useState({ name: '', key: '', template: initialTemplate ?? 'scrum', lifecycle: 'agil', visibility: 'privado', client_name: '', apply_delivery_standard: true })
  const [keyTouched, setKeyTouched] = useState(false)
  const form = useSubmit()

  useEffect(() => {
    let alive = true
    api.get<{ data: Templates }>('/plantillas').then(({ data }) => alive && setTemplates(data.data)).catch(() => undefined)
    return () => {
      alive = false
    }
  }, [])

  const create = () =>
    form.run(async () => {
      const { data } = await api.post<{ data: { key: string } }>('/proyectos', { ...v, category: v.client_name ? 'cliente' : 'sin_cliente' })
      onClose()
      navigate(`/proyectos/${data.data.key}/resumen`)
    })

  return (
    <Modal
      title="Nuevo proyecto"
      open={open}
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || v.name.trim().length < 2 || v.key.length < 2} onClick={() => void create()}>
            Crear proyecto
          </Button>
        </>
      }
    >
      <TextField label="Nombre" value={v.name} autoFocus error={form.field('name')} onChange={(e) => { const name = e.target.value; setV((p) => ({ ...p, name, key: keyTouched ? p.key : suggestKey(name) })) }} />
      <div className="grid-form">
        <TextField label="Clave" value={v.key} maxLength={10} error={form.field('key')} hint="De 2 a 10 letras. Va delante de cada incidencia (PCL-87) y no se cambia después." onChange={(e) => { const key = e.target.value.toUpperCase().replace(/[^A-Z]/g, ''); setKeyTouched(true); setV((p) => ({ ...p, key })) }} />
        <TextField label="Cliente (opcional)" value={v.client_name} onChange={(e) => { const x = e.target.value; setV((p) => ({ ...p, client_name: x })) }} />
      </div>
      <div className="grid-form">
        <SelectField label="Plantilla" value={v.template} onChange={(e) => { const x = e.target.value; setV((p) => ({ ...p, template: x })) }} error={form.field('template')}>
          <optgroup label="Plantillas del sistema">
            {(templates?.system ?? [{ id: 'scrum', name: 'Scrum' }, { id: 'kanban', name: 'Kanban' }, { id: 'cascada', name: 'Cascada' }]).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </optgroup>
          {!!templates?.own.length && (
            <optgroup label="Plantillas propias">
              {templates.own.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </optgroup>
          )}
        </SelectField>
        <SelectField label="Ciclo de vida" value={v.lifecycle} onChange={(e) => { const x = e.target.value; setV((p) => ({ ...p, lifecycle: x })) }}>
          <option value="agil">Ágil</option>
          <option value="cascada">Cascada</option>
          <option value="devops">DevOps</option>
          <option value="hibrido">Híbrido</option>
        </SelectField>
        <SelectField label="Visibilidad" value={v.visibility} onChange={(e) => { const x = e.target.value; setV((p) => ({ ...p, visibility: x })) }}>
          <option value="privado">Privado: solo los integrantes</option>
          <option value="organizacion">Toda la organización puede verlo</option>
        </SelectField>
      </div>
      <label className="check">
        <input type="checkbox" checked={v.apply_delivery_standard} onChange={(e) => { const x = e.target.checked; setV((p) => ({ ...p, apply_delivery_standard: x })) }} /> Aplicar el Estándar mínimo de entrega (S1–S14, F1–F7)
      </label>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

/** Botón amarillo de la cabecera; solo aparece si la persona puede crear proyectos. */
export function NewProjectButton() {
  const { can } = useSession()
  const [open, setOpen] = useState(false)
  if (!can('projects_create')) return null
  return (
    <>
      <Button variant="accent" onClick={() => setOpen(true)}>
        + Nuevo proyecto
      </Button>
      {open && <NewProjectModal open onClose={() => setOpen(false)} />}
    </>
  )
}
