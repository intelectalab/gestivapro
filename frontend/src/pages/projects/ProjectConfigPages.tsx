import { useState, type ReactNode } from 'react'
import { Link, NavLink, useNavigate, useParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject, type Field, type State } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectTeamsPicker } from '../collab/CollabPages'
import { AutomationRules } from '../automation/AutomationPages'
import { ProjectShell } from './ProjectRoute'
import { useMembers } from './projectHooks'

const TABS = [
  { slug: 'general', label: 'General' },
  { slug: 'flujo', label: 'Flujo de trabajo' },
  { slug: 'etiquetas', label: 'Etiquetas y componentes' },
  { slug: 'campos', label: 'Campos' },
  { slug: 'automatizacion', label: 'Automatización' },
  { slug: 'integraciones', label: 'Integraciones' },
]

const ROLE_OPTIONS = [
  { key: 'lider', name: 'Líder' },
  { key: 'dev', name: 'Desarrollador' },
  { key: 'analista', name: 'Analista' },
  { key: 'qa', name: 'QA' },
]

function ConfigShell({ title, intro, children }: { title: string; intro: string; children: ReactNode }) {
  const { project } = useProject()
  return (
    <ProjectShell
      title={title}
      tabs={
        <nav className="tabs" aria-label="Configuración del proyecto">
          {TABS.map((t) => <NavLink key={t.slug} to={`/proyectos/${project.key}/configuracion/${t.slug}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>{t.label}</NavLink>)}
        </nav>
      }
    >
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>{intro}</p>
      {children}
    </ProjectShell>
  )
}

/** Configuración del proyecto: elige la pestaña de la dirección. */
export function ProjectConfigRoute() {
  const { tab = 'general' } = useParams()
  const { can } = useProject()
  if (!can('manage')) {
    return (
      <ConfigShell title="Configuración del proyecto" intro="">
        <EmptyState title="Solo quien administra el proyecto puede cambiar su configuración" />
      </ConfigShell>
    )
  }
  switch (tab) {
    case 'general': return <GeneralConfig />
    case 'flujo': return <WorkflowConfig />
    case 'etiquetas': return <LabelsConfig />
    case 'campos': return <FieldsConfig />
    case 'integraciones': return <IntegrationsConfig />
    case 'automatizacion': return <AutomationConfig />
    default: {
      const t = TABS.find((x) => x.slug === tab)
      return <ConfigShell title={t?.label ?? 'Configuración'} intro=""><EmptyState title="Esta sección todavía no existe"><p className="muted">Elige una pestaña de la configuración.</p></EmptyState></ConfigShell>
    }
  }
}

function AutomationConfig() {
  const { project } = useProject()
  return (
    <ConfigShell title="Automatización" intro="Reglas «cuando pasa esto, haz aquello». Respetan las reglas del flujo: si el flujo no deja mover una incidencia, la regla no la mueve y lo anota.">
      <AutomationRules projectKey={project.key} />
    </ConfigShell>
  )
}

function GeneralConfig() {
  const { project, reload } = useProject()
  const members = useMembers(project.key)
  const navigate = useNavigate()
  const [v, setV] = useState({ name: project.name, description: project.description ?? '', methodology: project.methodology, sprint_days: project.sprint_days, visibility: project.visibility, status: project.status, category: project.category, client_name: project.client_name ?? '', require_acceptance: project.require_acceptance, block_closing_blocked: project.block_closing_blocked ?? false, lead_id: project.lead?.id ?? null })
  const [tplOpen, setTplOpen] = useState(false)
  const [tpl, setTpl] = useState({ name: `${project.name} (plantilla)`, include_issues: false })
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()
  const archived = project.status === 'archivado'

  const saveAll = () => form.run(async () => { const { data } = await api.put<{ message: string }>(`/proyectos/${project.key}`, archived ? { status: v.status } : v); await reload(); return data.message })

  return (
    <ConfigShell title="Configuración del proyecto" intro="Datos del proyecto, metodología, visibilidad y acciones.">
      <Card title="General">
        <div className="grid-form">
          <TextField label="Nombre" value={v.name} disabled={archived} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
          <TextField label="Clave" value={project.key} disabled hint="La clave no se cambia." />
          <SelectField label="Metodología" value={v.methodology} disabled={archived} onChange={(e) => setV({ ...v, methodology: e.target.value as typeof v.methodology })}>
            <option value="scrum">Scrum</option><option value="kanban">Kanban</option><option value="cascada">Cascada</option>
          </SelectField>
          <SelectField label="Duración del sprint" value={v.sprint_days} disabled={archived || v.methodology !== 'scrum'} onChange={(e) => setV({ ...v, sprint_days: Number(e.target.value) })}>
            <option value={14}>Quincena</option><option value={7}>Semana</option><option value={21}>3 semanas</option><option value={28}>4 semanas</option><option value={1}>Día</option>
          </SelectField>
          <SelectField label="Visibilidad" value={v.visibility} disabled={archived} onChange={(e) => setV({ ...v, visibility: e.target.value as typeof v.visibility })}>
            <option value="privado">Privado: solo los integrantes</option>
            <option value="organizacion">Toda la organización puede verlo</option>
            <option value="equipo">Equipo: los equipos elegidos pueden verlo</option>
          </SelectField>
          <SelectField label="Estado" value={v.status} onChange={(e) => setV({ ...v, status: e.target.value as typeof v.status })}>
            <option value="activo">Activo</option><option value="pausado">Pausado</option><option value="finalizado">Finalizado</option><option value="archivado">Archivado (solo lectura)</option>
          </SelectField>
          <SelectField label="Categoría" value={v.category} disabled={archived} onChange={(e) => setV({ ...v, category: e.target.value })}>
            <option value="cliente">Cliente</option><option value="generico">Genérico</option><option value="sin_cliente">Sin cliente</option>
          </SelectField>
          <TextField label="Cliente" value={v.client_name} disabled={archived || v.category !== 'cliente'} onChange={(e) => setV({ ...v, client_name: e.target.value })} />
          <SelectField label="Líder" value={v.lead_id ?? ''} disabled={archived} onChange={(e) => setV({ ...v, lead_id: e.target.value ? Number(e.target.value) : null })} error={form.field('lead_id')}>
            {members.map((m) => <option key={m.user_id} value={m.user_id}>{m.name}</option>)}
          </SelectField>
        </div>
        {v.visibility === 'equipo' && <ProjectTeamsPicker disabled={archived} />}
        <label className="fl">Descripción<textarea className="in" rows={3} value={v.description} disabled={archived} onChange={(e) => setV({ ...v, description: e.target.value })} /></label>
        <label className="check"><input type="checkbox" checked={v.require_acceptance} disabled={archived} onChange={(e) => setV({ ...v, require_acceptance: e.target.checked })} /> Exigir criterios de aceptación para cerrar</label>
        <label className="check"><input type="checkbox" checked={v.block_closing_blocked} disabled={archived} onChange={(e) => setV({ ...v, block_closing_blocked: e.target.checked })} /> Impedir cerrar una incidencia bloqueada (si otra abierta la bloquea)</label>
        <Notice tone="ok">{form.ok}</Notice>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
        <Button variant="primary" disabled={form.busy} onClick={() => void saveAll()}>Guardar</Button>
      </Card>
      <Card title="Acciones">
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Button onClick={() => setTplOpen(true)}>Guardar como plantilla</Button>
          <Button onClick={async () => { if (!window.confirm(`¿Enviar el proyecto ${project.name} a la papelera? Nadie lo verá hasta que se restaure.`)) return; try { await api.delete(`/proyectos/${project.key}`); navigate('/proyectos') } catch (e) { setToast(readError(e).message) } }}>Enviar a la papelera</Button>
        </div>
      </Card>
      <Modal title="Guardar como plantilla" open={tplOpen} onClose={() => setTplOpen(false)} footer={<><Button onClick={() => setTplOpen(false)}>Cancelar</Button><Button variant="primary" onClick={async () => { try { setToast((await api.post<{ message: string }>(`/proyectos/${project.key}/plantilla`, tpl)).data.message); setTplOpen(false) } catch (e) { setToast(readError(e).message) } }}>Guardar</Button></>}>
        <TextField label="Nombre de la plantilla" value={tpl.name} onChange={(e) => setTpl({ ...tpl, name: e.target.value })} />
        <label className="check"><input type="checkbox" checked={tpl.include_issues} onChange={(e) => setTpl({ ...tpl, include_issues: e.target.checked })} /> Incluir las incidencias (sin comentarios ni tiempos)</label>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigShell>
  )
}

type EditState = Pick<State, 'name' | 'category' | 'wip_limit' | 'allowed_role_keys'> & { id: number | null }
type EditTransition = { from: string | null; to: string; rule: 'approval' | 'criteria' }

const CATEGORY = { pendiente: 'Pendiente', en_curso: 'En curso', terminado: 'Terminado' }
const RULE = { approval: 'Requiere aprobación', criteria: 'Criterios cumplidos' }

function WorkflowConfig() {
  const { project, reload } = useProject()
  const name = (id: number | null) => project.states.find((s) => s.id === id)?.name ?? null
  const [states, setStates] = useState<EditState[]>(project.states.map((s) => ({ id: s.id, name: s.name, category: s.category, wip_limit: s.wip_limit, allowed_role_keys: s.allowed_role_keys })))
  const [transitions, setTransitions] = useState<EditTransition[]>(project.transitions.map((t) => ({ from: name(t.from_state_id), to: name(t.to_state_id) ?? '', rule: t.rule })))
  const form = useSubmit()

  const set = (i: number, patch: Partial<EditState>) => setStates(states.map((s, j) => (j === i ? { ...s, ...patch } : s)))
  const names = states.map((s) => s.name).filter(Boolean)

  return (
    <ConfigShell title="Flujo de trabajo" intro="Estados, límites por columna y transiciones con reglas.">
      <Card title="Estados">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Estado</th><th>Categoría</th><th>Límite (WIP)</th><th>Quién puede mover a este estado</th><th /></tr></thead>
            <tbody>
              {states.map((s, i) => (
                <tr key={i}>
                  <td><input className="in" aria-label="Nombre del estado" value={s.name} maxLength={40} onChange={(e) => set(i, { name: e.target.value })} /></td>
                  <td>
                    <select className="in" aria-label="Categoría" value={s.category} onChange={(e) => set(i, { category: e.target.value as State['category'] })}>
                      {Object.entries(CATEGORY).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                  </td>
                  <td style={{ width: 100 }}><input className="in" type="number" min={1} max={99} aria-label="Límite" placeholder="—" value={s.wip_limit ?? ''} onChange={(e) => set(i, { wip_limit: e.target.value ? Number(e.target.value) : null })} /></td>
                  <td>
                    <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                      {ROLE_OPTIONS.map((r) => {
                        const on = s.allowed_role_keys?.includes(r.key) ?? false
                        return (
                          <label key={r.key} className="check">
                            <input type="checkbox" checked={on} onChange={(e) => set(i, { allowed_role_keys: e.target.checked ? [...(s.allowed_role_keys ?? []), r.key] : (s.allowed_role_keys ?? []).filter((k) => k !== r.key) })} /> {r.name}
                          </label>
                        )
                      })}
                      {!s.allowed_role_keys?.length && <span className="muted" style={{ fontSize: 12.5 }}>Todos</span>}
                    </div>
                  </td>
                  <td>
                    <div style={{ display: 'flex', gap: 4 }}>
                      <Button small aria-label="Subir" disabled={i === 0} onClick={() => setStates(states.map((x, j) => (j === i - 1 ? states[i] : j === i ? states[i - 1] : x)))}>↑</Button>
                      <Button small aria-label="Quitar estado" disabled={states.length <= 2} onClick={() => setStates(states.filter((_, j) => j !== i))}>Quitar</Button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div><Button small onClick={() => setStates([...states, { id: null, name: 'Nuevo estado', category: 'en_curso', wip_limit: null, allowed_role_keys: null }])}>Agregar estado</Button></div>
        <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Si quitas un estado con incidencias, pasan al primer estado del flujo.</p>
      </Card>
      <Card title="Transiciones">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>De</th><th>A</th><th>Regla</th><th /></tr></thead>
            <tbody>
              {transitions.map((t, i) => (
                <tr key={i}>
                  <td><select className="in" aria-label="Desde" value={t.from ?? ''} onChange={(e) => setTransitions(transitions.map((x, j) => (j === i ? { ...x, from: e.target.value || null } : x)))}><option value="">Cualquiera</option>{names.map((n) => <option key={n} value={n}>{n}</option>)}</select></td>
                  <td><select className="in" aria-label="Hacia" value={t.to} onChange={(e) => setTransitions(transitions.map((x, j) => (j === i ? { ...x, to: e.target.value } : x)))}>{names.map((n) => <option key={n} value={n}>{n}</option>)}</select></td>
                  <td><select className="in" aria-label="Regla" value={t.rule} onChange={(e) => setTransitions(transitions.map((x, j) => (j === i ? { ...x, rule: e.target.value as EditTransition['rule'] } : x)))}>{Object.entries(RULE).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></td>
                  <td><Button small onClick={() => setTransitions(transitions.filter((_, j) => j !== i))}>Quitar</Button></td>
                </tr>
              ))}
              <tr>
                <td>Hallazgo «en corrección»</td>
                <td>{names[names.length - 1]}</td>
                <td className="muted">Un escaneo que ya no lo encuentra</td>
                <td />
              </tr>
            </tbody>
          </table>
        </div>
        <div><Button small onClick={() => setTransitions([...transitions, { from: null, to: names[names.length - 1] ?? '', rule: 'approval' }])}>Agregar transición</Button></div>
      </Card>
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error?.message}</Notice>
      <div><Button variant="primary" disabled={form.busy} onClick={() => form.run(async () => { const { data } = await api.put<{ message: string }>(`/proyectos/${project.key}/flujo`, { states, transitions }); await reload(); return data.message })}>Guardar flujo</Button></div>
    </ConfigShell>
  )
}

function LabelsConfig() {
  const { project, reload } = useProject()
  const [label, setLabel] = useState({ name: '', color: '#2F80D1' })
  const [comp, setComp] = useState({ name: '', description: '' })
  const [toast, setToast] = useState<string | null>(null)

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
      await reload()
      return true
    } catch (e) {
      setToast(readError(e).message)
      return false
    }
  }

  return (
    <ConfigShell title="Etiquetas y componentes" intro="Etiquetas de color y componentes del sistema.">
      <Card title="Etiquetas">
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          {project.labels.map((l) => (
            <span key={l.id} className="chip" style={{ background: l.color, color: '#fff', display: 'inline-flex', gap: 6, alignItems: 'center' }}>
              {l.name}
              <button type="button" aria-label={`Eliminar etiqueta ${l.name}`} style={{ border: 0, background: 'none', color: '#fff', cursor: 'pointer', padding: 0 }} onClick={() => void act(() => api.delete(`/proyectos/${project.key}/etiquetas/${l.id}`))}>×</button>
            </span>
          ))}
        </div>
        <form style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }} onSubmit={async (e) => { e.preventDefault(); if (await act(() => api.post(`/proyectos/${project.key}/etiquetas`, label))) setLabel({ ...label, name: '' }) }}>
          <TextField label="Nueva etiqueta" value={label.name} maxLength={40} onChange={(e) => setLabel({ ...label, name: e.target.value })} />
          <TextField label="Color" type="color" value={label.color} onChange={(e) => setLabel({ ...label, color: e.target.value })} />
          <Button type="submit" disabled={!label.name.trim()}>Agregar</Button>
        </form>
      </Card>
      <Card title="Componentes">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Componente</th><th>Descripción</th><th /></tr></thead>
            <tbody>
              {project.components.map((c) => <tr key={c.id}><td>{c.name}</td><td>{c.description ?? '—'}</td><td><Button small onClick={() => void act(() => api.delete(`/proyectos/${project.key}/componentes/${c.id}`))}>Quitar</Button></td></tr>)}
              {project.components.length === 0 && <tr><td colSpan={3} className="muted">Sin componentes.</td></tr>}
            </tbody>
          </table>
        </div>
        <form style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }} onSubmit={async (e) => { e.preventDefault(); if (await act(() => api.post(`/proyectos/${project.key}/componentes`, comp))) setComp({ name: '', description: '' }) }}>
          <TextField label="Componente" value={comp.name} maxLength={80} onChange={(e) => setComp({ ...comp, name: e.target.value })} />
          <TextField label="Descripción" value={comp.description} maxLength={255} onChange={(e) => setComp({ ...comp, description: e.target.value })} />
          <Button type="submit" disabled={!comp.name.trim()}>Agregar</Button>
        </form>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigShell>
  )
}

const FIELD_TYPE = { text: 'Texto', number: 'Número', date: 'Fecha', list: 'Lista', checkbox: 'Casilla' }

function FieldsConfig() {
  const { project, reload } = useProject()
  const [open, setOpen] = useState(false)
  const [v, setV] = useState({ name: '', type: 'text' as Field['type'], options: '', issue_type_keys: [] as string[], required: false })
  const [toast, setToast] = useState<string | null>(null)
  const form = useSubmit()

  return (
    <ConfigShell title="Campos" intro="Campos personalizados por tipo de incidencia.">
      <Card title="Campos personalizados">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Campo</th><th>Tipo</th><th>Aplica a</th><th>Obligatorio</th><th /></tr></thead>
            <tbody>
              {project.fields.map((f) => (
                <tr key={f.id}>
                  <td>{f.name}{f.type === 'list' && <div className="muted" style={{ fontSize: 12 }}>{f.options?.join(', ')}</div>}</td>
                  <td>{FIELD_TYPE[f.type]}</td>
                  <td>{f.issue_type_keys?.length ? f.issue_type_keys.map((k) => project.types.find((t) => t.key === k)?.name ?? k).join(', ') : 'Todos'}</td>
                  <td>{f.required ? 'Sí' : 'No'}</td>
                  <td><Button small onClick={async () => { try { setToast((await api.delete<{ message: string }>(`/proyectos/${project.key}/campos/${f.id}`)).data.message); await reload() } catch (e) { setToast(readError(e).message) } }}>Quitar</Button></td>
                </tr>
              ))}
              {project.fields.length === 0 && <tr><td colSpan={5} className="muted">Sin campos personalizados.</td></tr>}
            </tbody>
          </table>
        </div>
        <div><Button onClick={() => setOpen(true)}>Nuevo campo</Button></div>
      </Card>
      <Modal
        title="Nuevo campo"
        open={open}
        onClose={() => setOpen(false)}
        footer={<><Button onClick={() => setOpen(false)}>Cancelar</Button><Button variant="primary" disabled={form.busy || !v.name.trim()} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/campos`, { ...v, options: v.type === 'list' ? v.options.split(',').map((x) => x.trim()).filter(Boolean) : null }); setOpen(false); setV({ name: '', type: 'text', options: '', issue_type_keys: [], required: false }); setToast(data.message); await reload() })}>Crear campo</Button></>}
      >
        <TextField label="Nombre" value={v.name} maxLength={60} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <SelectField label="Tipo" value={v.type} onChange={(e) => setV({ ...v, type: e.target.value as Field['type'] })}>
          {Object.entries(FIELD_TYPE).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
        </SelectField>
        {v.type === 'list' && <TextField label="Opciones (separadas por coma)" value={v.options} onChange={(e) => setV({ ...v, options: e.target.value })} error={form.field('options')} placeholder="Desarrollo, Pruebas, Producción" />}
        <div className="fl">
          Aplica a (vacío = todos los tipos)
          <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', fontWeight: 400 }}>
            {project.types.map((t) => <label key={t.key} className="check"><input type="checkbox" checked={v.issue_type_keys.includes(t.key)} onChange={(e) => setV({ ...v, issue_type_keys: e.target.checked ? [...v.issue_type_keys, t.key] : v.issue_type_keys.filter((k) => k !== t.key) })} /> {t.name}</label>)}
          </div>
        </div>
        <label className="check"><input type="checkbox" checked={v.required} onChange={(e) => setV({ ...v, required: e.target.checked })} /> Obligatorio</label>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigShell>
  )
}

