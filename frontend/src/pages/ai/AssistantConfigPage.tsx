import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip } from '../../components/ui'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from '../config/ConfigLayout'
import { ModelPicker } from './ModelPicker'
import { ProjectUsageCard } from './ProjectUsageCard'
import { MODE_LABEL, choiceBody, initialChoice, type Catalog, type CrossMode } from './modelCost'
import './ai.css'

/**
 * S12-5, S30, S39 y S42 · Configuración › IA: un proveedor por uso (asistente de hallazgos, supervisor de pull requests y
 * propuestas de casos de prueba) y la lista de «Otras IA» para el análisis con IA y el supervisor. Todo apagado de fábrica;
 * la organización usa su propia clave y paga su consumo. S42: catálogo de modelos con precio, «Probar conexión» y modo en paralelo.
 * El supervisor, las otras IA y las propuestas envían código y criterios: piden aceptar la política de datos (S30-2).
 */

type Usage = {
  usage: 'asistente' | 'supervisor' | 'pruebas'; label: string; enabled: boolean; provider: string | null; model: string | null; base_url: string | null
  is_local: boolean; has_key: boolean; retention_note: string | null; daily_limit: number; policy_accepted_at: string | null; ready: boolean
  price_in: number | null; price_out: number | null
}
type Data = {
  usages: Usage[]; providers: Record<string, string>; catalog: Catalog
  supervisor_cross: { reviewers: number[]; mode: CrossMode }; cross_modes: Record<CrossMode, string>; max_per_pr: number
  budget: { monthly_tokens: number; used: number; retention_days: number; usd_per_million: number }
  usage_month: { usage: string; calls: number; tokens: number }[]
  precision: { provider: string; model: string; confirmed: number; decided: number; percent: number | null }[]
}

/** S39 · Otras IA (antes «IA revisoras»): dan su opinión o analizan en paralelo en el análisis con IA y en el supervisor. */
type Reviewer = {
  id: number; name: string; provider: string; model: string; base_url: string | null; is_local: boolean; has_key: boolean
  retention_note: string | null; enabled: boolean; policy_accepted_at: string | null; ready: boolean; price_in: number | null; price_out: number | null
}
type ReviewersData = { reviewers: Reviewer[]; providers: Record<string, string>; catalog: Catalog; allow_local: boolean; max: number; max_per_run: number }

const WHAT: Record<Usage['usage'], string> = {
  asistente: 'Envía solo el fragmento de un hallazgo y su descripción. Explica y propone; no cambia nada. El chat del asistente envía lo que la persona escriba (sin claves ni datos personales): para usarlo hay que aceptar la política de datos.',
  supervisor: 'Envía el diff de hasta 20 archivos del pull request (sin claves ni datos personales), los criterios de las incidencias y las reglas. Observa; no aprueba ni cambia estados.',
  pruebas: 'Envía la historia y sus criterios de aceptación. Propone casos que quedan en borrador hasta que una persona los aprueba.',
}

const POLICY = 'Acepto la política de datos: se envía lo indicado arriba a este proveedor, sin claves ni datos personales, y la organización tiene autorización de sus clientes para hacerlo.'

