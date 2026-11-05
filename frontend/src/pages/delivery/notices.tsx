import { Link } from 'react-router'
import { ago } from './shared'

export type NoticeRow = { id: number; kind: string; title: string; link: string | null; urgent: boolean; read: boolean; at: string }
export type Notices = { rows: NoticeRow[]; unread: number }
export type Pref = { kind: string; label: string; can_mute: boolean; email: boolean }


export function NoticeItem({ n, compact, onOpen }: { n: NoticeRow; compact?: boolean; onOpen: (n: NoticeRow) => void }) {
  const body = (
    <>
      <span className="muted when">{ago(n.at)}</span>
      <span className="what">{n.title}</span>
      {!n.read && !compact && <span className="nt-dot" role="img" aria-label="Sin leer" />}
    </>
  )
  return n.link ? (
    <Link className={`nt-item${n.read ? '' : ' unread'}`} to={n.link} onClick={() => onOpen(n)}>
      {body}
    </Link>
  ) : (
    <div className={`nt-item${n.read ? '' : ' unread'}`}>{body}</div>
  )
}

