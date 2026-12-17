import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import './ai.css'

/**
 * S49 (IAJ-02) · Configuración › IA › Perfiles de evaluación: qué análisis, con qué IA principal, qué otras IA (hasta 6), en
 * modo revisión o en paralelo con votación y un enfoque opcional. «Rápida» y «Auditoría» vienen de fábrica y se editan.
 * Cada proyecto programa los perfiles en Análisis con IA › Perfiles y programación. Los editan el Administrador y los líderes.
 */
type Kind = 'kit' | 'completa' | 'hallazgos' | 'pantallas'
type HistoryRow = { id: number; project: { key: string; name: string } | null; status: string; at: string; tokens: number; usd: number | null; independent: boolean; skipped: string[] }
export type EvalProfile = {
  id: number; name: string; kind: Kind; kind_label: string; main_reviewer_id: number | null; reviewer_ids: number[]; mode: 'revision' | 'paralelo'
  ai_count: number | null; note: string | null; preset: 'rapida' | 'auditoria' | null; projects: number; history?: HistoryRow[]
}
type Reviewer = { id: number; name: string; provider: string; model: string; ready: boolean }
type Data = {
  profiles: EvalProfile[]; reviewers: Reviewer[]; supervisor: { provider: string; model: string } | null; kinds: Record<Kind, string>
  max_reviewers: number; default_time: string; can_set_time: boolean
}
type Form = { name: string; kind: Kind; main_reviewer_id: string; reviewer_ids: number[]; mode: 'revision' | 'paralelo'; ai_count: string; note: string }

const STATUS: Record<string, string> = { en_cola: 'En cola', corriendo: 'Revisando', terminado: 'Terminada', fallo: 'Falló', cancelado: 'Detenida', en_tope: 'Detenida por tope' }
const nf = (n: number) => n.toLocaleString('es-PE')
const when = (iso: string) => new Date(iso).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