export function AssistantConfigPage() {
  const page = useApi<Data>('/org/ia')
  const rev = useApi<ReviewersData>('/org/ia/revisores')
  const d = page.data
  const nf = (n: number) => n.toLocaleString('es-PE')
  return (
    <ConfigLayout title="Inteligencia artificial" intro="Apagada por defecto. Cada uso puede tener su proveedor y su modelo; la organización usa su propia clave y paga su consumo. Conviene que el supervisor use una IA distinta de la que usa el equipo para programar.">
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <div className="as-grid">
            {d.usages.map((u) => <UsageCard key={u.usage} item={u} data={d} onSaved={() => void page.reload()} />)}
          </div>
          {rev.data && <SupervisorCrossCard key={JSON.stringify(d.supervisor_cross)} data={d} reviewers={rev.data.reviewers} onSaved={() => void page.reload()} />}
          <ReviewersSection page={rev} />
          <div className="as-grid">
            <BudgetCard budget={d.budget} onSaved={() => void page.reload()} />
            <Card title="Consumo y precisión">
              <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 14 }}>
                {d.usage_month.length ? d.usage_month.map((m) => <li key={m.usage}>{d.usages.find((u) => u.usage === m.usage)?.label ?? (m.usage === 'sup_cruzada' ? 'Otras IA del supervisor' : m.usage)}: {nf(m.calls)} llamadas · {nf(m.tokens)} tokens este mes</li>) : <li className="muted">Sin consumo este mes.</li>}
              </ul>
              <span className="muted" style={{ fontSize: 13 }}>Precisión del supervisor (últimos 90 días) = observaciones confirmadas ÷ (confirmadas + descartadas). Sirve para decidir si vale lo que cuesta.</span>
              <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 14 }}>
                {d.precision.length ? d.precision.map((p) => <li key={p.provider + p.model}>{d.providers[p.provider] ?? p.provider} · {p.model}: <b>{p.percent ?? '—'} %</b> ({p.confirmed} de {p.decided})</li>) : <li className="muted">Todavía no hay observaciones clasificadas.</li>}
              </ul>
            </Card>
          </div>
          <ProjectUsageCard />
          <Card title="Perfiles de evaluación">
            <span className="muted" style={{ fontSize: 13.5 }}>Con qué IA se revisa cada proyecto y cuándo: «Rápida» (1 IA económica) y «Auditoría» (3 IA en paralelo) vienen de fábrica. Los proyectos los programan de noche.</span>
            <div><Link to="/perfiles-ia" className="btn s">Abrir perfiles de evaluación</Link></div>
          </Card>
        </>
      )}
    </ConfigLayout>
  )
}

function UsageCard({ item, data, onSaved }: { item: Usage; data: Data; onSaved: () => void }) {
  const [v, setV] = useState({ enabled: item.enabled, api_key: '', retention_note: item.retention_note ?? '', daily_limit: item.daily_limit, accept_policy: false })
  const [choice, setChoice] = useState(() => initialChoice(item, data.catalog))
  const form = useSubmit()
  const needsPolicy = !item.policy_accepted_at
  return (
    <Card title={item.label}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
        <Chip tone={item.ready ? 'ok' : 'gris'}>{item.ready ? 'Encendido' : 'Apagado'}</Chip>
        {item.policy_accepted_at ? <Chip tone="ok">Política aceptada · {new Date(item.policy_accepted_at).toLocaleDateString('es-PE')}</Chip> : <Chip tone="media">{item.usage === 'asistente' ? 'Política sin aceptar (el chat no funciona)' : 'Política sin aceptar'}</Chip>}
      </div>
      {WHAT[item.usage] && <span className="muted" style={{ fontSize: 13 }}><b>Qué se envía:</b> {WHAT[item.usage]}</span>}
      <form className="as-form" onSubmit={(e) => { e.preventDefault(); void form.run(async () => { const r = await api.put<{ message: string }>(`/org/ia/${item.usage}`, { ...v, ...choiceBody(choice), api_key: v.api_key || null, retention_note: v.retention_note || null }); setV({ ...v, api_key: '', accept_policy: false }); onSaved(); return r.data.message }) }}>
        <label className="as-switch"><input type="checkbox" checked={v.enabled} onChange={(e) => setV({ ...v, enabled: e.target.checked })} /> Activar</label>
        <ModelPicker catalog={data.catalog} value={choice} onChange={setChoice} field={form.field} apiKey={v.api_key} test={{ target: 'uso', usage: item.usage }} />
        <TextField label="Clave de API" type="password" autoComplete="off" value={v.api_key} placeholder={item.has_key ? '••••••••••••' : ''} onChange={(e) => setV({ ...v, api_key: e.target.value })} hint={item.has_key ? 'Clave guardada · escribe otra para cambiarla. Si cambias el proveedor o la dirección, vuelve a escribirla.' : 'Se guarda cifrada. Nadie la vuelve a ver.'} error={form.field('api_key')} />
        {item.usage === 'asistente'
          ? <TextField label="Consultas por día" type="number" min={1} max={5000} value={v.daily_limit} onChange={(e) => setV({ ...v, daily_limit: Number(e.target.value) })} />
          : <TextField label="Retención declarada por el proveedor" placeholder="por ejemplo: no guarda los datos / 30 días" value={v.retention_note} onChange={(e) => setV({ ...v, retention_note: e.target.value })} />}
        {needsPolicy && (
          <label className="as-switch" style={{ alignItems: 'flex-start' }}>
            <input type="checkbox" checked={v.accept_policy} onChange={(e) => setV({ ...v, accept_policy: e.target.checked })} />
            <span>{POLICY}</span>
          </label>
        )}
        <div><Button variant="primary" type="submit" disabled={form.busy}>{form.busy ? 'Guardando…' : 'Guardar'}</Button></div>
        <Notice tone="ok">{form.ok}</Notice>
        <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : form.error?.fields.accept_policy ?? null}</Notice>
      </form>
    </Card>
  )
}

