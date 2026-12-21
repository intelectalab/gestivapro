import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Notice } from '../../components/feedback'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'

/**
 * S49 (IAJ-02) · Análisis con IA › Perfiles y programación: cada perfil de la organización corre en este proyecto a mano,
 * cada día o una vez por semana (hora de Lima). Muestra qué IA se saltan aquí por ser la del programador y cómo le fue la
 * última vez («No iniciada por tope» si no cabía en el tope del proyecto). Lo cambia quien administra el proyecto.
 */
type Row = {
  profile: { id: number; name: string; kind: string; kind_label: string; mode: string; preset: string | null }
  frequency: 'manual' | 'diaria' | 'semanal'; weekday: number | null; time: string; next_run_at: string | null; last_run_at: string | null
  last_status: 'iniciada' | 'sin_cambios' | 'tope' | 'ventana' | 'error' | null; last_message: string | null; last_verification_id: number | null
  skipped: { name: string; reason: string }[]; short: boolean; problem: string | null
}
type Data = { rows: Row[]; can_edit: boolean; paused: boolean; timezone: string }

const DAYS = ['', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo']
const LAST: Record<string, [string, 'ok' | 'alta' | 'crit']> = { iniciada: ['Iniciada', 'ok'], sin_cambios: ['Nada nuevo que revisar', 'ok'], tope: ['No iniciada por tope', 'alta'], ventana: ['No iniciada: se acabó la ventana nocturna', 'alta'], error: ['No se pudo correr', 'crit'] }
const when = (iso: string) => new Date(iso).toLocaleString('es-PE', { timeZone: 'America/Lima', weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })

export function AiSchedulePanel({ projectKey, onStarted }: { projectKey: string; onStarted: (message: string, id: number) => Promise<void> | void }) {
  const page = useApi<Data>(`/proyectos/${projectKey}/perfiles-ia`)
  const d = page.data
  return (
    <Card title="Perfiles y programación">
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
        Elige cuándo corre cada perfil en este proyecto (hora de Lima). Antes de cada corrida se estima: si no cabe en el tope de IA del proyecto, no arranca y se avisa al líder. Los perfiles se editan en <Link to="/perfiles-ia">Perfiles de evaluación</Link>.
      </p>
      {d?.paused && <Notice tone="info">El proyecto está en pausa: las corridas programadas no arrancan hasta que vuelva a estar activo.</Notice>}
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <div className="sp-list">
          {d.rows.map((r) => <ScheduleRow key={r.profile.id} row={r} projectKey={projectKey} canEdit={d.can_edit} onSaved={() => void page.reload()} onStarted={onStarted} />)}
        </div>
      )}
    </Card>
  )
}

function ScheduleRow({ row, projectKey, canEdit, onSaved, onStarted }: { row: Row; projectKey: string; canEdit: boolean; onSaved: () => void; onStarted: (m: string, id: number) => Promise<void> | void }) {
  const [v, setV] = useState({ frequency: row.frequency, weekday: row.weekday ?? 1, time: row.time })
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  const changed = v.frequency !== row.frequency || (v.frequency === 'semanal' && v.weekday !== row.weekday) || (v.frequency !== 'manual' && v.time !== row.time)

  async function save() {
    setBusy(true); setMsg(null)
    try {
      const r = await api.put<{ message: string }>(`/proyectos/${projectKey}/perfiles-ia/${row.profile.id}`, { frequency: v.frequency, weekday: v.frequency === 'semanal' ? v.weekday : null, time: v.time })
      setMsg({ ok: true, text: r.data.message }); onSaved()
    } catch (e) { setMsg({ ok: false, text: readError(e).message }) } finally { setBusy(false) }
  }
  async function runNow() {
    setBusy(true); setMsg(null)
    try {
      const r = await api.post<{ data: { id: number }; message: string }>(`/proyectos/${projectKey}/perfiles-ia/${row.profile.id}/correr`)
      onSaved(); await onStarted(r.data.message, r.data.data.id)
    } catch (e) { setMsg({ ok: false, text: readError(e).message }); onSaved() } finally { setBusy(false) }
  }

  return (
    <div className="sp-row">
      <div className="sp-head">
        <b>{row.profile.name}</b>
        <Chip tone="gris">{row.profile.kind_label}</Chip>
        {row.profile.mode === 'paralelo' && <Chip tone="gris">En paralelo</Chip>}
        {row.short && <Chip tone="alta">Revisión no independiente</Chip>}
      </div>
      {row.skipped.length > 0 && <span className="muted sp-note">Aquí se salta {row.skipped.map((s) => s.name).join(', ')}: es la misma IA con la que programa el equipo.</span>}
      {row.problem && <span className="as-over sp-note">{row.problem}</span>}
      <div className="sp-controls">
        <select className="in" aria-label={`Cuándo corre ${row.profile.name}`} value={v.frequency} disabled={!canEdit} onChange={(e) => setV({ ...v, frequency: e.target.value as Row['frequency'] })}>
          <option value="manual">A mano</option><option value="diaria">Cada día</option><option value="semanal">Cada semana</option>
        </select>
        {v.frequency === 'semanal' && (
          <select className="in" aria-label="Día de la semana" value={v.weekday} disabled={!canEdit} onChange={(e) => setV({ ...v, weekday: Number(e.target.value) })}>
            {DAYS.slice(1).map((day, i) => <option key={day} value={i + 1}>{day}</option>)}
          </select>
        )}
        {v.frequency !== 'manual' && <input className="in" type="time" aria-label="Hora" value={v.time} disabled={!canEdit} onChange={(e) => setV({ ...v, time: e.target.value })} />}
        {canEdit && changed && <Button small onClick={() => void save()} disabled={busy}>Guardar</Button>}
        {canEdit && <Button small variant="primary" onClick={() => void runNow()} disabled={busy || !!row.problem}>{busy ? 'Un momento…' : 'Correr ahora'}</Button>}
      </div>
      <span className="muted sp-note">
        {row.next_run_at ? `Próxima: ${when(row.next_run_at)}` : 'Corre solo cuando alguien la lanza.'}
        {row.last_run_at && <> · Última: {when(row.last_run_at)} </>}
        {row.last_status && <Chip tone={LAST[row.last_status][1]}>{LAST[row.last_status][0]}</Chip>}
      </span>
      {row.last_message && row.last_status !== 'iniciada' && <span className="muted sp-note">{row.last_message}</span>}
      {msg && <Notice tone={msg.ok ? 'ok' : undefined}>{msg.text}</Notice>}
    </div>
  )
}
