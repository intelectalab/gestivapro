import type { PlanLook } from './billing'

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
  favicon_url: string | null
  login_background_url: string | null
  modules: Record<string, boolean>
  org_kind?: string | null
  /** S14: plan de la organización (módulos incluidos y situación del cobro). */
  plan?: PlanLook | null
}

/** Valores de fábrica: los mismos que devuelve el backend cuando la organización no eligió los suyos. */
export const DEFAULT_APPEARANCE: Appearance = {
  product_name: 'TaskFlow Audit',
  display_name: 'Proyectos',
  primary: '#0A3A73',
  accent: '#F4B400',
  theme: 'claro',
  logo_url: null,
  login_title: 'Proyectos',
  login_text: 'Gestión de proyectos de software con seguridad, Estándar mínimo de entrega y auditorías.',
  footer: null,
  labels: {},
  favicon_url: null,
  login_background_url: null,
  modules: { security: true, delivery: true, audits: true, ai: false, billing: true },
  org_kind: null,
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
  document.title = a.display_name && a.display_name !== a.product_name ? `${a.display_name} · ${a.product_name}` : a.product_name
  const icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]')
  if (icon) {
    icon.href = a.favicon_url ?? '/favicon.svg'
    icon.type = a.favicon_url ? '' : 'image/svg+xml'
  }
}
