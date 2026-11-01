import { useCallback, useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { useSession } from '../../lib/session'
import { NoticeItem, type Notices } from './notices'
import { markRead } from './shared'
import './delivery.css'

const BELL = (
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
    <path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
    <path d="M10 21a2 2 0 0 0 4 0" />
  </svg>
)

/** Campana de la cabecera: número de avisos sin leer (se consulta cada 60 s) y los últimos en un menú. */
export function NoticeBell() {
  const { me } = useSession()
  const navigate = useNavigate()
  const [data, setData] = useState<Notices | null>(null)
  const [open, setOpen] = useState(false)
  const ref = useRef<HTMLDivElement>(null)
  const enabled = !!me?.organization

  const load = useCallback(async () => {
    try {
      setData((await api.get<{ data: Notices }>('/avisos?limit=6')).data.data)
    } catch {
      // Sin conexión o sin organización: la campana queda sin número.
    }
  }, [])

  useEffect(() => {
    if (!enabled) return
    let alive = true
    const tick = () => alive && void load()
    tick()
    const timer = setInterval(tick, 60_000)
    window.addEventListener('tf-notices', tick)
    return () => {
      alive = false
      clearInterval(timer)
      window.removeEventListener('tf-notices', tick)
    }
  }, [enabled, load])

  useEffect(() => {
    if (!open) return
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false)
    document.addEventListener('mousedown', close)
    return () => document.removeEventListener('mousedown', close)
  }, [open])

  const unread = data?.unread ?? 0
  return (
    <div className="tf-bellmenu" ref={ref}>
      <button type="button" className="btn tf-iconbtn tf-bell" aria-label={unread ? `Notificaciones: ${unread} sin leer` : 'Notificaciones'} aria-expanded={open} disabled={!enabled} onClick={() => setOpen((v) => !v)}>
        {BELL}
        {unread > 0 && <span className="badge">{unread > 99 ? '99+' : unread}</span>}
      </button>
      {open && (
        <div className="pop" role="dialog" aria-label="Avisos recientes">
          <b style={{ fontSize: 14 }}>Avisos</b>
          {data?.rows.length === 0 && <span className="muted" style={{ fontSize: 13 }}>No tienes avisos.</span>}
          {data?.rows.map((n) => (
            <NoticeItem key={n.id} n={n} compact onOpen={(x) => { setOpen(false); void markRead(x.id).then(load) }} />
          ))}
          <div style={{ display: 'flex', gap: 8, justifyContent: 'space-between', flexWrap: 'wrap', marginTop: 4 }}>
            <Button small onClick={() => { setOpen(false); navigate('/notificaciones') }}>Ver todos</Button>
            {unread > 0 && <Button small onClick={async () => { await api.post('/avisos/leidos'); void load() }}>Marcar todas como leídas</Button>}
          </div>
        </div>
      )}
    </div>
  )
}
