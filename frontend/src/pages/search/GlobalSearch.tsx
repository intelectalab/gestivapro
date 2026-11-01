import { useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router'
import { api } from '../../lib/api'
import { TYPE_LABEL, type SearchResult } from './types'
import './search.css'

const ORDER = ['proyecto', 'incidencia', 'hallazgo', 'documento', 'archivo', 'persona', 'comentario']

/**
 * Buscador de la cabecera (S7b-5): Ctrl K (o clic) abre el panel; busca mientras escribes (espera ~250 ms),
 * flechas para moverse, Enter abre y Esc cierra. Solo trae lo que la persona puede ver (lo filtra la API).
 */
export function GlobalSearch() {
  const [open, setOpen] = useState(false)

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault()
        setOpen(true)
      }
    }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [])

  return (
    <>
      <button type="button" className="tf-search gs-trigger" onClick={() => setOpen(true)} aria-haspopup="dialog" aria-label="Buscar (Ctrl K)">
        <span>Buscar</span>
        <span className="gs-placeholder">Buscar o ejecutar un comando…</span>
        <kbd className="gs-kbd">Ctrl K</kbd>
      </button>
      {open && <SearchPanel onClose={() => setOpen(false)} />}
    </>
  )
}

function SearchPanel({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate()
  const [q, setQ] = useState('')
  // Resultados junto con la búsqueda que los trajo: «buscando» es cuando todavía no llegó la del texto actual.
  const [fetched, setFetched] = useState<{ q: string; results: SearchResult[] }>({ q: '', results: [] })
  const [active, setActive] = useState(0)
  const inputRef = useRef<HTMLInputElement>(null)
  const listRef = useRef<HTMLUListElement>(null)

  useEffect(() => {
    const previous = document.activeElement as HTMLElement | null
    inputRef.current?.focus()
    return () => previous?.focus()
  }, [])

  useEffect(() => {
    const term = q.trim()
    if (term.length < 2) return
    let alive = true
    const t = setTimeout(() => {
      api
        .get<{ data: { results: SearchResult[] } }>('/buscar', { params: { q: term } })
        .then(({ data }) => {
          if (!alive) return
          setFetched({ q: term, results: data.data.results })
          setActive(0)
        })
        .catch(() => alive && setFetched({ q: term, results: [] }))
    }, 250)
    return () => {
      alive = false
      clearTimeout(t)
    }
  }, [q])

  const term = q.trim()
  const showAll = term.length >= 2
  const loading = showAll && fetched.q !== term
  const ordered = useMemo(() => [...fetched.results].sort((a, b) => ORDER.indexOf(a.type) - ORDER.indexOf(b.type)), [fetched])
  const sorted = showAll && fetched.q === term ? ordered : []

  const go = (link: string) => {
    onClose()
    navigate(link)
  }
  const goAll = () => go(`/buscar?q=${encodeURIComponent(q.trim())}`)

  const onKeyDown = (e: React.KeyboardEvent) => {
    const total = sorted.length + (showAll ? 1 : 0)
    if (e.key === 'Escape') {
      e.preventDefault()
      onClose()
    } else if (e.key === 'ArrowDown' && total > 0) {
      e.preventDefault()
      setActive((i) => (i + 1) % total)
    } else if (e.key === 'ArrowUp' && total > 0) {
      e.preventDefault()
      setActive((i) => (i - 1 + total) % total)
    } else if (e.key === 'Enter') {
      e.preventDefault()
      if (active < sorted.length) go(sorted[active].link)
      else if (showAll) goAll()
    }
  }

  useEffect(() => {
    listRef.current?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' })
  }, [active])

  return (
    <div className="tf-modal gs-modal" role="dialog" aria-modal="true" aria-label="Buscar" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div className="gs-box" onKeyDown={onKeyDown}>
        <div className="gs-input">
          <span aria-hidden="true">⌕</span>
          <input
            ref={inputRef}
            type="search"
            role="combobox"
            aria-expanded={sorted.length > 0}
            aria-controls="gs-results"
            aria-activedescendant={sorted.length || showAll ? `gs-opt-${active}` : undefined}
            aria-label="Buscar en proyectos, incidencias, personas y documentos"
            placeholder="Busca proyectos, incidencias, hallazgos, documentos, archivos o personas…"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            autoComplete="off"
          />
          <kbd className="gs-kbd">Esc</kbd>
        </div>
        <ul id="gs-results" ref={listRef} role="listbox" className="gs-list" aria-label="Resultados">
          {q.trim().length < 2 && <li className="gs-hint muted">Escribe al menos 2 letras. Solo aparece lo que puedes ver.</li>}
          {showAll && !loading && sorted.length === 0 && <li className="gs-hint muted">Sin resultados para «{q.trim()}».</li>}
          {loading && sorted.length === 0 && <li className="gs-hint muted">Buscando…</li>}
          {sorted.map((r, i) => {
            const header = i === 0 || sorted[i - 1].type !== r.type
            return (
              <li key={`${r.type}-${r.link}-${i}`} role="presentation">
                {header && <div className="gs-group">{TYPE_LABEL[r.type] ?? r.type}</div>}
                <div
                  id={`gs-opt-${i}`}
                  role="option"
                  aria-selected={active === i}
                  className={`gs-opt${active === i ? ' on' : ''}`}
                  onMouseEnter={() => setActive(i)}
                  onClick={() => go(r.link)}
                >
                  <span className="gs-title">{r.title}</span>
                  {r.subtitle && <span className="gs-sub muted">{r.subtitle}</span>}
                </div>
              </li>
            )
          })}
          {showAll && (
            <li role="presentation">
              <div id={`gs-opt-${sorted.length}`} role="option" aria-selected={active === sorted.length} className={`gs-opt gs-all${active === sorted.length ? ' on' : ''}`} onMouseEnter={() => setActive(sorted.length)} onClick={goAll}>
                Ver todos los resultados de «{q.trim()}» →
              </div>
            </li>
          )}
        </ul>
      </div>
    </div>
  )
}
