import { createContext, useContext } from 'react'
import { DEFAULT_APPEARANCE, type Appearance } from './appearance'

export const AppearanceContext = createContext<Appearance>(DEFAULT_APPEARANCE)

/** Evento que avisa que la apariencia cambió (tras guardar en Configuración). */
export const APPEARANCE_CHANGED = 'tf:appearance-changed'

export function notifyAppearanceChanged(): void {
  window.dispatchEvent(new Event(APPEARANCE_CHANGED))
}

export function useAppearance(): Appearance {
  return useContext(AppearanceContext)
}

/** Nombre de un menú o rol: el que eligió la organización en Etiquetas o el de fábrica. */
export function useLabel(): (key: string, fallback: string) => string {
  const { labels } = useAppearance()
  return (key, fallback) => labels[key] ?? fallback
}
