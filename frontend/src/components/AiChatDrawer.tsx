import { useCallback, useEffect, useRef, useState, useSyncExternalStore, type FormEvent, type KeyboardEvent } from 'react'
import { useLocation } from 'react-router'
import { Sparkles } from 'lucide-react'
import { api, readError } from '../lib/api'
import { useSession } from '../lib/session'
import { Notice, SidePanel } from './feedback'
import { Markdown } from './Markdown'
import { Button } from './ui'
import './AiChatDrawer.css'

/**
 * S38 · Asistente IA de la barra superior: preguntas libres sobre el código y la seguridad del proyecto.
 * Solo aparece si la organización lo permite a esta persona y la IA está lista (GET /ia/estado); si esa
 * consulta falla, no se muestra nada. La conversación se guarda en memoria mientras la aplicación está
 * abierta (no se pierde al cambiar de pantalla) y se borra al recargar.
 */

type Estado = { allowed: boolean; ready: boolean; provider: string | null; model: string | null }
type Message = { role: 'user' | 'assistant'; content: string; provider?: string | null; model?: string | null }

/** Lo que acepta la API: hasta 20 mensajes y 8000 caracteres por mensaje. */
const MAX_MESSAGES = 20
const MAX_CHARS = 8000

type Store = { key: string; estado: Estado | null; messages: Message[] }
let store: Store = { key: '', estado: null, messages: [] }
const listeners = new Set<() => void>()
const emit = (patch: Partial<Store>) => {
  store = { ...store, ...patch }
  listeners.forEach((l) => l())
}

/** Se pide una vez por persona y organización. */
function load(key: string) {
  if (!key || store.key === key) return
  emit({ key, estado: null, messages: [] })
  api
    .get<{ data: Estado }>('/ia/estado')
    .then(({ data }) => store.key === key && emit({ estado: data.data }))
    .catch(() => {})
}

function useChatStore(key: string): Store {
  useEffect(() => load(key), [key])
  return useSyncExternalStore(
    (cb) => {
      listeners.add(cb)
      return () => listeners.delete(cb)
    },
    () => store,
  )
}

/** Clave del proyecto de la pantalla actual (/proyectos/PCL/…), si la hay. */
function projectKeyOf(pathname: string): string | undefined {
  return pathname.match(/^\/proyectos\/(?!plantillas(?:\/|$))([^/]+)/)?.[1]
}

