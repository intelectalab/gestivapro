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
