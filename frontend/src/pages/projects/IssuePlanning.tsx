import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { Notice } from '../../components/feedback'
import { Button, Card } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject, type IssueDetail } from '../../lib/projects'
import { useIssues } from './useIssues'
import './planning.css'

const today = () => new Date().toLocaleDateString('en-CA')

const hoursText = (minutes: number) => `${(minutes / 60).toLocaleString('es-PE', { maximumFractionDigits: 2 })} h`

/** Selector de incidencia del proyecto por número (para dependencias). */
export function IssuePicker({ value, onChange, exclude, label }: { value: string; onChange: (v: string) => void; exclude?: number[]; label: string }) {
  const { project } = useProject()
  const { issues } = useIssues(project.key)
  return (
    <select className="in" aria-label={label} value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">{label}…</option>
      {(issues ?? []).filter((i) => !exclude?.includes(i.number)).sort((a, b) => a.number - b.number).map((i) => <option key={i.id} value={i.number}>{i.key} · {i.title}</option>)}
    </select>
  )
}

/** Ficha · Dependencias: bloqueada por / bloquea a, con aviso si alguna que la bloquea sigue abierta (S6-2). */
export function IssueDependencies({ issue, canEdit, onChanged }: { issue: IssueDetail; canEdit: boolean; onChanged: (message: string) => Promise<void> }) {
  const { project } = useProject()
  const [side, setSide] = useState<'blocked_by' | 'blocks'>('blocked_by')
  const [other, setOther] = useState('')
  const [error, setError] = useState<string | null>(null)
  const open = issue.blocked_by.filter((d) => !d.done)

  const add = async () => {
    setError(null)
    const body = side === 'blocked_by' ? { blocker: Number(other), blocked: issue.number } : { blocker: issue.number, blocked: Number(other) }
    try {
      const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/dependencias`, body)
      setOther('')
      await onChanged(data.message)
    } catch (e) {
      setError(readError(e).message)
    }
  }
  const remove = async (id: number) => {
    try {
      const { data } = await api.delete<{ message: string }>(`/proyectos/${project.key}/dependencias/${id}`)
      await onChanged(data.message)
    } catch (e) {
      setError(readError(e).message)
    }
  }
  const list = (items: IssueDetail['blocks']) =>
    items.length === 0 ? <span className="muted" style={{ fontSize: 13 }}>Ninguna</span> : items.map((d) => (
      <div key={d.dependency_id} style={{ display: 'flex', gap: 6, alignItems: 'center', fontSize: 13.5 }}>
        <Link to={`/proyectos/${project.key}/incidencias/${d.number}`} style={{ textDecoration: d.done ? 'line-through' : undefined }}>{d.key}</Link>
        <span style={{ flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={d.title}>{d.title}</span>
        <span className="muted" style={{ fontSize: 12 }}>{d.status}</span>
        {canEdit && <button type="button" className="tb" style={{ padding: 0, fontSize: 12 }} aria-label={`Quitar dependencia con ${d.key}`} onClick={() => void remove(d.dependency_id)}>Quitar</button>}
      </div>
    ))

  return (
    <Card title="Dependencias">
      {open.length > 0 && <div className="dep-warn">Está bloqueada por {open.map((d) => d.key).join(', ')} (abierta{open.length > 1 ? 's' : ''}).{project.block_closing_blocked ? ' No se puede cerrar hasta que termine.' : ''}</div>}
      <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}><b style={{ fontSize: 13 }}>Bloqueada por</b>{list(issue.blocked_by)}</div>
      <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}><b style={{ fontSize: 13 }}>Bloquea a</b>{list(issue.blocks)}</div>
      {canEdit && (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          <select className="in" style={{ width: 'auto' }} aria-label="Tipo de dependencia" value={side} onChange={(e) => setSide(e.target.value as typeof side)}>
            <option value="blocked_by">Bloqueada por</option>
            <option value="blocks">Bloquea a</option>
          </select>
          <div style={{ flex: 1, minWidth: 160 }}><IssuePicker label="Incidencia" value={other} onChange={setOther} exclude={[issue.number]} /></div>
          <Button small disabled={!other} onClick={() => void add()}>Agregar</Button>
        </div>
      )}
      {error && <Notice>{error}</Notice>}
    </Card>
  )
}

/** Ficha · Tiempo: total registrado, temporizador y registro a mano (S6-3). */
export function IssueTime({ issue, onChanged }: { issue: IssueDetail; onChanged: (message: string) => Promise<void> }) {
  const { project } = useProject()
  const [form, setForm] = useState({ worked_on: today(), hours: '', note: '' })
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [startedAt, setStartedAt] = useState<number | null>(null)
  const [now, setNow] = useState(0)

  useEffect(() => {
    if (!issue.time.mine_running) return
    api.get<{ data: { timer: { started_at: string; issue: { number: number; project: string } } | null } }>('/tiempo').then(({ data }) => {
      const t = data.data.timer
      if (t && t.issue.project === project.key && t.issue.number === issue.number) setStartedAt(new Date(t.started_at).getTime())
    }).catch(() => undefined)
    const id = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(id)
  }, [issue.time.mine_running, issue.number, project.key])

  const run = async (fn: () => Promise<{ data: { message: string } }>) => {
    setBusy(true)
    setError(null)
    try {
      const { data } = await fn()
      await onChanged(data.message)
      return true
    } catch (e) {
      setError(readError(e).message)
      return false
    } finally {
      setBusy(false)
    }
  }
  const elapsed = startedAt && now ? Math.max(0, Math.floor((now - startedAt) / 1000)) : 0
  const clock = `${String(Math.floor(elapsed / 3600)).padStart(2, '0')}:${String(Math.floor((elapsed % 3600) / 60)).padStart(2, '0')}:${String(elapsed % 60).padStart(2, '0')}`

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
      <div style={{ display: 'flex', gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
        <div><div className="muted" style={{ fontSize: 12 }}>Registrado en total</div><b style={{ fontSize: 20 }}>{hoursText(issue.time.minutes)}</b>{issue.estimate_hours != null && <span className="muted"> de {issue.estimate_hours} h estimadas</span>}</div>
        <span style={{ flex: 1 }} />
        {issue.time.can_log && project.status !== 'archivado' && (issue.time.mine_running ? (
          <Button variant="primary" disabled={busy} onClick={() => void run(() => api.delete('/tiempo/temporizador')).then(() => setStartedAt(null))}>Detener temporizador {startedAt ? `(${clock})` : ''}</Button>
        ) : (
          <Button variant="primary" disabled={busy} onClick={() => void run(() => api.post('/tiempo/temporizador', { project: project.key, issue: issue.number }))}>Iniciar temporizador</Button>
        ))}
      </div>
      {issue.time.can_log && project.status !== 'archivado' ? (
        <form style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }} onSubmit={(e) => { e.preventDefault(); void run(() => api.post('/tiempo', { project: project.key, issue: issue.number, worked_on: form.worked_on, hours: Number(form.hours.replace(',', '.')), note: form.note.trim() || null })).then((ok) => ok && setForm({ ...form, hours: '', note: '' })) }}>
          <label className="fl" style={{ flex: '0 0 150px' }}>Día<input className="in" type="date" max={today()} value={form.worked_on} onChange={(e) => setForm({ ...form, worked_on: e.target.value })} /></label>
          <label className="fl" style={{ flex: '0 0 90px' }}>Horas<input className="in" inputMode="decimal" placeholder="1,5" value={form.hours} onChange={(e) => setForm({ ...form, hours: e.target.value })} /></label>
          <label className="fl" style={{ flex: '1 1 180px' }}>Nota<input className="in" maxLength={255} value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })} /></label>
          <Button type="submit" disabled={busy || !form.hours}>Registrar</Button>
        </form>
      ) : <p className="muted" style={{ margin: 0, fontSize: 13 }}>Tu rol no registra horas en este proyecto.</p>}
      <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Puedes corregir tus horas hasta 7 días después en <Link to="/tiempo">Tiempo</Link>.</p>
      {error && <Notice>{error}</Notice>}
    </div>
  )
}