export function AiChatDrawer() {
  const { me } = useSession()
  const key = me ? `${me.user.id}:${me.organization?.id ?? ''}` : ''
  const { estado, messages } = useChatStore(key)
  const { pathname } = useLocation()
  const projectKey = projectKeyOf(pathname)
  const [open, setOpen] = useState(false)
  const [input, setInput] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [copied, setCopied] = useState<number | null>(null)
  const inputRef = useRef<HTMLTextAreaElement>(null)
  const endRef = useRef<HTMLDivElement>(null)
  const close = useCallback(() => setOpen(false), [])

  // Al abrir, el cursor va al cuadro de texto (el panel enfoca primero su botón de cerrar).
  useEffect(() => {
    if (open) inputRef.current?.focus()
  }, [open])

  // Solo cuando llega un mensaje nuevo: no se mueve el foco, así se puede seleccionar y copiar texto.
  useEffect(() => {
    if (open) endRef.current?.scrollIntoView?.({ block: 'end' })
  }, [open, messages.length, busy])

  if (!estado?.allowed || !estado.ready) return null

  const tooLong = input.length > MAX_CHARS
  const lastAssistant = [...messages].reverse().find((m) => m.role === 'assistant')
  const provider = lastAssistant?.provider ?? estado.provider
  const model = lastAssistant?.model ?? estado.model

  async function send(e?: FormEvent) {
    e?.preventDefault()
    const text = input.trim()
    if (!text || busy) return
    if (text.length > MAX_CHARS) {
      setError(`El mensaje tiene ${text.length.toLocaleString('es-PE')} caracteres y el máximo es ${MAX_CHARS.toLocaleString('es-PE')}. Acórtalo o divídelo en dos.`)
      return
    }
    const before = store.messages
    const history: Message[] = [...before, { role: 'user', content: text }]
    emit({ messages: history })
    setInput('')
    setError(null)
    setBusy(true)
    inputRef.current?.focus()
    // Se mandan los últimos 20, empezando por una pregunta, y cada uno recortado al máximo que acepta la API.
    let last = history.slice(-MAX_MESSAGES)
    while (last.length > 1 && last[0].role !== 'user') last = last.slice(1)
    try {
      const { data } = await api.post<{ data: { reply: string; provider: string | null; model: string | null } }>('/ia/chat', {
        messages: last.map((m) => ({ role: m.role, content: m.content.slice(0, MAX_CHARS) })),
        ...(projectKey ? { project_key: projectKey } : {}),
      })
      if (store.key === key) emit({ messages: [...history, { role: 'assistant', content: data.data.reply, provider: data.data.provider, model: data.data.model }] })
    } catch (err) {
      // Se devuelve la pregunta al cuadro para no perderla.
      if (store.key === key) emit({ messages: before })
      setInput((current) => current || text)
      setError(readError(err).message)
    } finally {
      setBusy(false)
    }
  }

  function onKeyDown(e: KeyboardEvent<HTMLTextAreaElement>) {
    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
      e.preventDefault()
      void send()
    }
  }

  function copy(text: string, index: number) {
    Promise.resolve()
      .then(() => navigator.clipboard.writeText(text))
      .then(() => {
        setCopied(index)
        setTimeout(() => setCopied((c) => (c === index ? null : c)), 2000)
      })
      .catch(() => setError('No se pudo copiar. Selecciona el texto y cópialo a mano.'))
  }

  return (
    <>
      <button type="button" className="btn ai-chat-btn" aria-label="Asistente IA" title="Asistente IA" aria-haspopup="dialog" onClick={() => setOpen(true)}>
        <Sparkles size={17} aria-hidden="true" />
        <span className="ai-chat-btn-label">Asistente IA</span>
      </button>
      <SidePanel
        title="Asistente IA"
        open={open}
        onClose={close}
        footer={
          <form className="ai-chat-form" onSubmit={(e) => void send(e)}>
            <label className="sr-only" htmlFor="ai-chat-input">Tu pregunta</label>
            <textarea
              id="ai-chat-input"
              ref={inputRef}
              className="in"
              rows={3}
              value={input}
              onChange={(e) => setInput(e.target.value)}
              onKeyDown={onKeyDown}
              placeholder="Escribe tu pregunta. Enter envía; Mayús + Enter, salto de línea."
              aria-invalid={tooLong || undefined}
            />
            <div className="ai-chat-form-row">
              <span className={`ai-chat-count${tooLong ? ' over' : ''}`}>
                {input.length > MAX_CHARS * 0.8 ? `${input.length.toLocaleString('es-PE')} de ${MAX_CHARS.toLocaleString('es-PE')} caracteres` : ''}
              </span>
              {messages.length > 0 && <Button small type="button" disabled={busy} onClick={() => { emit({ messages: [] }); setError(null) }}>Empezar de nuevo</Button>}
              <Button small variant="primary" type="submit" disabled={busy || !input.trim() || tooLong}>{busy ? 'Esperando…' : 'Enviar'}</Button>
            </div>
          </form>
        }
      >
        <p className="muted ai-chat-meta">
          {provider ? `Responde ${provider}${model ? ` · ${model}` : ''}` : 'IA de la organización'}
          {projectKey ? ` · proyecto ${projectKey}` : ''}
        </p>
        {messages.length === 0 && (
          <p className="muted ai-chat-intro">
            Pregunta sobre el código, los hallazgos o cómo corregir un problema de seguridad. Es lo que dice la IA: revísalo antes de usarlo. No escribas claves ni datos personales.
          </p>
        )}
        <div className="ai-chat-list" aria-live="polite">
          {messages.map((m, i) =>
            m.role === 'user' ? (
              <div key={i} className="ai-chat-msg user">
                <span className="ai-chat-who">Tú</span>
                <p>{m.content}</p>
              </div>
            ) : (
              <div key={i} className="ai-chat-msg assistant">
                <span className="ai-chat-who">{m.provider ?? 'IA'}</span>
                <Markdown text={m.content} images={false} />
                <div className="ai-chat-tools">
                  <Button small type="button" onClick={() => copy(m.content, i)}>{copied === i ? 'Copiado' : 'Copiar'}</Button>
                </div>
              </div>
            ),
          )}
          {busy && <div className="tf-state" role="status"><span className="tf-spinner" aria-hidden="true" /> La IA está respondiendo…</div>}
          <div ref={endRef} />
        </div>
        <Notice>{error}</Notice>
      </SidePanel>
    </>
  )
}
