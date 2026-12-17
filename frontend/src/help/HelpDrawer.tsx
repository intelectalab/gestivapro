import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Link, useLocation } from 'react-router'
import { LifeBuoy } from 'lucide-react'
import { Notice, SidePanel } from '../components/feedback'
import { Markdown } from '../components/Markdown'
import { Button } from '../components/ui'
import { api, readError } from '../lib/api'
import { useSession } from '../lib/session'
import { visibleArticles, type HelpArticle } from './articles'
import { OPEN_HELP } from './openHelp'
import { rankArticles } from './rank'
import '../components/AiChatDrawer.css'

/**
 * S48 (AYU-01, AYU-03) · Botón «Consultas» de la barra superior, para todos. Tres niveles (RN-239):
 *  1. Sin IA: los 3 artículos del Centro de ayuda que más se parecen a la pregunta.
 *  2. Con la IA del asistente encendida: «Preguntar a la ayuda» responde solo con esos artículos y cita de dónde sale.
 *  3. «Preguntar a una persona»: la consulta va a los responsables; la respuesta llega por la campana y por correo.
 * Se abre también desde «¿Tienes otra duda?» de cada artículo (evento tf:consultas).
 */
type Turn = { role: 'user' | 'assistant'; content: string; sources?: { kind?: string; ref: string; title: string }[]; person?: boolean }
type Answer = { answer: string; found: boolean; sources: { kind: string; ref: string; title: string }[]; suggest_person: boolean }

const projectKeyOf = (pathname: string) => pathname.match(/^\/proyectos\/(?!plantillas(?:\/|$))([^/]+)/)?.[1]

