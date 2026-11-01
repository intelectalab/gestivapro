export type Appearance = {
  product_name: string
  display_name: string
  primary: string
  accent: string
  theme: string
  logo_url: string | null
  login_title: string
  login_text: string
  footer: string | null
  labels: Record<string, string>
}

/** Valores de fábrica: los mismos que devuelve el backend cuando la organización no eligió los suyos. */
export const DEFAULT_APPEARANCE: Appearance = {
  product_name: 'TaskFlow Audit',
  display_name: 'Proyectos',
  primary: '#0A3A73',
  accent: '#F4B400',
  theme: 'claro',
  logo_url: null,
  login_title: 'Gestión de proyectos de software',
  login_text: 'Gestión de proyectos de software con seguridad, Estándar mínimo de entrega y auditorías.',
  footer: null,
  labels: {},
}

const HEX = /^#[0-9a-fA-F]{6}$/

/** Oscurece un color en una proporción (0–1). Sirve para el degradado del menú. */
export function darken(hex: string, amount: number): string {
  const n = parseInt(hex.slice(1), 16)
  const channel = (shift: number) => Math.round(((n >> shift) & 255) * (1 - amount))
  return '#' + [16, 8, 0].map((s) => channel(s).toString(16).padStart(2, '0')).join('')
}

/** Escribe los colores de la organización en :root. Un valor inválido se ignora. */
export function applyAppearance(a: Appearance, root: HTMLElement = document.documentElement): void {
  if (HEX.test(a.primary)) {
    root.style.setProperty('--brand', a.primary)
    root.style.setProperty('--brand-dark', darken(a.primary, 0.36))
  }
  if (HEX.test(a.accent)) {
    root.style.setProperty('--accent', a.accent)
  }
  document.title = a.product_name
}
