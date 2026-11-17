import { useEffect, useRef, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { Button } from './ui'

/** Mensaje de error o de éxito dentro de una tarjeta o formulario. */
export function Notice({ tone = 'error', children }: { tone?: 'error' | 'ok' | 'info'; children: ReactNode }) {
  if (!children) return null
  return (
    <div className={`notice notice-${tone}`} role={tone === 'error' ? 'alert' : 'status'}>
      {children}
    </div>
  )
}

/**
 * Lo que flota sobre toda la pantalla (ventanas, paneles y avisos) se dibuja directo en <body>. Si se dibujara
 * dentro de la barra superior, su desenfoque de fondo lo encerraría ahí: la ventana de «+ Nuevo proyecto» se
 * centraba sobre la barra y salía cortada arriba (visto en producción el 17/11/2026).
 */
function onTop(node: ReactNode): ReactNode {
  return typeof document === 'undefined' ? node : createPortal(node, document.body)
}

/** Ventana modal accesible: se cierra con Escape y devuelve el foco al cerrar. */
export function Modal({ title, open, onClose, children, footer }: { title: string; open: boolean; onClose: () => void; children: ReactNode; footer?: ReactNode }) {
  const ref = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const previous = document.activeElement as HTMLElement | null
    ref.current?.querySelector<HTMLElement>('input, select, textarea, button')?.focus()
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('keydown', onKey)
      previous?.focus()
    }
  }, [open, onClose])

  if (!open) return null
  return onTop(
    <div className="tf-modal" role="dialog" aria-modal="true" aria-label={title} onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div ref={ref}>
        <h2 style={{ fontSize: 18 }}>{title}</h2>
        {children}
        <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end', flexWrap: 'wrap' }}>{footer ?? <Button onClick={onClose}>Cerrar</Button>}</div>
      </div>
    </div>,
  )
}

/** Aviso flotante abajo de la pantalla, como en el prototipo. */
export function Toast({ message, onDone }: { message: string | null; onDone: () => void }) {
  useEffect(() => {
    if (!message) return
    const t = setTimeout(onDone, 3200)
    return () => clearTimeout(t)
  }, [message, onDone])

  return onTop(
    <div id="tf-toast" className={message ? 'show' : ''} role="status" aria-live="polite">
      {message}
    </div>,
  )
}

/**
 * S27 (UX-01): estado de una carga: «Cargando…», el error con «Reintentar», o vacío con su mensaje.
 * Uso: <LoadState loading={!data && !error} error={error} onRetry={reload} empty={rows.length === 0 && 'Todavía no hay…'} />
 */
export function LoadState({ loading, error, onRetry, empty }: { loading?: boolean; error?: string | null; onRetry?: () => void; empty?: ReactNode | false }) {
  if (error) {
    return (
      <div className="tf-state tf-state-error" role="alert">
        <span>{error}</span>
        {onRetry && <Button small onClick={onRetry}>Reintentar</Button>}
      </div>
    )
  }
  if (loading) {
    return <div className="tf-state" role="status" aria-live="polite"><span className="tf-spinner" aria-hidden="true" /> Cargando…</div>
  }
  if (empty) {
    return <div className="tf-state tf-state-empty">{empty}</div>
  }
  return null
}

/** S27 (UX-01): «Otra persona cambió esto» (respuesta 409): ofrece recargar sin perder lo que se ve. */
export function ConflictNotice({ message, onReload }: { message: string | null; onReload: () => void }) {
  if (!message) return null
  return (
    <div className="notice notice-error tf-conflict" role="alert">
      <span>{message}</span>
      <Button small onClick={onReload}>Cargar la versión nueva</Button>
    </div>
  )
}

/** S27 (UX-01): panel lateral para ver o editar sin salir de la lista. En el celular ocupa toda la pantalla. */
export function SidePanel({ title, open, onClose, children, footer }: { title: string; open: boolean; onClose: () => void; children: ReactNode; footer?: ReactNode }) {
  const ref = useRef<HTMLElement>(null)
  useEffect(() => {
    if (!open) return
    const previous = document.activeElement as HTMLElement | null
    ref.current?.querySelector<HTMLElement>('input, select, textarea, button')?.focus()
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('keydown', onKey)
      previous?.focus()
    }
  }, [open, onClose])
  if (!open) return null
  return onTop(
    <div className="tf-panel-backdrop" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <aside ref={ref} className="tf-panel" role="dialog" aria-modal="true" aria-label={title}>
        <header><h2 style={{ fontSize: 17, margin: 0 }}>{title}</h2><Button small onClick={onClose} aria-label="Cerrar panel">✕</Button></header>
        <div className="tf-panel-body">{children}</div>
        {footer && <footer>{footer}</footer>}
      </aside>
    </div>,
  )
}