/** S42-3 · Hasta 3 otras IA revisan cada pull request en segundo plano, en modo revisión o en paralelo. */
function SupervisorCrossCard({ data, reviewers, onSaved }: { data: Data; reviewers: Reviewer[]; onSaved: () => void }) {
  const [selected, setSelected] = useState<number[]>(data.supervisor_cross.reviewers)
  const [mode, setMode] = useState<CrossMode>(data.supervisor_cross.mode)
  const form = useSubmit()
  const ready = reviewers.filter((r) => r.ready || selected.includes(r.id))
  const full = selected.length >= data.max_per_pr
  const supervisor = data.usages.find((u) => u.usage === 'supervisor')
  const save = () => void form.run(async () => { const m = (await api.put<{ message: string }>('/org/ia/supervisor-otras', { reviewers: selected, mode })).data.message; onSaved(); return m })
  return (
    <Card title="Otras IA en el supervisor de pull requests">
      <div className="as-cross">
        <span>Además del supervisor, hasta {data.max_per_pr} otras IA revisan cada pull request. Trabajan en segundo plano: sus opiniones aparecen en el expediente unos minutos después. Cada una cobra su propio consumo, así que cuesta más.</span>
        {supervisor && !supervisor.ready && <span className="muted" style={{ fontSize: 13 }}>Primero hay que encender el supervisor de pull requests (arriba).</span>}
        {ready.length === 0 ? <span className="muted" style={{ fontSize: 13 }}>No hay otras IA listas. Agrégalas y enciéndelas en la sección «Otras IA» de abajo.</span> : (
          <fieldset>
            <legend>Otras IA que revisan cada pull request</legend>
            {ready.map((r) => {
              const on = selected.includes(r.id)
              return (
                <label key={r.id}>
                  <input type="checkbox" checked={on} disabled={!on && full} onChange={() => setSelected(on ? selected.filter((x) => x !== r.id) : [...selected, r.id])} /> {r.name}
                  <span className="muted">({r.model})</span>{!r.ready && <Chip tone="media">No está lista</Chip>}
                </label>
              )
            })}
          </fieldset>
        )}
        <fieldset>
          <legend>Cómo trabajan</legend>
          {(['revision', 'paralelo'] as CrossMode[]).map((k) => (
            <label key={k}><input type="radio" name="supervisor-cross-mode" checked={mode === k} onChange={() => setMode(k)} /> {MODE_LABEL[k]}</label>
          ))}
        </fieldset>
        <div><Button disabled={form.busy} onClick={save}>{form.busy ? 'Guardando…' : 'Guardar otras IA del supervisor'}</Button></div>
        <Notice tone="ok">{form.ok}</Notice>
        <Notice>{form.error?.message ?? null}</Notice>
      </div>
    </Card>
  )
}

