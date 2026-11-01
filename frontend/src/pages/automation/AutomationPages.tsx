import { useEffect, useRef, useState } from 'react'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, NewBadge, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from '../config/ConfigLayout'
import './automation.css'

// ---------- Automatización del proyecto (S7b-1) ----------

type Action = { type: string; user_id?: number; status_id?: number; label_id?: number; to?: 'lead' | 'user' }
type Conditions = { type_id?: number; priority?: string; status_id?: number }
type Rule = { id: number; name: string; trigger: string; conditions: Conditions; actions: Action[]; active: boolean; runs: number; last_error: string | null; last_run_at: string | null }
type Opt = { id: number; name: string }
type AutomationData = {
  rules: Rule[]
  triggers: { key: string; name: string }[]
  actions: { key: string; name: string }[]
  options: { types: Opt[]; states: Opt[]; labels: Opt[]; people: Opt[]; priorities: string[] }
  max: number
  can_edit: boolean
}

const PRIORITY: Record<string, string> = { critica: 'Crítica', alta: 'Alta', media: 'Media', baja: 'Baja' }

function describeConditions(r: Rule, d: AutomationData): string {
  const parts: string[] = []
  if (r.conditions.type_id) parts.push(d.options.types.find((t) => t.id === r.conditions.type_id)?.name ?? 'tipo')
  if (r.conditions.priority) parts.push(`prioridad ${PRIORITY[r.conditions.priority]?.toLowerCase()}`)
  if (r.conditions.status_id) parts.push(`a «${d.options.states.find((s) => s.id === r.conditions.status_id)?.name ?? '—'}»`)
  return parts.length ? ` (${parts.join(', ')})` : ''
}

function describeAction(a: Action, d: AutomationData): string {
  const name = (list: Opt[], id?: number) => list.find((x) => x.id === id)?.name ?? '—'
  switch (a.type) {
    case 'assign': return `Asignar a ${name(d.options.people, a.user_id)}`
    case 'assign_lead': return 'Asignar al líder'
    case 'move': return `Mover a «${name(d.options.states, a.status_id)}»`
    case 'label': return `Etiqueta «${name(d.options.labels, a.label_id)}»`
    case 'notify': return a.to === 'user' ? `Avisar a ${name(d.options.people, a.user_id)}` : 'Avisar al líder'
    case 'create_issue': return 'Crear incidencia con plazo de corrección'
    case 'close_subtasks': return 'Cerrar sus subtareas'
    default: return a.type
  }
}

