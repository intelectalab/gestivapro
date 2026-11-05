import { useEffect, useState } from 'react'
import { Moon, Sun } from 'lucide-react'
import { api } from '../lib/api'
import { useSession } from '../lib/session'
import { applyTheme, isDark, storeTheme } from '../lib/theme'

/**
 * Botón de sol y luna para pasar entre modo claro y oscuro. Con sesión se guarda en la cuenta
 * (lo mismo que Mi cuenta › Tema); en el ingreso se recuerda en este navegador.
 */
export function ThemeToggle({ className = 'btn tf-iconbtn' }: { className?: string }) {
  const { me, refresh } = useSession()
  const [dark, setDark] = useState(isDark)

  // El tema también cambia desde Mi cuenta o al cargar la sesión: el ícono lo sigue.
  useEffect(() => {
    const observer = new MutationObserver(() => setDark(isDark()))
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
    return () => observer.disconnect()
  }, [])

  const toggle = () => {
    const next = dark ? 'claro' : 'oscuro'
    applyTheme(next)
    storeTheme(next)
    setDark(next === 'oscuro')
    if (me) {
      api.put('/cuenta/perfil', { name: me.user.name, theme: next }).then(() => refresh()).catch(() => undefined)
    }
  }

  const label = dark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro'
  return (
    <button type="button" className={className} aria-label={label} title={label} onClick={toggle}>
      {dark ? <Sun size={18} aria-hidden="true" /> : <Moon size={18} aria-hidden="true" />}
    </button>
  )
}
