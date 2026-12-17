import { useState } from 'react'
import { Link, useParams } from 'react-router'
import { LoadState, Notice, Toast } from '../components/feedback'
import { Markdown } from '../components/Markdown'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../components/ui'
import { AppShell } from '../layout/AppShell'
import { api, readError } from '../lib/api'
import { useApi } from '../lib/useApi'
import { openHelp } from './openHelp'
import './help.css'

/**
 * S48 (AYU-03) · Consultas a una persona: «Mis consultas» para quien pregunta, la bandeja para los responsables de
 * consultas (pendientes, respondidas y cerradas, con el tiempo de espera) y la lista «Artículos por escribir».
 */
type Row = { id: number; subject: string; status: 'pendiente' | 'respondida' | 'cerrada'; status_label: string; missing_help: boolean; by: string | null; project: string | null; screen: string | null; screen_path: string | null; created_at: string | null; answered_at: string | null; waiting_hours: number | null }
type List = { rows: Row[]; responder: boolean; counts: Record<string, number> | null }
type Detail = Row & { messages: { id: number; kind: 'pregunta' | 'respuesta' | 'ayuda'; body: string; by: string | null; at: string | null }[]; can: { answer: boolean; ask: boolean } }
type Missing = { id: number; subject: string; screen: string | null; at: string | null; question: string | null; draft: string | null }

const TONE: Record<string, ChipTone> = { pendiente: 'media', respondida: 'ok', cerrada: 'gris' }
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '')
const waited = (h: number | null) => (h === null ? '' : h < 1 ? 'hace menos de 1 hora' : h < 48 ? `hace ${h} ${h === 1 ? 'hora' : 'horas'}` : `hace ${Math.floor(h / 24)} días`)
const TABS = [['mias', 'Mis consultas'], ['bandeja', 'Bandeja'], ['faltan', 'Artículos por escribir']] as const

export function QueriesPage() {
  const [tab, setTab] = useState<(typeof TABS)[number][0]>('mias')
  const mine = useApi<List>('/ayuda/consultas')
  const responder = !!mine.data?.responder
  return (
    <AppShell crumb="Proyectos › Ayuda" title="Consultas">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Las consultas que enviaste a una persona y sus respuestas. Para una duda nueva usa el botón «Consultas» de arriba.</p>
      <div className="qf" role="group" aria-label="Secciones de consultas">
        {TABS.filter(([k]) => k === 'mias' || responder).map(([k, label]) => <button key={k} type="button" className={`btn s${tab === k ? ' on' : ''}`} aria-pressed={tab === k} onClick={() => setTab(k)}>{label}</button>)}
        <Button small onClick={() => openHelp()}>Nueva consulta</Button>
      </div>
      {tab === 'mias' && <QueryList page={mine} empty="Todavía no enviaste consultas a una persona." />}
      {tab === 'bandeja' && responder && <Inbox />}
      {tab === 'faltan' && responder && <MissingList />}
    </AppShell>
  )
}

function Inbox() {
  const [state, setState] = useState('')
  const page = useApi<List>(`/ayuda/consultas?bandeja=1${state ? `&estado=${state}` : ''}`)
  const c = page.data?.counts ?? {}
  return (
    <>
      <div className="qf" role="group" aria-label="Filtrar la bandeja">
        {[['', 'Todas'], ['pendiente', `Pendientes (${c.pendiente ?? 0})`], ['respondida', `Respondidas (${c.respondida ?? 0})`], ['cerrada', `Cerradas (${c.cerrada ?? 0})`]].map(([k, label]) => (
          <button key={k} type="button" className={`btn s${state === k ? ' on' : ''}`} aria-pressed={state === k} onClick={() => setState(k)}>{label}</button>
        ))}
      </div>
      <QueryList page={page} inbox empty="No hay consultas con este filtro." />
    </>
  )
}

function QueryList({ page, inbox, empty }: { page: ReturnType<typeof useApi<List>>; inbox?: boolean; empty: string }) {
  if (!page.data) return <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} />
  if (page.data.rows.length === 0) return <Card><EmptyState title={empty} /></Card>
  return (
    <Card>
      <ul className="hq-list">
        {page.data.rows.map((r) => (
          <li key={r.id}>
            <Link to={`/consultas/${r.id}`}><b>{r.subject}</b></Link>
            <span className="hq-meta">
              <Chip tone={TONE[r.status]}>{r.status_label}</Chip>
              {r.missing_help && <Chip tone="lila">Falta en la ayuda</Chip>}
              {inbox && r.by && <span>{r.by}</span>}
              {r.project && <span>{r.project}</span>}
              {r.screen && <span>en «{r.screen}»</span>}
              <span className="muted">{r.status === 'pendiente' ? `esperando ${waited(r.waiting_hours)}` : when(r.answered_at ?? r.created_at)}</span>
            </span>
          </li>
        ))}
      </ul>
    </Card>
  )
}