export function EvalProfilesPage() {
  const page = useApi<Data>('/ia/perfiles')
  const [editing, setEditing] = useState<EvalProfile | 'new' | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const d = page.data
  const reviewerName = (id: number | null) => (id === null ? (d?.supervisor ? `Supervisor IA (${d.supervisor.model})` : 'Supervisor IA (apagado)') : d?.reviewers.find((r) => r.id === id)?.name ?? 'IA borrada')

  return (
    <AppShell crumb="Configuración › IA" title="Perfiles de evaluación">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Un perfil dice con qué IA se revisa un proyecto. Cada proyecto lo programa a mano, cada día o cada semana en <b>Análisis con IA › Perfiles y programación</b>. En cada proyecto se salta la IA con la que programa el equipo y queda anotado.
      </p>
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <div className="ep-actions">
            <Button variant="primary" onClick={() => setEditing('new')}>Nuevo perfil</Button>
            <Link to="/configuracion/asistente-ia" className="btn">Configurar las IA</Link>
          </div>
          {d.reviewers.length === 0 && <Notice tone="info">Todavía no hay «Otras IA». Sin ellas, los perfiles corren solo con el supervisor IA. Las agrega el Administrador en Configuración › IA.</Notice>}
          {d.profiles.map((p) => (
            <Card key={p.id} title={p.name}>
              <div className="ep-chips">
                {p.preset && <Chip tone="lila">De fábrica</Chip>}
                <Chip tone="gris">{p.kind_label}</Chip>
                <Chip tone="gris">{p.mode === 'paralelo' ? 'En paralelo con votación' : 'Revisión'}</Chip>
                {p.ai_count && <Chip tone="gris">{p.ai_count} IA</Chip>}
                <span className="muted">Programado en {p.projects} {p.projects === 1 ? 'proyecto' : 'proyectos'}</span>
              </div>
              <p style={{ margin: 0, fontSize: 14 }}>
                <b>Principal:</b> {reviewerName(p.main_reviewer_id)}
                {p.reviewer_ids.length > 0 && <> · <b>Otras IA:</b> {p.reviewer_ids.map((id) => reviewerName(id)).join(', ')}</>}
              </p>
              {p.note && <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Enfoque: {p.note}</p>}
              <div><Button small onClick={() => setEditing(p)}>Editar</Button></div>
              <details className="ep-history">
                <summary>Historial de corridas ({p.history?.length ?? 0})</summary>
                {!p.history?.length ? <p className="muted">Todavía no corrió.</p> : (
                  <div className="t-wrap">
                    <table className="t">
                      <thead><tr><th>Fecha</th><th>Proyecto</th><th>Estado</th><th>Costo real</th><th>Notas</th></tr></thead>
                      <tbody>
                        {p.history.map((h) => (
                          <tr key={h.id}>
                            <td>{when(h.at)}</td>
                            <td>{h.project ? <Link to={`/proyectos/${h.project.key}/verificacion-ia?corrida=${h.id}`}><b>{h.project.key}</b> {h.project.name}</Link> : '—'}</td>
                            <td>{STATUS[h.status] ?? h.status}</td>
                            <td>{nf(h.tokens)} tokens{h.usd !== null ? ` · cerca de US$ ${h.usd.toFixed(2)}` : ''}</td>
                            <td>
                              {!h.independent && <Chip tone="alta">Revisión no independiente</Chip>}
                              {h.skipped.length > 0 && <span className="muted"> Se saltó {h.skipped.join(', ')}</span>}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </details>
            </Card>
          ))}
          {d.can_set_time && <TimeCard current={d.default_time} onSaved={(m) => { setToast(m); void page.reload() }} />}
          {editing && <ProfileModal data={d} profile={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={(m) => { setEditing(null); setToast(m); void page.reload() }} />}
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function TimeCard({ current, onSaved }: { current: string; onSaved: (m: string) => void }) {
  const [time, setTime] = useState(current)
  const form = useSubmit()
  return (
    <Card title="Hora de fábrica de las corridas programadas">
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Hora de Lima en que corren de fábrica las programaciones nuevas. De noche no estorba al equipo.</p>
      <form className="ep-time" onSubmit={(e) => { e.preventDefault(); void form.run(async () => { const r = await api.put<{ message: string }>('/ia/perfiles/horario', { time }); onSaved(r.data.message) }) }}>
        <TextField label="Hora" type="time" value={time} onChange={(e) => setTime(e.target.value)} error={form.field('time')} />
        <Button type="submit" disabled={form.busy}>Guardar</Button>
      </form>
      {form.error && !form.field('time') && <Notice>{form.error.message}</Notice>}
    </Card>
  )
}

function ProfileModal({ data, profile, onClose, onSaved }: { data: Data; profile: EvalProfile | null; onClose: () => void; onSaved: (m: string) => void }) {
  const [v, setV] = useState<Form>(() => ({
    name: profile?.name ?? '', kind: profile?.kind ?? 'kit', main_reviewer_id: profile?.main_reviewer_id ? String(profile.main_reviewer_id) : '',
    reviewer_ids: profile?.reviewer_ids ?? [], mode: profile?.mode ?? 'revision', ai_count: profile?.ai_count ? String(profile.ai_count) : '', note: profile?.note ?? '',
  }))
  const form = useSubmit()
  const toggle = (id: number) => setV({ ...v, reviewer_ids: v.reviewer_ids.includes(id) ? v.reviewer_ids.filter((x) => x !== id) : [...v.reviewer_ids, id] })
  const others = data.reviewers.filter((r) => String(r.id) !== v.main_reviewer_id)
  const tooMany = v.reviewer_ids.filter((id) => String(id) !== v.main_reviewer_id).length > data.max_reviewers

  async function save() {
    await form.run(async () => {
      const body = { ...v, main_reviewer_id: v.main_reviewer_id ? Number(v.main_reviewer_id) : null, ai_count: v.ai_count ? Number(v.ai_count) : null, note: v.note || null,
        reviewer_ids: v.reviewer_ids.filter((id) => String(id) !== v.main_reviewer_id) }
      const r = profile ? await api.put<{ message: string }>(`/ia/perfiles/${profile.id}`, body) : await api.post<{ message: string }>('/ia/perfiles', body)
      onSaved(r.data.message)
    })
  }
  async function remove() {
    if (!profile || !window.confirm(`¿Borrar el perfil «${profile.name}»? También se borra su programación en ${profile.projects} proyecto(s).`)) return
    await form.run(async () => { const r = await api.delete<{ message: string }>(`/ia/perfiles/${profile.id}`); onSaved(r.data.message) })
  }

  return (
    <Modal title={profile ? `Editar «${profile.name}»` : 'Nuevo perfil de evaluación'} open onClose={onClose} footer={<>
      {profile && !profile.preset && <Button onClick={() => void remove()} disabled={form.busy}>Borrar</Button>}
      <Button onClick={onClose}>Cancelar</Button>
      <Button variant="primary" onClick={() => void save()} disabled={form.busy || tooMany}>{form.busy ? 'Guardando…' : 'Guardar'}</Button>
    </>}>
      <div className="ep-form">
        <TextField label="Nombre" value={v.name} maxLength={80} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <SelectField label="Qué analiza" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value as Kind })}>
          {Object.entries(data.kinds).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
        </SelectField>
        <SelectField label="IA principal" value={v.main_reviewer_id} onChange={(e) => setV({ ...v, main_reviewer_id: e.target.value })} error={form.field('main_reviewer_id')}>
          <option value="">{data.supervisor ? `Supervisor IA (${data.supervisor.model})` : 'Supervisor IA (apagado)'}</option>
          {data.reviewers.map((r) => <option key={r.id} value={r.id} disabled={!r.ready}>{r.name} · {r.model}{r.ready ? '' : ' (no lista)'}</option>)}
        </SelectField>
        <fieldset className="ep-reviewers">
          <legend>Otras IA (hasta {data.max_reviewers})</legend>
          {others.length === 0 ? <span className="muted">No hay otras IA configuradas.</span> : others.map((r) => (
            <label key={r.id} className="as-switch"><input type="checkbox" checked={v.reviewer_ids.includes(r.id)} disabled={!r.ready} onChange={() => toggle(r.id)} /> {r.name} <span className="muted">· {r.model}{r.ready ? '' : ' (no lista)'}</span></label>
          ))}
          {tooMany && <span className="as-over">Elige hasta {data.max_reviewers}.</span>}
        </fieldset>
        <SelectField label="Cómo trabajan" value={v.mode} onChange={(e) => setV({ ...v, mode: e.target.value as Form['mode'] })} disabled={v.reviewer_ids.length === 0}>
          <option value="revision">Revisión: la principal analiza y las otras opinan</option>
          <option value="paralelo">En paralelo: todas analizan y se votan</option>
        </SelectField>
        <TextField label="Cuántas IA como máximo (opcional)" type="number" min={1} max={data.max_reviewers + 1} value={v.ai_count} onChange={(e) => setV({ ...v, ai_count: e.target.value })}
          hint="Si en un proyecto quedan menos al saltar la IA del programador, la corrida dice «Revisión no independiente»." error={form.field('ai_count')} />
        {(v.kind === 'completa' || v.kind === 'pantallas') && (
          <label className="fl">Enfoque (opcional)
            <textarea className="in" rows={3} maxLength={300} value={v.note} onChange={(e) => setV({ ...v, note: e.target.value })} placeholder="Por ejemplo: revisa los permisos de los pagos." />
          </label>
        )}
        {form.error && <Notice>{form.error.message}</Notice>}
      </div>
    </Modal>
  )
}
