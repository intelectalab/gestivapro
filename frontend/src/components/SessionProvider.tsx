import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { api } from '../lib/api'
import { SessionContext, type Me, type SessionState } from '../lib/session'
import { applyTheme } from '../lib/theme'

/** Sabe quién está conectado (pregunta a /auth/yo) y ofrece salir y consultar permisos. */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null)
  const [status, setStatus] = useState<SessionState['status']>('loading')

  const refresh = useCallback(async () => {
    try {
      const { data } = await api.get<{ data: Me }>('/auth/yo')
      setMe(data.data)
      setStatus('authenticated')
      applyTheme(data.data.user.theme)
      return data.data
    } catch {
      setMe(null)
      setStatus('guest')
      return null
    }
  }, [])

  const logout = useCallback(async () => {
    await api.post('/auth/salir').catch(() => undefined)
    setMe(null)
    setStatus('guest')
  }, [])

  useEffect(() => {
    let alive = true
    api
      .get<{ data: Me }>('/auth/yo')
      .then(({ data }) => {
        if (!alive) return
        setMe(data.data)
        setStatus('authenticated')
        applyTheme(data.data.user.theme)
      })
      .catch(() => alive && setStatus('guest'))
    return () => {
      alive = false
    }
  }, [])

  const value = useMemo<SessionState>(
    () => ({ status, me, refresh, logout, can: (p: string) => !!me?.permissions.includes(p) }),
    [status, me, refresh, logout],
  )

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}