function MissingList() {
  const page = useApi<Missing[]>('/ayuda/articulos-por-escribir')
  if (!page.data) return <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} />
  if (page.data.length === 0) return <Card><EmptyState title="No hay artículos por escribir">Al responder una consulta, marca «Falta en la ayuda» y aparece aquí con la pregunta y tu respuesta como borrador.</EmptyState></Card>
  return (
    <Card title="Artículos por escribir">
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>Preguntas que la ayuda no respondía. La respuesta que se dio sirve de borrador para el artículo nuevo (se escribe en el Centro de ayuda, HLP-09).</p>
      <ul className="hq-list">
        {page.data.map((m) => (
          <li key={m.id}>
            <Link to={`/consultas/${m.id}`}><b>{m.subject}</b></Link>
            {m.screen && <span className="muted">Pantalla: {m.screen}</span>}
            {m.draft && <details><summary>Borrador (la respuesta dada)</summary><Markdown text={m.draft} /></details>}
          </li>
        ))}
      </ul>
    </Card>
  )
}

export function QueryPage() {
  const { id } = useParams()
  const page = useApi<Detail>(`/ayuda/consultas/${id}`)
  const [body, setBody] = useState('')
  const [missing, setMissing] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const d = page.data

  async function post(url: string, payload: object) {
    setBusy(true); setError(null)
    try { setToast((await api.post<{ message: string }>(url, payload)).data.message); setBody(''); setMissing(false); await page.reload() } catch (e) { setError(readError(e).message) } finally { setBusy(false) }
  }

  return (
    <AppShell crumb="Proyectos › Ayuda › Consultas" title="Consulta">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}><Link to="/consultas">Consultas</Link> › {d?.subject ?? '…'}</p>
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <Card title={d.subject}>
          <div className="hq-meta">
            <Chip tone={TONE[d.status]}>{d.status_label}</Chip>
            {d.missing_help && <Chip tone="lila">Falta en la ayuda</Chip>}
            {d.by && <span>Pregunta de {d.by}</span>}
            {d.project && <span>Proyecto {d.project}</span>}
            {d.screen && <span>Pantalla: {d.screen_path ? <Link to={d.screen_path}>{d.screen}</Link> : d.screen}</span>}
          </div>
          <div className="hq-thread">
            {d.messages.map((m) => (
              <article key={m.id} className={`hq-msg ${m.kind}`}>
                <header><b>{m.kind === 'ayuda' ? 'Lo que dijo la ayuda antes' : m.kind === 'respuesta' ? `Respuesta de ${m.by ?? 'un responsable'}` : `Pregunta de ${m.by ?? 'la persona'}`}</b> <span className="muted">{when(m.at)}</span></header>
                {m.kind === 'ayuda' ? <pre className="hq-pre">{m.body}</pre> : <Markdown text={m.body} />}
              </article>
            ))}
          </div>
          {d.status !== 'cerrada' || d.can.ask ? (
            <form className="hq-reply" onSubmit={(e) => { e.preventDefault(); void post(`/ayuda/consultas/${d.id}/mensajes`, { body, missing_help: missing }) }}>
              <label htmlFor="hq-body"><b>{d.can.answer && !d.can.ask ? 'Tu respuesta' : 'Repreguntar en el mismo hilo'}</b></label>
              <textarea id="hq-body" className="in" rows={4} maxLength={6000} value={body} onChange={(e) => setBody(e.target.value)} />
              {d.can.answer && !d.can.ask && <label className="hq-check"><input type="checkbox" checked={missing} onChange={(e) => setMissing(e.target.checked)} /> Falta en la ayuda (pasa a «Artículos por escribir»)</label>}
              <div className="hq-actions">
                {d.status !== 'cerrada' && <Button type="button" disabled={busy} onClick={() => void post(`/ayuda/consultas/${d.id}/cerrar`, {})}>Cerrar la consulta</Button>}
                <Button variant="primary" type="submit" disabled={busy || body.trim().length < 2}>{d.can.answer && !d.can.ask ? 'Responder' : 'Enviar'}</Button>
              </div>
            </form>
          ) : null}
          {error && <Notice>{error}</Notice>}
        </Card>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

/** Configuración › General: quiénes responden las consultas (vacío = los administradores). */
export function HelpRespondersCard() {
  const page = useApi<{ responders: number[]; members: { id: number; name: string; email: string }[] }>('/org/consultas/responsables')
  const [picked, setPicked] = useState<number[] | null>(null)
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  const current = picked ?? page.data?.responders ?? []
  async function save() {
    setMsg(null)
    try { setMsg({ ok: true, text: (await api.put<{ message: string }>('/org/consultas/responsables', { responders: current })).data.message }); await page.reload(); setPicked(null) } catch (e) { setMsg({ ok: false, text: readError(e).message }) }
  }
  return (
    <Card title="Consultas a una persona">
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Quiénes reciben y responden las consultas que la ayuda no resuelve. Si no eliges a nadie, responden los administradores de la organización.</p>
      {!page.data ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <fieldset className="hq-picker">
            <legend className="sr-only">Responsables de consultas</legend>
            {page.data.members.map((m) => (
              <label key={m.id}><input type="checkbox" checked={current.includes(m.id)} onChange={(e) => setPicked(e.target.checked ? [...current, m.id] : current.filter((x) => x !== m.id))} /> {m.name} <span className="muted">{m.email}</span></label>
            ))}
          </fieldset>
          <div><Button onClick={() => void save()}>Guardar responsables</Button></div>
          {msg && <Notice tone={msg.ok ? 'ok' : undefined}>{msg.text}</Notice>}
        </>
      )}
    </Card>
  )
}