type Hook = { id: number; name: string; url: string; format: 'generico' | 'slack'; events: string[]; active: boolean; last_status: number | null; last_error: string | null; last_sent_at: string | null }
type Integrations = { github: null | { full_name: string; has_token: boolean; last_synced_at: string | null; last_sync_error: string | null }; webhooks: Hook[]; events: Record<string, string> }

/** Integraciones: GitHub, webhooks de salida (genérico firmado o Slack) y el runner de escaneo (S4). */
function IntegrationsConfig() {
  const { project } = useProject()
  const { data, reload } = useApi<Integrations>(`/proyectos/${project.key}/integraciones`)
  const [open, setOpen] = useState(false)
  const [secret, setSecret] = useState<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const archived = project.status === 'archivado'

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await reload()
  }

  type Row = { key: string; name: ReactNode; status: ReactNode; action: ReactNode }
  const rows: Row[] = [
    {
      key: 'github',
      name: `GitHub · ${data?.github?.full_name ?? 'sin conectar'}`,
      status: data?.github ? (data.github.last_sync_error ? <Chip tone="crit">Con error</Chip> : <Chip tone="ok">Conectado</Chip>) : <Chip tone="gris">Sin conectar</Chip>,
      action: <Link to={`/proyectos/${project.key}/codigo/conexion`}>Configurar</Link>,
    },
    ...(data?.webhooks ?? []).map((h) => ({
      key: `h${h.id}`,
      name: (
        <>
          Webhook de salida · {h.name} {h.format === 'slack' && <span className="muted">(Slack)</span>}
          <div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{h.url}</div>
          <div className="muted" style={{ fontSize: 12 }}>{h.events.map((e) => data?.events[e] ?? e).join(' · ')}</div>
          {h.last_sent_at && <div className="muted" style={{ fontSize: 12 }}>Último envío {dateTime(h.last_sent_at)}: {h.last_error ?? `respondió ${h.last_status}`}</div>}
        </>
      ),
      status: h.active ? <Chip tone="ok">Activo</Chip> : <Chip tone="gris">Pausado</Chip>,
      action: !archived && (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/integraciones/webhooks/${h.id}/probar`))}>Probar</Button>
          {h.format === 'generico' && (
            <Button small onClick={async () => {
              if (!window.confirm(`¿Cambiar el secreto del webhook «${h.name}»? El anterior deja de servir: tendrás que poner el nuevo en el sistema que recibe los avisos.`)) return
              try {
                const { data: r } = await api.post<{ data: { secret: string }; message: string }>(`/proyectos/${project.key}/integraciones/webhooks/${h.id}/secreto`)
                setSecret(r.data.secret)
                setToast(r.message)
              } catch (e) {
                setToast(readError(e).message)
              }
            }}>Cambiar secreto</Button>
          )}
          <Button small onClick={() => void act(() => api.patch(`/proyectos/${project.key}/integraciones/webhooks/${h.id}`, { active: !h.active }))}>{h.active ? 'Pausar' : 'Activar'}</Button>
          <Button small onClick={() => window.confirm(`¿Eliminar el webhook «${h.name}»?`) && void act(() => api.delete(`/proyectos/${project.key}/integraciones/webhooks/${h.id}`))}>Eliminar</Button>
        </div>
      ),
    })),
    { key: 'runner', name: <>Runner de escaneo</>, status: <Chip tone="ok">Disponible</Chip>, action: <Link className="btn s" to={`/proyectos/${project.key}/seguridad/escaneos`}>Ver escaneos</Link> },
  ]
  const cols: Column<Row>[] = [
    { key: 'n', title: 'Integración', render: (r) => r.name },
    { key: 's', title: 'Estado', render: (r) => r.status },
    { key: 'a', title: '', render: (r) => r.action },
  ]

  return (
    <ConfigShell title="Integraciones" intro="Webhooks de salida, GitHub y CI. Los avisos solo van a direcciones https públicas.">
      <Card title="Integraciones">
        <Table columns={cols} rows={rows} rowKey={(r) => r.key} />
        {!archived && <Button onClick={() => setOpen(true)}>+ Webhook de salida</Button>}
      </Card>
      {secret && (
        <Notice tone="info">
          Secreto del webhook (cópialo ahora, no se vuelve a mostrar): <code style={{ overflowWrap: 'anywhere' }}>{secret}</code>. Cada aviso llega con <code>X-GestivaPro-Timestamp</code> (hora en segundos) y <code>X-GestivaPro-Signature: sha256=…</code>, el HMAC-SHA256 de «hora.cuerpo» con este secreto. Rechaza los avisos con más de 5 minutos de antigüedad. La guía está en Ayuda › Webhooks firmados.
        </Notice>
      )}
      {open && data && <WebhookModal events={data.events} onClose={() => setOpen(false)} onDone={(m, sec) => { setOpen(false); setToast(m); setSecret(sec); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigShell>
  )
}

function WebhookModal({ events, onClose, onDone }: { events: Record<string, string>; onClose: () => void; onDone: (message: string, secret: string | null) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ name: '', url: 'https://', format: 'generico', events: Object.keys(events) })
  const form = useSubmit()
  return (
    <Modal
      title="Webhook de salida"
      open
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || !v.name || v.events.length === 0} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string; data: { secret: string | null } }>(`/proyectos/${project.key}/integraciones/webhooks`, v); onDone(data.message, data.data.secret) })}>Crear</Button>
        </>
      }
    >
      <TextField label="Nombre" placeholder="por ejemplo Slack del equipo" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
      <SelectField label="Formato" value={v.format} onChange={(e) => setV({ ...v, format: e.target.value })}>
        <option value="generico">Genérico (JSON firmado)</option>
        <option value="slack">Slack (Incoming Webhook)</option>
      </SelectField>
      <TextField label="Dirección" value={v.url} onChange={(e) => setV({ ...v, url: e.target.value })} error={form.field('url')} hint="Debe empezar con https:// y ser pública." />
      <fieldset style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 4 }}>
        <legend className="fl" style={{ marginBottom: 4 }}>Avisar cuando</legend>
        {Object.entries(events).map(([k, label]) => (
          <label key={k} className="check"><input type="checkbox" checked={v.events.includes(k)} onChange={(e) => setV({ ...v, events: e.target.checked ? [...v.events, k] : v.events.filter((x) => x !== k) })} /> {label}</label>
        ))}
      </fieldset>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}
