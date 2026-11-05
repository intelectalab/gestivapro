import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { api } from '../lib/api'
import { applyAppearance, DEFAULT_APPEARANCE, type Appearance } from '../lib/appearance'
import { useSession } from '../lib/session'
import { applyTheme, storedTheme } from '../lib/theme'
import { AppearanceContext, APPEARANCE_CHANGED } from '../lib/useAppearance'

/**
 * Pide la apariencia de la organización y la aplica a toda la aplicación. Se vuelve a pedir al
 * cambiar de organización o cuando Configuración avisa que se guardó un cambio.
 */
export function AppearanceProvider({ children }: { children: ReactNode }) {
  const [appearance, setAppearance] = useState<Appearance>(DEFAULT_APPEARANCE)
  const { me, status } = useSession()
  const orgId = me?.organization?.id ?? null
  const userTheme = me?.user.theme

  const load = useCallback(() => {
    api
      .get<{ data: Appearance }>('/apariencia')
      .then(({ data }) => {
        const merged = { ...DEFAULT_APPEARANCE, ...data.data }
        setAppearance(merged)
        applyAppearance(merged)
      })
      .catch(() => applyAppearance(DEFAULT_APPEARANCE))
  }, [])

  useEffect(() => {
    if (status !== 'loading') load()
  }, [load, orgId, status])

  useEffect(() => {
    window.addEventListener(APPEARANCE_CHANGED, load)
    return () => window.removeEventListener(APPEARANCE_CHANGED, load)
  }, [load])

  // El tema que eligió la persona manda; con «automático» sigue el de la organización. Antes de
  // ingresar vale lo que se eligió en este navegador con el botón de sol y luna.
  useEffect(() => {
    if (status === 'loading') return
    applyTheme(userTheme && userTheme !== 'auto' ? userTheme : (status === 'guest' && storedTheme()) || appearance.theme)
  }, [userTheme, appearance.theme, status])

  return <AppearanceContext.Provider value={appearance}>{children}</AppearanceContext.Provider>
}
