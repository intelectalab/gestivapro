import { useState } from 'react'
import { Link } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from './ProjectRoute'

type VersionRow = { id: number; name: string; description: string | null; release_on: string | null; status: 'planificada' | 'en_curso' | 'liberada' | 'cancelada'; released_at: string | null; released_by: string | null; issues: number; issues_done: number; tags: string[]; environments: string[] }

const STATUS: Record<VersionRow['status'], [string, ChipTone]> = { planificada: ['Planificada', 'gris'], en_curso: ['En curso', 'baja'], liberada: ['Liberada', 'ok'], cancelada: ['Cancelada', 'crit'] }

const date = (iso: string | null) => (iso ? new Date(iso + 'T12:00:00').toLocaleDateString('es-PE') : '—')

/** Proyecto · Versiones: fecha de entrega, estado e incidencias de cada versión. El Estándar mínimo de cada versión está en Entrega. */
export function VersionsPage() {
  const { project, can } = useProject()
  const { data, reload } = useApi<VersionRow[]>(`/proyectos/${project.key}/versiones`)
  const [edit, setEdit] = useState<VersionRow | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const manage = can('manage') && project.status !== 'archivado'

  const cols: Column<VersionRow>[] = [
    { key: 'v', title: 'Versión', render: (v) => <><b>{v.name}</b>{v.tags.length > 0 && <div className="muted" style={{ fontSize: 12 }}>{v.tags.join(', ')}</div>}</> },
    { key: 'f', title: 'Fecha', render: (v) => date(v.release_on) },
    { key: 'e', title: 'Estado', render: (v) => <Chip tone={STATUS[v.status][1]}>{STATUS[v.status][0]}</Chip> },
    { key: 'i', title: 'Incidencias', render: (v) => (v.issues ? `${v.issues_done} de ${v.issues} terminadas` : '—') },
    { key: 'd', title: 'Desplegada en', render: (v) => (v.environments.length ? v.environments.join(', ') : '—') },
    { key: 's', title: 'Estándar mínimo', render: (v) => (v.status === 'cancelada' ? '—' : <Link to={`/proyectos/${project.key}/entrega?version_id=${v.id}`}>Ver entrega</Link>) },
    { key: 'x', title: '', render: (v) => (manage ? <Button small onClick={() => setEdit(v)}>Editar</Button> : null) },
  ]

  return (
    <ProjectShell title="Versiones" actions={manage ? <Button variant="accent" onClick={() => setEdit('new')}>+ Nueva versión</Button> : <></>}>
      <p className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>Versiones del proyecto con su fecha de entrega. Asigna incidencias a una versión desde su ficha.</p>
      <Card title="Versiones">
        <Table columns={cols} rows={data ?? []} rowKey={(v) => v.id} empty={data ? 'Todavía no hay versiones.' : 'Cargando…'} />
      </Card>
      {edit && <VersionModal version={edit === 'new' ? null : edit} onClose={() => setEdit(null)} onDone={(m) => { setEdit(null); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function VersionModal({ version, onClose, onDone }: { version: VersionRow | null; onClose: () => void; onDone: (message: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ name: version?.name ?? '', release_on: version?.release_on ?? '', status: version?.status ?? 'planificada', description: version?.description ?? '' })
  const form = useSubmit()
  const body = { name: v.name.trim(), release_on: v.release_on || null, status: v.status, description: v.description.trim() || null }

  return (
    <Modal
      title={version ? `Versión ${version.name}` : 'Nueva versión'}
      open
      onClose={onClose}
      footer={
        <>
          {version && version.status !== 'liberada' && (
            <Button onClick={async () => { if (!window.confirm(`¿Eliminar la versión ${version.name}? Sus incidencias quedan sin versión.`)) return; try { onDone((await api.delete<{ message: string }>(`/proyectos/${project.key}/versiones/${version.id}`)).data.message) } catch (e) { form.setError(readError(e)) } }}>Eliminar</Button>
          )}
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || !v.name.trim()} onClick={() => form.run(async () => onDone((version ? await api.patch<{ message: string }>(`/proyectos/${project.key}/versiones/${version.id}`, body) : await api.post<{ message: string }>(`/proyectos/${project.key}/versiones`, body)).data.message))}>
            Guardar
          </Button>
        </>
      }
    >
      <TextField label="Nombre" placeholder="por ejemplo 2.4" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
      <TextField label="Fecha de entrega" type="date" value={v.release_on} onChange={(e) => setV({ ...v, release_on: e.target.value })} error={form.field('release_on')} />
      <SelectField label="Estado" value={v.status} onChange={(e) => setV({ ...v, status: e.target.value as VersionRow['status'] })}>
        <option value="planificada">Planificada</option><option value="en_curso">En curso</option><option value="liberada">Liberada</option><option value="cancelada">Cancelada</option>
      </SelectField>
      {v.status === 'liberada' && version?.status !== 'liberada' && <Notice tone="info">En S5, para liberar se exigirá el Estándar mínimo completo (o forzarlo con motivo).</Notice>}
      <label className="fl">Descripción<textarea className="in" rows={2} maxLength={500} value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} /></label>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}