export function HelpDrawer() {
  const { me } = useSession()
  const { pathname } = useLocation()
  const [open, setOpen] = useState(false)
  const [question, setQuestion] = useState('')
  const [asked, setAsked] = useState('')
  const [articles, setArticles] = useState<HelpArticle[]>([])
  const [turns, setTurns] = useState<Turn[]>([])
  const [ai, setAi] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [person, setPerson] = useState<string | null>(null)
  const [sent, setSent] = useState<{ id: number; message: string } | null>(null)
  const inputRef = useRef<HTMLTextAreaElement>(null)

  useEffect(() => {
    const onOpen = (e: Event) => {
      const q = (e as CustomEvent<{ question?: string }>).detail?.question ?? ''
      setOpen(true)
      if (q) setQuestion(q)
    }
    window.addEventListener(OPEN_HELP, onOpen)
    return () => window.removeEventListener(OPEN_HELP, onOpen)
  }, [])
  useEffect(() => {
    if (!open || ai !== null) return
    api.get<{ data: { ai: boolean } }>('/ayuda/estado').then(({ data }) => setAi(data.data.ai)).catch(() => setAi(false))
  }, [open, ai])
  useEffect(() => { if (open) inputRef.current?.focus() }, [open])

  if (!me?.organization) return null
  const screenTitle = typeof document !== 'undefined' ? document.querySelector('.tf-top h1')?.textContent ?? '' : ''

  function search(e?: FormEvent) {
    e?.preventDefault()
    const q = question.trim()
    if (q.length < 3) return
    setAsked(q)
    setArticles(rankArticles(visibleArticles(me), q))
    setTurns([{ role: 'user', content: q }])
    setError(null); setPerson(null); setSent(null)
  }

  async function askAi(followUp?: string) {
    const history: Turn[] = followUp ? [...turns, { role: 'user', content: followUp }] : turns
    setBusy(true); setError(null)
    try {
      const { data } = await api.post<{ data: Answer }>('/ayuda/consulta', {
        messages: history.map((t) => ({ role: t.role, content: t.content.slice(0, 2000) })).slice(-12),
        slugs: articles.map((a) => a.slug), screen: { path: pathname, title: screenTitle }, project_key: projectKeyOf(pathname),
      })
      setTurns([...history, { role: 'assistant', content: data.data.answer, sources: data.data.sources, person: data.data.suggest_person }])
      setQuestion('')
    } catch (err) { setError(readError(err).message) } finally { setBusy(false) }
  }

  async function sendToPerson() {
    if (!person || person.trim().length < 5) return
    setBusy(true); setError(null)
    try {
      const { data } = await api.post<{ data: { id: number }; message: string }>('/ayuda/consultas', {
        question: person.trim(), conversation: turns.slice(-12).map((t) => ({ role: t.role, content: t.content.slice(0, 4000) })),
        screen: { path: pathname, title: screenTitle }, project_key: projectKeyOf(pathname),
      })
      setSent({ id: data.data.id, message: data.message }); setPerson(null)
    } catch (err) { setError(readError(err).message) } finally { setBusy(false) }
  }

  const reset = () => { setQuestion(''); setAsked(''); setArticles([]); setTurns([]); setError(null); setPerson(null); setSent(null) }
  const aiTurns = turns.filter((t) => t.role === 'assistant').length

  return (
    <>
      <button type="button" className="btn ai-chat-btn" aria-label="Consultas" title="Consultas: ayuda y preguntas" aria-haspopup="dialog" onClick={() => setOpen(true)}>
        <LifeBuoy size={17} aria-hidden="true" />
        <span className="ai-chat-btn-label">Consultas</span>
      </button>
      <SidePanel title="Consultas" open={open} onClose={() => setOpen(false)}
        footer={!person && !sent ? (
          <form className="ai-chat-form" onSubmit={(e) => { if (aiTurns > 0 && ai) { e.preventDefault(); const q = question.trim(); if (q) void askAi(q) } else search(e) }}>
            <label className="sr-only" htmlFor="help-q">Tu consulta</label>
            <textarea id="help-q" ref={inputRef} className="in" rows={3} maxLength={2000} value={question} onChange={(e) => setQuestion(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); e.currentTarget.form?.requestSubmit() } }}
              placeholder={aiTurns > 0 ? 'Sigue preguntando sobre lo mismo…' : 'Escribe tu duda, por ejemplo: ¿cómo importo un kit?'} />
            <div className="ai-chat-form-row">
              {turns.length > 0 && <Button small type="button" disabled={busy} onClick={reset}>Empezar de nuevo</Button>}
              <Button small variant="primary" type="submit" disabled={busy || question.trim().length < 3}>{busy ? 'Esperando…' : aiTurns > 0 ? 'Preguntar' : 'Buscar en la ayuda'}</Button>
            </div>
          </form>
        ) : undefined}
      >
        <p className="muted ai-chat-intro">Busca en el Centro de ayuda{ai ? ', pregunta a la ayuda con IA' : ''} o pregunta a una persona. <Link to="/consultas" onClick={() => setOpen(false)}>Mis consultas</Link></p>
        {asked && (
          <section className="help-articles" aria-label="Artículos que pueden servir">
            <h3>Artículos que pueden servir</h3>
            {articles.length === 0 ? <p className="muted">Ningún artículo se parece a tu pregunta.</p> : (
              <ul>{articles.map((a) => <li key={a.slug}><Link to={`/ayuda/${a.slug}?desde=${encodeURIComponent(pathname)}`} onClick={() => setOpen(false)}>{a.title}</Link><span className="muted">{a.intro.slice(0, 140)}{a.intro.length > 140 ? '…' : ''}</span></li>)}</ul>
            )}
          </section>
        )}
        <div className="ai-chat-list" aria-live="polite">
          {turns.filter((t) => t.role === 'assistant').map((t, i) => (
            <div key={i} className="ai-chat-msg assistant">
              <Markdown text={t.content} />
              {t.sources && t.sources.length > 0 && <p className="muted help-source">Fuente: {t.sources.map((s, k) => <span key={s.ref}>{k > 0 && ', '}<Link to={s.kind === 'pantalla' ? s.ref : `/ayuda/${s.ref}`} onClick={() => setOpen(false)}>{s.title}</Link></span>)}</p>}
            </div>
          ))}
        </div>
        {asked && !sent && (
          <div className="help-next">
            {ai && aiTurns === 0 && <Button small variant="primary" disabled={busy} onClick={() => void askAi()}>{busy ? 'Esperando…' : 'Preguntar a la ayuda'}</Button>}
            {ai === false && <span className="muted">La ayuda con IA está apagada.</span>}
            {person === null && <Button small disabled={busy} onClick={() => setPerson(asked)}>Preguntar a una persona</Button>}
          </div>
        )}
        {person !== null && (
          <form className="help-person" onSubmit={(e) => { e.preventDefault(); void sendToPerson() }}>
            <label htmlFor="help-person"><b>Tu consulta para una persona</b> <span className="muted">(van también la pantalla y lo que dijo la ayuda)</span></label>
            <textarea id="help-person" className="in" rows={4} maxLength={4000} value={person} onChange={(e) => setPerson(e.target.value)} />
            <div className="ai-chat-form-row">
              <Button small type="button" onClick={() => setPerson(null)}>Cancelar</Button>
              <Button small variant="primary" type="submit" disabled={busy || person.trim().length < 5}>Enviar</Button>
            </div>
          </form>
        )}
        {sent && <Notice tone="ok">{sent.message} <Link to={`/consultas/${sent.id}`} onClick={() => setOpen(false)}>Ver la consulta</Link></Notice>}
        {error && <Notice>{error}</Notice>}
      </SidePanel>
    </>
  )
}
