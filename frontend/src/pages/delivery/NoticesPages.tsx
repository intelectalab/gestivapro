import { useState } from 'react'
import { Notice as Message, Toast } from '../../components/feedback'
import { Button, Card } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { NoticeItem, type Notices, type Pref } from './notices'
import { markRead } from './shared'
import './delivery.css'

/** Notificaciones (S5, básico): campana y correo. Las de seguridad y entregas son nuevas. */
export function NoticesPage() {
  const { data, reload } = useApi<Notices>('/avisos?limit=100')
  const [toast, setToast] = useState<string | null>(null)

  return (
    <AppShell crumb="Proyectos" title="Notificaciones">
      <p className="muted" style={{ margin: '0 0 4px', fontSize: 14 }}>Campana y correo. Lo urgente (hallazgo crítico nuevo, tu cuenta bloqueada o un ingreso desde un equipo nuevo) llega al momento; lo demás, en un resumen diario a las 8:00.</p>
      <Card title="Recientes">
        {data?.rows.length === 0 && <p className="muted" style={{ margin: 0 }}>No tienes avisos.</p>}
        {!data && <p className="muted" style={{ margin: 0 }}>Cargando…</p>}
        <div>
          {data?.rows.map((n) => <NoticeItem key={n.id} n={n} onOpen={(x) => void markRead(x.id)} />)}
        </div>
        {(data?.unread ?? 0) > 0 && (
          <Button
            onClick={async () => {
              setToast((await api.post<{ message: string }>('/avisos/leidos')).data.message)
              window.dispatchEvent(new Event('tf-notices'))
              void reload()
            }}
          >
            Marcar todas como leídas
          </Button>
        )}
      </Card>
      <NoticePrefs />
      <Toast message={toast} onDone={() => setToast(null)} />
    </AppShell>
  )
}

function NoticePrefs() {
  const { data } = useApi<Pref[]>('/avisos/preferencias')
  return <Card title="Qué me llega por correo">{data ? <PrefsForm initial={data} /> : <p className="muted" style={{ margin: 0 }}>Cargando…</p>}</Card>
}

function PrefsForm({ initial }: { initial: Pref[] }) {
  const [prefs, setPrefs] = useState(initial)
  const form = useSubmit()
  return (
    <>
      <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
        {prefs.map((p) => (
          <label key={p.kind} style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
            <input type="checkbox" checked={p.email} disabled={!p.can_mute} onChange={(e) => setPrefs(prefs.map((x) => (x.kind === p.kind ? { ...x, email: e.target.checked } : x)))} />
            <span>
              {p.label}
              {!p.can_mute && <span className="muted"> · seguridad de tu cuenta, siempre llega</span>}
            </span>
          </label>
        ))}
      </div>
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>Los avisos siempre quedan en la campana; aquí solo eliges cuáles van también por correo.</p>
      <div>
        <Button variant="primary" disabled={form.busy} onClick={() => form.run(async () => (await api.put<{ message: string }>('/avisos/preferencias', { email_off: prefs.filter((p) => p.can_mute && !p.email).map((p) => p.kind) })).data.message)}>
          {form.busy ? 'Guardando…' : 'Guardar preferencias'}
        </Button>
      </div>
      <Message tone="ok">{form.ok}</Message>
      <Message>{form.error?.message}</Message>
    </>
  )
}

