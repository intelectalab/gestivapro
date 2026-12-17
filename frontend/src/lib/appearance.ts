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
  /** S46 (OPI-01): «interna» oculta lo comercial (registro, planes, cobros). */
  platform_mode?: 'interna' | 'saas'
  /** S14: plan de la organización (módulos incluidos y situación del cobro). */
  plan?: PlanLook | null
}

/** Valores de fábrica: los mismos que devuelve el backend cuando la organización no eligió los suyos. */
export const DEFAULT_APPEARANCE: Appearance = {
  product_name: 'GestivaPro',
  display_name: 'GestivaPro',
  primary: '#1D4F91',
  accent: '#D97706',
  theme: 'claro',
  logo_url: null,
  login_title: 'Software que llega a Producción revisado',
  login_text: 'Proyectos, escaneos de seguridad, Estándar mínimo de entrega y auditorías con informe verificable, en un solo lugar.',
  footer: null,
  labels: {},
  favicon_url: null,
  login_background_url: null,
  modules: { security: true, delivery: true, audits: true, ai: false, billing: true },
  org_kind: null,
  platform_mode: 'saas',
}

const HEX = /^#[0-9a-fA-F]{6}$/

/** Oscurece un color en una proporción (0–1). Sirve para el degradado del menú. */
export function darken(hex: string, amount: number): string {
  const n = parseInt(hex.slice(1), 16)
  const channel = (shift: number) => Math.round(((n >> shift) & 255) * (1 - amount))
  return '#' + [16, 8, 0].map((s) => channel(s).toString(16).padStart(2, '0')).join('')
}

/** Luminancia relativa (WCAG 2.1) de un color #RRGGBB. */
export function luminance(hex: string): number {
  const n = parseInt(hex.slice(1), 16)
  const lin = (c: number) => {
    const v = c / 255
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
  }
  return 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255)
}

/** Contraste entre dos colores (1 a 21). Para texto normal hace falta al menos 4,5. */
export function contrast(a: string, b: string): number {
  const [l1, l2] = [luminance(a), luminance(b)].sort((x, y) => y - x)
  return (l1 + 0.05) / (l2 + 0.05)
}

/** Texto que se lee mejor sobre ese color: blanco o casi negro. */
export function textOn(hex: string): string {
  return contrast(hex, '#ffffff') >= contrast(hex, '#0f172a') ? '#ffffff' : '#0f172a'
}

/** Escribe los colores de la organización en :root. Un valor inválido se ignora. */
export function applyAppearance(a: Appearance, root: HTMLElement = document.documentElement): void {
  if (HEX.test(a.primary)) {
    root.style.setProperty('--brand', a.primary)
    root.style.setProperty('--brand-dark', darken(a.primary, 0.36))
  }
  if (HEX.test(a.accent)) {
    root.style.setProperty('--accent', a.accent)
    root.style.setProperty('--on-accent', textOn(a.accent))
  }
  document.title = a.display_name && a.display_name !== a.product_name ? `${a.display_name} · ${a.product_name}` : a.product_name
  const icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]')
  if (icon) {
    icon.href = a.favicon_url ?? '/intelectalab.svg'
    icon.type = a.favicon_url ? '' : 'image/svg+xml'
  }
}