function BudgetCard({ budget, onSaved }: { budget: Data['budget']; onSaved: () => void }) {
  const [cap, setCap] = useState(String(budget.monthly_tokens))
  const [price, setPrice] = useState(budget.usd_per_million ? String(budget.usd_per_million) : '')
  const form = useSubmit()
  const pct = budget.monthly_tokens ? Math.min(100, Math.round((100 * budget.used) / budget.monthly_tokens)) : 0
  return (
    <Card title="Tope mensual de tokens">
      <span style={{ fontSize: 14 }}>Usado este mes: <b>{budget.used.toLocaleString('es-PE')}</b> de {budget.monthly_tokens ? budget.monthly_tokens.toLocaleString('es-PE') : 'sin tope'} ({pct} %)</span>
      <div className="as-form">
        <TextField label="Tokens por mes (todas las IA juntas)" type="number" min={0} value={cap} onChange={(e) => setCap(e.target.value)} hint="Al 80 % se avisa a los administradores y al 100 % se detiene. 0 = sin tope." error={form.field('monthly_tokens')} />
        <TextField label="Precio aproximado (US$ por millón de tokens, opcional)" type="number" min={0} step="0.01" value={price} onChange={(e) => setPrice(e.target.value)} hint="Solo se usa cuando alguna IA no tiene su propio precio de entrada y de salida. Vacío = en ese caso no se muestran dólares." error={form.field('usd_per_million')} />
        <div><Button disabled={form.busy} onClick={() => void form.run(async () => { const m = (await api.put<{ message: string }>('/org/ia/tope', { monthly_tokens: Number(cap), usd_per_million: price === '' ? null : Number(price) })).data.message; onSaved(); return m })}>Guardar tope</Button></div>
        <Notice tone="ok">{form.ok}</Notice>
      </div>
      <span className="muted" style={{ fontSize: 13 }}>Lo que se envía y lo que responde la IA se borra a los {budget.retention_days} días; el registro de cada llamada (proveedor, modelo, tokens) se conserva.</span>
    </Card>
  )
}

function ReviewersSection({ page }: { page: ReturnType<typeof useApi<ReviewersData>> }) {
  const [editing, setEditing] = useState<Reviewer | 'nueva' | null>(null)
  const [removing, setRemoving] = useState<Reviewer | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const del = useSubmit()
  const d = page.data
  const done = (m: string) => { setToast(m); setEditing(null); setRemoving(null); void page.reload() }
  return (
    <Card title="Otras IA">
      <span style={{ fontSize: 14 }}>Otras IA que trabajan junto a la IA principal, con el mismo material. En cada análisis eliges cuáles usar y cómo: en «Revisión» confirman o rechazan lo que encontró la principal; en «En paralelo» todas analizan y se votan entre ellas.{d ? ` Hasta ${d.max} en la organización y hasta ${d.max_per_run} por análisis.` : ''}</span>
      <span className="muted" style={{ fontSize: 13 }}><b>Qué se envía:</b> el mismo código o los mismos hallazgos que vio la IA principal (sin claves ni datos personales) y lo que encontró. Cada una da su opinión; no cambia nada. Conviene que sean de otros proveedores.</span>
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          {d.reviewers.length === 0 ? <p className="muted" style={{ margin: 0, fontSize: 14 }}>Todavía no hay otras IA.</p> : (
            <ul className="as-rev">
              {d.reviewers.map((r) => (
                <li key={r.id}>
                  <div>
                    <b>{r.name}</b>
                    <span className="muted">{d.providers[r.provider] ?? r.provider} · {r.model}{r.price_in !== null && r.price_out !== null ? ` · US$ ${r.price_in} entrada · US$ ${r.price_out} salida por millón` : ' · sin precio'}</span>
                  </div>
                  <div className="as-rev-tags">
                    <Chip tone={r.ready ? 'ok' : 'gris'}>{r.ready ? 'Encendida' : 'Apagada'}</Chip>
                    {r.policy_accepted_at ? <Chip tone="ok">Política aceptada</Chip> : <Chip tone="media">Política sin aceptar</Chip>}
                    <Button small onClick={() => setEditing(r)}>Editar</Button>
                    <Button small onClick={() => { del.setError(null); setRemoving(r) }}>Borrar</Button>
                  </div>
                </li>
              ))}
            </ul>
          )}
          <div>
            <Button disabled={d.reviewers.length >= d.max} onClick={() => setEditing('nueva')}>Agregar otra IA</Button>
            {d.reviewers.length >= d.max && <span className="muted" style={{ fontSize: 13, marginLeft: 8 }}>Ya están las {d.max} que se permiten.</span>}
          </div>
          {editing && <ReviewerModal item={editing === 'nueva' ? null : editing} data={d} onClose={() => setEditing(null)} onSaved={done} />}
          {removing && (
            <Modal title="Borrar esta IA" open onClose={() => setRemoving(null)} footer={<>
              <Button onClick={() => setRemoving(null)}>Cancelar</Button>
              <Button variant="primary" disabled={del.busy} onClick={() => void del.run(async () => { const m = (await api.delete<{ message: string }>(`/org/ia/revisores/${removing.id}`)).data.message; done(m) })}>Borrar</Button>
            </>}>
              <p style={{ margin: 0 }}>Se borra <b>{removing.name}</b> y su clave. Los análisis que ya hizo conservan sus opiniones.</p>
              <Notice>{del.error?.message ?? null}</Notice>
            </Modal>
          )}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </Card>
  )
}