/** Reglas «cuando pasa esto, haz aquello» del proyecto (solo quien administra el proyecto). */
export function AutomationRules({ projectKey }: { projectKey: string }) {
  const url = `/proyectos/${projectKey}/automatizacion`
  const { data, error, reload } = useApi<AutomationData>(url)
  const [editing, setEditing] = useState<Rule | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  if (error) return <Notice>{error}</Notice>
  if (!data) return <p className="muted">Cargando…</p>

  async function toggle(r: Rule) {
    try {
      await api.put(`${url}/${r.id}`, { active: !r.active })
      setToast(r.active ? 'Regla pausada.' : 'Regla activada.')
      void reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }
  async function remove(r: Rule) {
    if (!window.confirm(`¿Quitar la regla «${r.name}»?`)) return
    try {
      await api.delete(`${url}/${r.id}`)
      setToast('Regla quitada.')
      void reload()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  const columns: Column<Rule>[] = [
    { key: 'name', title: 'Regla', render: (r) => <><strong>{r.name}</strong>{r.last_error && <div className="auto-err">Último error: {r.last_error}</div>}</> },
    { key: 'when', title: 'Cuando', render: (r) => `${data.triggers.find((t) => t.key === r.trigger)?.name ?? r.trigger}${describeConditions(r, data)}` },
    { key: 'then', title: 'Entonces', render: (r) => r.actions.map((a) => describeAction(a, data)).join(' y ') },
    { key: 'runs', title: 'Veces', render: (r) => <span title={r.last_run_at ? `Última: ${dateTime(r.last_run_at)}` : 'Todavía no corrió'}>{r.runs}</span> },
    {
      key: 'active',
      title: 'Activa',
      render: (r) => (
        <label className="auto-switch">
          <input type="checkbox" role="switch" checked={r.active} disabled={!data.can_edit} onChange={() => void toggle(r)} aria-label={`Regla ${r.name} activa`} />
          <span>{r.active ? 'Sí' : 'No'}</span>
        </label>
      ),
    },
    {
      key: 'acts',
      title: '',
      render: (r) => data.can_edit && (
        <div className="auto-acts">
          <Button small onClick={() => setEditing(r)}>Editar</Button>
          <Button small onClick={() => void remove(r)}>Quitar</Button>
        </div>
      ),
    },
  ]

  return (
    <>
      <Card title="Reglas">
        <Table columns={columns} rows={data.rules} rowKey={(r) => r.id} empty="Este proyecto todavía no tiene reglas." />
        <div className="auto-foot">
          {data.can_edit && <Button variant="primary" disabled={data.rules.length >= data.max} onClick={() => setEditing('new')}>Nueva regla</Button>}
          <span className="muted">{data.rules.length} de {data.max} reglas. Las reglas actúan en nombre de quien las guardó y respetan las reglas del flujo; una regla no puede disparar a otra más de 3 veces seguidas.</span>
        </div>
      </Card>
      {editing && <RuleEditor url={url} data={data} rule={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={(m) => { setEditing(null); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </>
  )
}

function RuleEditor({ url, data, rule, onClose, onSaved }: { url: string; data: AutomationData; rule: Rule | null; onClose: () => void; onSaved: (msg: string) => void }) {
  const [name, setName] = useState(rule?.name ?? '')
  const [trigger, setTrigger] = useState(rule?.trigger ?? 'issue_created')
  const [cond, setCond] = useState<Conditions>(rule?.conditions ?? {})
  const [actions, setActions] = useState<Action[]>(rule?.actions?.length ? rule.actions : [{ type: 'assign_lead' }])
  const form = useSubmit()
  const issueTrigger = trigger !== 'finding_critical'
  const allowed = trigger === 'finding_critical' ? ['create_issue', 'notify'] : data.actions.map((a) => a.key).filter((k) => k !== 'create_issue')

  function setAction(i: number, patch: Partial<Action>) {
    setActions(actions.map((a, j) => (j === i ? { ...a, ...patch } : a)))
  }
  function changeTrigger(t: string) {
    setTrigger(t)
    if (t === 'finding_critical') {
      setCond({})
      setActions([{ type: 'create_issue' }])
    } else if (actions.some((a) => a.type === 'create_issue')) {
      setActions([{ type: 'assign_lead' }])
    }
  }
  async function save() {
    const body = { name, trigger, conditions: issueTrigger ? cond : {}, actions }
    const ok = await form.run(async () => {
      const res = rule ? await api.put<{ message: string }>(`${url}/${rule.id}`, body) : await api.post<{ message: string }>(url, body)
      return res.data.message
    })
    if (ok) onSaved(rule ? 'Regla guardada.' : 'Regla creada.')
  }
  const num = (v: string) => (v === '' ? undefined : Number(v))

  return (
    <Modal
      title={rule ? 'Editar regla' : 'Nueva regla'}
      open
      onClose={onClose}
      footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || name.trim().length < 3} onClick={() => void save()}>{form.busy ? 'Guardando…' : 'Guardar regla'}</Button></>}
    >
      <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} placeholder="Asignar bugs críticos" error={form.field('name')} />
      <SelectField label="Cuando" value={trigger} onChange={(e) => changeTrigger(e.target.value)} error={form.field('trigger')}>
        {data.triggers.map((t) => <option key={t.key} value={t.key}>{t.name}</option>)}
      </SelectField>
      {issueTrigger && (
        <fieldset className="auto-fs">
          <legend>Solo si (opcional)</legend>
          <div className="grid-form">
            <SelectField label="Tipo" value={cond.type_id ?? ''} onChange={(e) => setCond({ ...cond, type_id: num(e.target.value) })}>
              <option value="">Cualquier tipo</option>
              {data.options.types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </SelectField>
            <SelectField label="Prioridad" value={cond.priority ?? ''} onChange={(e) => setCond({ ...cond, priority: e.target.value || undefined })}>
              <option value="">Cualquier prioridad</option>
              {data.options.priorities.map((p) => <option key={p} value={p}>{PRIORITY[p]}</option>)}
            </SelectField>
            {trigger === 'issue_status' && (
              <SelectField label="Pasa al estado" value={cond.status_id ?? ''} onChange={(e) => setCond({ ...cond, status_id: num(e.target.value) })}>
                <option value="">Cualquier estado</option>
                {data.options.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </SelectField>
            )}
          </div>
        </fieldset>
      )}
      <fieldset className="auto-fs">
        <legend>Entonces</legend>
        {actions.map((a, i) => (
          <div key={i} className="auto-action">
            <SelectField label={`Acción ${i + 1}`} value={a.type} onChange={(e) => setAction(i, { type: e.target.value, user_id: undefined, status_id: undefined, label_id: undefined, to: e.target.value === 'notify' ? 'lead' : undefined })}>
              {data.actions.filter((x) => allowed.includes(x.key)).map((x) => <option key={x.key} value={x.key}>{x.name}</option>)}
            </SelectField>
            {(a.type === 'assign' || (a.type === 'notify' && a.to === 'user')) && (
              <SelectField label="Persona" value={a.user_id ?? ''} onChange={(e) => setAction(i, { user_id: num(e.target.value) })}>
                <option value="">Elige…</option>
                {data.options.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </SelectField>
            )}
            {a.type === 'notify' && (
              <SelectField label="A quién" value={a.to ?? 'lead'} onChange={(e) => setAction(i, { to: e.target.value as 'lead' | 'user' })}>
                <option value="lead">Al líder</option>
                <option value="user">A una persona</option>
              </SelectField>
            )}
            {a.type === 'move' && (
              <SelectField label="Estado" value={a.status_id ?? ''} onChange={(e) => setAction(i, { status_id: num(e.target.value) })}>
                <option value="">Elige…</option>
                {data.options.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </SelectField>
            )}
            {a.type === 'label' && (
              <SelectField label="Etiqueta" value={a.label_id ?? ''} onChange={(e) => setAction(i, { label_id: num(e.target.value) })}>
                <option value="">Elige…</option>
                {data.options.labels.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
              </SelectField>
            )}
            {actions.length > 1 && <Button small onClick={() => setActions(actions.filter((_, j) => j !== i))} aria-label={`Quitar la acción ${i + 1}`}>Quitar</Button>}
          </div>
        ))}
        {actions.length < 5 && <Button small onClick={() => setActions([...actions, { type: allowed[0] === 'create_issue' ? 'notify' : 'notify', to: 'lead' }])}>+ Otra acción</Button>}
      </fieldset>
      <Notice>{form.error?.message ?? null}</Notice>
    </Modal>
  )
}

// ---------- Recordatorios (S7b-3) ----------

type Reminders = { summary: 'diario' | 'semanal' | 'off'; due_days: number; sla_days: number; delivery_days: number }

export function RemindersPage() {
  const { data, error } = useApi<Reminders>('/org/recordatorios')
  return (
    <ConfigLayout title="Recordatorios" intro="Avisos automáticos por correo. Son los valores de fábrica de la organización: cada persona puede apagar los suyos en Notificaciones.">
      {error ? <Notice>{error}</Notice> : data ? <RemindersForm initial={data} /> : <p className="muted">Cargando…</p>}
    </ConfigLayout>
  )
}

function RemindersForm({ initial }: { initial: Reminders }) {
  const [v, setV] = useState(initial)
  const form = useSubmit()
  return (
    <>
      <Card title="Recordatorios">
        <div className="rem-list">
          <SelectField label="Resumen de mis tareas" value={v.summary} onChange={(e) => setV({ ...v, summary: e.target.value as Reminders['summary'] })} error={form.field('summary')}>
            <option value="diario">Diario</option>
            <option value="semanal">Semanal (los lunes)</option>
            <option value="off">Desactivado</option>
          </SelectField>
          <SelectField label="Incidencias por vencer" value={String(v.due_days)} onChange={(e) => setV({ ...v, due_days: Number(e.target.value) })} error={form.field('due_days')}>
            <option value="1">1 día antes</option>
            <option value="2">2 días antes</option>
            <option value="0">Desactivado</option>
          </SelectField>
          <SelectField label={<span>Entrega con puntos pendientes <NewBadge /></span>} value={String(v.delivery_days)} onChange={(e) => setV({ ...v, delivery_days: Number(e.target.value) })} error={form.field('delivery_days')}>
            <option value="3">3 días antes</option>
            <option value="5">5 días antes</option>
          </SelectField>
          <SelectField label={<span>Plazo de corrección por vencer <NewBadge /></span>} value={String(v.sla_days)} onChange={(e) => setV({ ...v, sla_days: Number(e.target.value) })} error={form.field('sla_days')}>
            <option value="1">1 día antes</option>
            <option value="2">2 días antes</option>
            <option value="3">3 días antes</option>
          </SelectField>
        </div>
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>Los recordatorios llegan a la campana y, por correo, en el resumen de las 8:00. «Entrega con puntos pendientes» es el mismo valor que «Avisar antes de la entrega» en Seguridad y entrega.</p>
      </Card>
      <div>
        <Button variant="primary" disabled={form.busy} onClick={() => form.run(async () => (await api.put<{ message: string }>('/org/recordatorios', v)).data.message)}>{form.busy ? 'Guardando…' : 'Guardar'}</Button>
      </div>
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error?.message ?? null}</Notice>
    </>
  )
}

// ---------- Plantillas de correo (S7b-4) ----------

type Template = { key: string; name: string; subject: string; body: string; variables: string[]; security: boolean; custom: boolean }
type Preview = { subject: string; lines: string[]; security: boolean }

const NEW_TEMPLATES = ['hallazgo_critico', 'entrega_riesgo']

export function EmailTemplatesPage() {
  const { data, error, reload } = useApi<Template[]>('/org/plantillas-correo')
  const [editing, setEditing] = useState<Template | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const columns: Column<Template>[] = [
    { key: 'name', title: 'Correo', render: (t) => <>{t.name} {NEW_TEMPLATES.includes(t.key) && <NewBadge />} {t.custom && <Chip tone="baja">Propia</Chip>} {t.security && <Chip>Seguridad</Chip>}</> },
    { key: 'subject', title: 'Asunto', render: (t) => <span className="muted">{t.subject}</span> },
    { key: 'edit', title: '', render: (t) => <Button small onClick={() => setEditing(t)} aria-label={`Editar ${t.name}`}>Editar</Button> },
  ]
  return (
    <ConfigLayout title="Plantillas de correo" intro="Textos de los correos que envía el sistema. Son texto simple: cada línea es un párrafo y las variables entre llaves se reemplazan al enviar.">
      {error && <Notice>{error}</Notice>}
      {data && <Card title="Plantillas"><Table columns={columns} rows={data} rowKey={(t) => t.key} /></Card>}
      {editing && <TemplateEditor tpl={editing} onClose={() => setEditing(null)} onSaved={(m) => { setEditing(null); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigLayout>
  )
}

function TemplateEditor({ tpl, onClose, onSaved }: { tpl: Template; onClose: () => void; onSaved: (m: string) => void }) {
  const [subject, setSubject] = useState(tpl.subject)
  const [body, setBody] = useState(tpl.body)
  const [preview, setPreview] = useState<Preview | null>(null)
  const bodyRef = useRef<HTMLTextAreaElement>(null)
  const form = useSubmit()

  // Vista previa en vivo, con una pausa para no consultar en cada tecla.
  useEffect(() => {
    if (subject.trim().length < 1 || body.trim().length < 1) return
    const t = window.setTimeout(() => {
      api.post<{ data: Preview }>(`/org/plantillas-correo/${tpl.key}/vista-previa`, { subject, body }).then(({ data }) => setPreview(data.data)).catch(() => undefined)
    }, 350)
    return () => window.clearTimeout(t)
  }, [subject, body, tpl.key])

  function insert(variable: string) {
    const el = bodyRef.current
    const token = `{${variable}}`
    if (!el) return setBody(body + token)
    const start = el.selectionStart ?? body.length
    const end = el.selectionEnd ?? body.length
    setBody(body.slice(0, start) + token + body.slice(end))
    requestAnimationFrame(() => {
      el.focus()
      el.setSelectionRange(start + token.length, start + token.length)
    })
  }
  async function save() {
    if (await form.run(async () => (await api.put<{ message: string }>(`/org/plantillas-correo/${tpl.key}`, { subject, body })).data.message)) onSaved('Plantilla guardada.')
  }
  async function reset() {
    if (!window.confirm('¿Volver al texto de fábrica? Se pierde el texto propio.')) return
    if (await form.run(async () => (await api.delete<{ message: string }>(`/org/plantillas-correo/${tpl.key}`)).data.message)) onSaved('Plantilla restablecida.')
  }

  return (
    <Modal
      title={`Plantilla · ${tpl.name}`}
      open
      onClose={onClose}
      footer={
        <>
          {tpl.custom && <Button onClick={() => void reset()} disabled={form.busy}>Restablecer</Button>}
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" onClick={() => void save()} disabled={form.busy}>{form.busy ? 'Guardando…' : 'Guardar'}</Button>
        </>
      }
    >
      {tpl.security && <Notice tone="info">Correo de seguridad: el código o el enlace lo agrega siempre el sistema, aunque quites la variable.</Notice>}
      <TextField label="Asunto" value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={200} error={form.field('subject')} />
      <label className="fl">
        Texto
        <textarea ref={bodyRef} className="in tpl-body" rows={7} value={body} onChange={(e) => setBody(e.target.value)} maxLength={4000} aria-label="Texto del correo" />
        {form.field('body') && <span className="field-error">{form.field('body')}</span>}
      </label>
      <div className="tpl-vars" aria-label="Variables">
        <span className="muted">Variables (clic para insertar):</span>
        {tpl.variables.map((v) => <button type="button" key={v} className="tpl-var" onClick={() => insert(v)}>{`{${v}}`}</button>)}
      </div>
      <div className="tpl-preview" aria-label="Vista previa">
        <div className="tpl-preview-h">Vista previa con datos de ejemplo</div>
        {preview ? (
          <>
            <div className="tpl-subject"><strong>{preview.subject}</strong></div>
            {preview.lines.map((l, i) => <p key={i}>{l}</p>)}
          </>
        ) : <p className="muted">Escribe para ver la vista previa.</p>}
      </div>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}
