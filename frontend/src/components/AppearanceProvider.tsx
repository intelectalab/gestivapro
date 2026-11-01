import { useEffect, useState, type ReactNode } from 'react'
import { api } from '../lib/api'
import { applyAppearance, DEFAULT_APPEARANCE, type Appearance } from '../lib/appearance'
import { AppearanceContext } from '../lib/useAppearance'

/** Pide la apariencia de la organización al iniciar y la aplica a toda la aplicación. */
export function AppearanceProvider({ children }: { children: ReactNode }) {
  const [appearance, setAppearance] = useState<Appearance>(DEFAULT_APPEARANCE)

  useEffect(() => {
    let alive = true
    api
      .get<{ data: Appearance }>('/apariencia')
      .then(({ data }) => {
        if (!alive) return
        const merged = { ...DEFAULT_APPEARANCE, ...data.data }
        setAppearance(merged)
        applyAppearance(merged)
      })
      .catch(() => applyAppearance(DEFAULT_APPEARANCE))
    return () => {
      alive = false
    }
  }, [])

  return <AppearanceContext.Provider value={appearance}>{children}</AppearanceContext.Provider>
}