function ReviewerModal({ item, data, onClose, onSaved }: { item: Reviewer | null; data: ReviewersData; onClose: () => void; onSaved: (message: string) => void }) {
  const [v, setV] = useState({ name: item?.name ?? '', api_key: '', retention_note: item?.retention_note ?? '', enabled: item?.enabled ?? true, accept_policy: false })
  const [choice, setChoice] = useState(() => initialChoice(item, data.catalog))
  const form = useSubmit()
  const needsPolicy = !item?.policy_accepted_at
  const general = form.error && !Object.keys(form.error.fields).length ? form.error.message : null
  function save() {
    void form.run(async () => {
      const body = {
        name: v.name, enabled: v.enabled, ...choiceBody(choice, data.allow_local),
        api_key: v.api_key || null, retention_note: v.retention_note || null,
        ...(needsPolicy ? { accept_policy: v.accept_policy } : {}),
      }
      const r = item ? await api.put<{ message: string }>(`/org/ia/revisores/${item.id}`, body) : await api.post<{ message: string }>('/org/ia/revisores', body)
      onSaved(r.data.message)
    })
  }
  return (
    <Modal title={item ? 'Editar otra IA' : 'Agregar otra IA'} open onClose={onClose} footer={<>
      <Button onClick={onClose}>Cancelar</Button>
      <Button variant="primary" disabled={form.busy} onClick={save}>{form.busy ? 'Guardando…' : 'Guardar'}</Button>
    </>}>
      <form className="as-form" onSubmit={(e) => { e.preventDefault(); save() }}>
        <TextField label="Nombre" placeholder="por ejemplo: IA de otro proveedor" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <ModelPicker catalog={data.catalog} value={choice} onChange={setChoice} field={form.field} apiKey={v.api_key} allowLocal={data.allow_local} test={item ? { target: 'otra', id: item.id } : { target: 'nueva' }} />
        <TextField label="Clave de API" type="password" autoComplete="off" value={v.api_key} placeholder={item?.has_key ? '••••••••••••' : ''} onChange={(e) => setV({ ...v, api_key: e.target.value })} hint={item?.has_key ? 'Clave guardada · escribe otra para cambiarla. Si cambias el proveedor o la dirección, vuelve a escribirla.' : 'Se guarda cifrada. Nadie la vuelve a ver.'} error={form.field('api_key')} />
        <TextField label="Retención declarada por el proveedor" placeholder="por ejemplo: no guarda los datos / 30 días" value={v.retention_note} onChange={(e) => setV({ ...v, retention_note: e.target.value })} error={form.field('retention_note')} />
        <label className="as-switch"><input type="checkbox" checked={v.enabled} onChange={(e) => setV({ ...v, enabled: e.target.checked })} /> Activar</label>
        {needsPolicy && (
          <label className="as-switch" style={{ alignItems: 'flex-start' }}>
            <input type="checkbox" checked={v.accept_policy} onChange={(e) => setV({ ...v, accept_policy: e.target.checked })} />
            <span>{POLICY}</span>
          </label>
        )}
        <Notice>{general ?? form.field('accept_policy') ?? form.field('enabled') ?? null}</Notice>
        <button type="submit" hidden />
      </form>
    </Modal>
  )
}
