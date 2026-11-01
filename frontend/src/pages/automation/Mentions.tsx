import { useMemo, useRef, useState, type KeyboardEvent } from 'react'
import { Button } from '../../components/ui'
import { api, readError } from '../../lib/api'
import './automation.css'

type Person = { id: number; name: string }

/** Texto sin tildes ni mayúsculas, para buscar «rocio» y encontrar «Rocío». */
const plain = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()

/**
 * Cuadro de comentario con menciones (S7b-2): al escribir «@» aparece la lista de personas del proyecto
 * y al elegir una se inserta `@[Nombre](user:ID)`. Al mostrarse, esa marca se ve como un chip con el nombre.
 */
export function MentionTextarea({ value, onChange, people }: { value: string; onChange: (v: string) => void; people: Person[] }) {
  const ref = useRef<HTMLTextAreaElement>(null)
  const [query, setQuery] = useState<string | null>(null)
  const [active, setActive] = useState(0)

  const matches = useMemo(() => (query === null ? [] : people.filter((p) => p.name && plain(p.name).includes(plain(query))).slice(0, 8)), [people, query])

  function detect(text: string, caret: number) {
    const before = text.slice(0, caret)
    const m = before.match(/(^|\s)@([\p{L}\p{N} .'-]{0,30})$/u)
    setQuery(m ? m[2] : null)
    setActive(0)
  }

  function pick(p: Person) {
    const el = ref.current
    const caret = el?.selectionStart ?? value.length
    const before = value.slice(0, caret)
    const start = before.lastIndexOf('@')
    const token = `@[${p.name}](user:${p.id}) `
    const next = value.slice(0, start) + token + value.slice(caret)
    onChange(next)
    setQuery(null)
    requestAnimationFrame(() => {
      el?.focus()
      el?.setSelectionRange(start + token.length, start + token.length)
    })
  }

  function onKeyDown(e: KeyboardEvent<HTMLTextAreaElement>) {
    if (query === null || matches.length === 0) return
    if (e.key === 'ArrowDown') {
      e.preventDefault()
      setActive((a) => (a + 1) % matches.length)
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      setActive((a) => (a - 1 + matches.length) % matches.length)
    } else if (e.key === 'Enter' || e.key === 'Tab') {
      e.preventDefault()
      pick(matches[active])
    } else if (e.key === 'Escape') {
      setQuery(null)
    }
  }

  return (
    <div className="mention-box">
      <textarea
        ref={ref}
        className="in"
        rows={3}
        placeholder="Escribe un comentario… usa @ para mencionar a alguien"
        aria-label="Comentario"
        aria-autocomplete="list"
        aria-expanded={matches.length > 0}
        value={value}
        onChange={(e) => {
          onChange(e.target.value)
          detect(e.target.value, e.target.selectionStart ?? e.target.value.length)
        }}
        onKeyDown={onKeyDown}
        onBlur={() => window.setTimeout(() => setQuery(null), 150)}
      />
      {matches.length > 0 && (
        <ul className="mention-list" role="listbox" aria-label="Personas para mencionar">
          {matches.map((p, i) => (
            <li key={p.id}>
              <button type="button" role="option" aria-selected={i === active} onMouseDown={(e) => { e.preventDefault(); pick(p) }}>
                {p.name}
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

/** Botón «Seguir / Dejar de seguir» una incidencia, con cuántas personas la siguen. */
export function FollowButton({ projectKey, number, following, followers, onChange, onError }: { projectKey: string; number: number; following: boolean; followers: number; onChange: () => void; onError: (m: string) => void }) {
  const [busy, setBusy] = useState(false)
  async function toggle() {
    setBusy(true)
    try {
      const url = `/proyectos/${projectKey}/incidencias/${number}/seguir`
      if (following) await api.delete(url)
      else await api.post(url)
      onChange()
    } catch (e) {
      onError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <span className="follow-row">
      <Button small onClick={() => void toggle()} disabled={busy} aria-pressed={following}>
        {following ? 'Dejar de seguir' : 'Seguir'}
      </Button>
      <span className="muted">{followers === 1 ? '1 persona la sigue' : `${followers} personas la siguen`}</span>
    </span>
  )
}
