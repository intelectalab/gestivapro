export type ThemeChoice = 'claro' | 'oscuro' | 'auto'

/**
 * Tema de la pantalla: el de la persona (Mi cuenta) o, si eligió «auto», el del sistema operativo.
 * Se marca en <html data-theme="light|dark">; los colores oscuros están en styles/tokens.css.
 */
export function applyTheme(choice: ThemeChoice | string, root: HTMLElement = document.documentElement): void {
  const prefersDark = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-color-scheme: dark)').matches
  const dark = choice === 'oscuro' || (choice === 'auto' && prefersDark)
  root.dataset.theme = dark ? 'dark' : 'light'
}

/** Lo que eligió en este navegador quien todavía no ingresó (pantalla de ingreso). */
const GUEST_KEY = 'tf-theme'

export function storedTheme(): ThemeChoice | null {
  try {
    const v = window.localStorage.getItem(GUEST_KEY)
    return v === 'claro' || v === 'oscuro' ? v : null
  } catch {
    return null
  }
}

export function storeTheme(choice: ThemeChoice): void {
  try {
    window.localStorage.setItem(GUEST_KEY, choice)
  } catch {
    // Sin almacenamiento (ventana privada): el cambio vale solo para esta visita.
  }
}

export function isDark(root: HTMLElement = document.documentElement): boolean {
  return root.dataset.theme === 'dark'
}
