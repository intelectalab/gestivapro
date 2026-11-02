import { useState } from 'react'
import { Link } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from './ProjectRoute'
import './coverage.css'

type Threat = { id: number; category: string; threat: string; control: string | null; residual: 'baja' | 'media' | 'alta' }
type Data = {
  model: null | { status: 'aprobado' | 'borrador'; scope: string | null; doc_page: { id: number; title: string } | null; approved_by: string | null; approved_at: string | null; threats: Threat[] }
  required: boolean
  categories: Record<string, string>
  residuals: Record<string, string>
  docs: { id: number; title: string }[]
  can: { edit: boolean; approve: boolean }
}
const RESIDUAL: Record<string, ChipTone> = { baja: 'ok', media: 'media', alta: 'crit' }
const dmy = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('es-PE') : '')

/** S13-6 · Proyecto › Modelo de amenazas (STRIDE): amenazas, controles y riesgo que queda; lo aprueba el Líder. */
export function ThreatModelPage() {
  const { project, can } = useProject()
  const { data, error, reload } = useApi<Data>(`/proyectos/${project.key}/seguridad/modelo-amenazas`)
  const [edit, setEdit] = useState<null | Partial<Threat>>(null)
  const [scope, setScope] = useState<null | { scope: string; doc_page_id: string }>(null)
  const [toast, setToast] = useState<string | null>(null)
  const base = `/proyectos/${project.key}/seguridad/modelo-amenazas`
  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await reload()
  }

  if (!can('sec_view')) {
    return <ProjectShell title="Modelo de amenazas"><EmptyState title="Tu rol no ve la seguridad del proyecto" /></ProjectShell>
  }
  const m = data?.model ?? null
  const threats = m?.threats ?? []
  const cats = data ? Object.keys(data.categories) : []

  return (
    <ProjectShell
      title="Modelo de amenazas"
      actions={data?.can.edit ? <Button variant="accent" onClick={() => setEdit({ category: 'S', residual: 'media' })}>+ Agregar amenaza</Button> : <></>}
    >
      {error && <EmptyState title={error} />}
      {!data && !error && <p className="muted">Cargando…</p>}
      {data && (
        <>
          {data.required && <div className="tm-banner">Esta organización exige el modelo aprobado antes de iniciar la fase de Construcción del ciclo de vida.</div>}
          <Card title="Estado y alcance">
            <div className="tm-approved">
              {m?.status === 'aprobado' ? (
                <>
                  <Chip tone="ok">Aprobado</Chip>
                  <span>Aprobado por {m.approved_by} el {dmy(m.approved_at)} · la puerta «Modelo de amenazas aprobado» queda en verde</span>
                </>
              ) : (
                <>
                  <Chip tone="media">Por aprobar</Chip>
                  <span className="muted">{m ? 'Lo aprueba quien lidera el proyecto. Un cambio después de aprobar lo devuelve a «por aprobar».' : 'Todavía no hay amenazas registradas.'}</span>
                </>
              )}
            </div>
            <p style={{ margin: 0, fontSize: 14 }}>{m?.scope ?? <span className="muted">Sin alcance escrito.</span>}</p>
            <div className="cv-actions">
              {m?.doc_page ? <Link className="btn s" to={`/proyectos/${project.key}/documentacion/${m.doc_page.id}`}>Ver el diagrama en Documentación</Link> : <span className="muted" style={{ fontSize: 13 }}>Sin diagrama vinculado.</span>}
              {data.can.edit && <Button small onClick={() => setScope({ scope: m?.scope ?? '', doc_page_id: m?.doc_page ? String(m.doc_page.id) : '' })}>Editar alcance y diagrama</Button>}
              {data.can.approve && m?.status !== 'aprobado' && threats.length > 0 && <Button small variant="primary" onClick={() => void act(() => api.post(`${base}/aprobar`))}>Aprobar modelo</Button>}
            </div>
          </Card>

          <Card title="Amenazas por categoría (STRIDE)">
            {threats.length === 0 ? (
              <p className="muted" style={{ margin: 0 }}>Todavía no hay amenazas. {data.can.edit && 'Empieza con «+ Agregar amenaza».'}</p>
            ) : (
              <div className="t-wrap">
                <table className="tm-table">
                  <thead><tr><th>Cat.</th><th>Amenaza</th><th>Control</th><th>Riesgo residual</th>{data.can.edit && <th />}</tr></thead>
                  <tbody>
                    {cats.flatMap((c) => threats.filter((t) => t.category === c)).map((t) => (
                      <tr key={t.id}>
                        <td className="tm-c"><span className="tm-cat" title={data.categories[t.category]}>{t.category}</span></td>
                        <td>{t.threat}</td>
                        <td>{t.control ?? <span className="muted">Falta el control</span>}</td>
                        <td><Chip tone={RESIDUAL[t.residual]}>{data.residuals[t.residual]}</Chip></td>
                        {data.can.edit && (
                          <td>
                            <div className="cv-actions">
                              <Button small onClick={() => setEdit(t)}>Editar</Button>
                              <Button small onClick={() => { if (window.confirm('¿Quitar esta amenaza?')) void act(() => api.delete(`${base}/amenazas/${t.id}`)) }}>Quitar</Button>
                            </div>
                          </td>
                        )}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <p className="tm-legend">S suplantación · T manipulación · R repudio · I divulgación de información · D denegación de servicio · E elevación de privilegios</p>
          </Card>
        </>
      )}
      {edit && data && <ThreatModal threat={edit} data={data} onClose={() => setEdit(null)} onDone={(msg) => { setEdit(null); setToast(msg); void reload() }} />}
      {scope && data && (
        <ScopeModal value={scope} docs={data.docs} onClose={() => setScope(null)} onDone={(msg) => { setScope(null); setToast(msg); void reload() }} />
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function ThreatModal({ threat, data, onClose, onDone }: { threat: Partial<Threat>; data: Data; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ category: threat.category ?? 'S', threat: threat.threat ?? '', control: threat.control ?? '', residual: threat.residual ?? 'media' })
  const form = useSubmit()
  const base = `/proyectos/${project.key}/seguridad/modelo-amenazas/amenazas`
  const save = () => form.run(async () => {
    const body = { ...v, control: v.control.trim() || null }
    const res = threat.id ? await api.put<{ message: string }>(`${base}/${threat.id}`, body) : await api.post<{ message: string }>(base, body)
    onDone(res.data.message)
  })
  return (
    <Modal title={threat.id ? 'Editar amenaza' : 'Agregar amenaza'} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || !v.threat.trim()} onClick={() => void save()}>Guardar</Button></>}>
      <SelectField label="Categoría (STRIDE)" value={v.category} onChange={(e) => setV({ ...v, category: e.target.value })}>
        {Object.entries(data.categories).map(([k, l]) => <option key={k} value={k}>{k} · {l}</option>)}
      </SelectField>
      <TextField label="Amenaza" placeholder="Ver pagos de otra persona cambiando el número en la dirección" value={v.threat} onChange={(e) => setV({ ...v, threat: e.target.value })} error={form.field('threat')} />
      <TextField label="Control que la mitiga" placeholder="Revisar en el servidor que el pago sea de quien lo pide" value={v.control} onChange={(e) => setV({ ...v, control: e.target.value })} error={form.field('control')} hint="Para aprobar el modelo, cada amenaza necesita su control." />
      <SelectField label="Riesgo residual" value={v.residual} onChange={(e) => setV({ ...v, residual: e.target.value as Threat['residual'] })}>
        {Object.entries(data.residuals).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </SelectField>
      {data.model?.status === 'aprobado' && <Notice tone="info">El modelo está aprobado: al guardar vuelve a «por aprobar».</Notice>}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

function ScopeModal({ value, docs, onClose, onDone }: { value: { scope: string; doc_page_id: string }; docs: Data['docs']; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState(value)
  const form = useSubmit()
  return (
    <Modal title="Alcance y diagrama" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy} onClick={() => void form.run(async () => onDone((await api.put<{ message: string }>(`/proyectos/${project.key}/seguridad/modelo-amenazas`, { scope: v.scope || null, doc_page_id: v.doc_page_id ? Number(v.doc_page_id) : null })).data.message))}>Guardar</Button></>}>
      <label className="fl">Alcance<textarea className="in" rows={4} value={v.scope} onChange={(e) => setV({ ...v, scope: e.target.value })} /></label>
      <SelectField label="Diagrama (página de Documentación)" value={v.doc_page_id} onChange={(e) => setV({ ...v, doc_page_id: e.target.value })}>
        <option value="">Sin diagrama</option>
        {docs.map((d) => <option key={d.id} value={d.id}>{d.title}</option>)}
      </SelectField>
      <Notice>{form.error ? form.error.message : null}</Notice>
    </Modal>
  )
}
