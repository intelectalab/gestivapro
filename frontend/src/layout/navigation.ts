import type { Appearance } from '../lib/appearance'
import type { Me } from '../lib/session'

/**
 * Menú lateral general, en el mismo orden que el prototipo (assets/shell.js).
 * `sprint` dice en qué sprint llega la pantalla; mientras tanto se muestra un aviso.
 * `labelKey` permite que cada organización cambie el nombre en Etiquetas.
 * `module` oculta la opción si la organización apagó ese módulo; `show` decide por permisos.
 */
type Link = {
  kind: 'link'
  label: string
  labelKey: string
  to: string
  sprint: string
  isNew?: boolean
  module?: string
  show?: (me: Me, look: Appearance) => boolean
}

export type NavItem = Link | { kind: 'section'; label: string } | { kind: 'divider' }

const canConfigure = (me: Me) => ['settings_manage', 'users_manage', 'roles_manage', 'audit_log_view'].some((p) => me.permissions.includes(p))

export const GLOBAL_NAV: NavItem[] = [
  { kind: 'section', label: 'MENÚ' },
  { kind: 'link', label: 'Dashboard', labelKey: 'menu.dashboard', to: '/', sprint: 'S5 (mínimo) y S8' },
  { kind: 'link', label: 'Mi trabajo', labelKey: 'menu.mi_trabajo', to: '/mi-trabajo', sprint: 'S2' },
  { kind: 'link', label: 'Proyectos', labelKey: 'menu.proyectos', to: '/proyectos', sprint: 'S2' },
  { kind: 'link', label: 'Hoja de ruta', labelKey: 'menu.hoja_de_ruta', to: '/hoja-de-ruta', sprint: 'S6' },
  { kind: 'link', label: 'Objetivos', labelKey: 'menu.objetivos', to: '/objetivos', sprint: 'S6' },
  { kind: 'link', label: 'Portafolios', labelKey: 'menu.portafolios', to: '/portafolios', sprint: 'S6' },
  { kind: 'link', label: 'Ciclo de vida', labelKey: 'menu.ciclo_de_vida', to: '/ciclo-de-vida', sprint: 'S3' },
  { kind: 'link', label: 'Equipos', labelKey: 'menu.equipos', to: '/equipos', sprint: 'S7a' },
  { kind: 'link', label: 'Carga de trabajo', labelKey: 'menu.carga', to: '/carga-de-trabajo', sprint: 'S6' },
  { kind: 'link', label: 'Reportes', labelKey: 'menu.reportes', to: '/reportes', sprint: 'S8' },
  { kind: 'link', label: 'Tiempo', labelKey: 'menu.tiempo', to: '/tiempo', sprint: 'S6' },
  { kind: 'link', label: 'Filtros', labelKey: 'menu.filtros', to: '/filtros', sprint: 'S7b' },
  { kind: 'link', label: 'Notificaciones', labelKey: 'menu.notificaciones', to: '/notificaciones', sprint: 'S5 (básico) y S7b' },
  { kind: 'link', label: 'Entregas', labelKey: 'menu.entregas', to: '/entregas', sprint: 'S5', isNew: true, module: 'delivery' },
  { kind: 'link', label: 'Auditorías', labelKey: 'menu.auditorias', to: '/auditorias', sprint: 'S11', isNew: true, module: 'audits' },
  { kind: 'divider' },
  { kind: 'link', label: 'Configuración', labelKey: 'menu.configuracion', to: '/configuracion', sprint: 'S1', show: canConfigure },
  { kind: 'link', label: 'Plan y pagos', labelKey: 'menu.plan', to: '/plan-y-pagos', sprint: 'S14', isNew: true, module: 'billing', show: (me, look) => look.org_kind === 'saas' && me.permissions.includes('settings_manage') },
  { kind: 'link', label: 'Plataforma', labelKey: 'menu.plataforma', to: '/plataforma', sprint: 'S1 y S9', show: (me) => me.user.is_platform_admin },
  { kind: 'link', label: 'Ayuda', labelKey: 'menu.ayuda', to: '/ayuda', sprint: 'S5' },
  { kind: 'link', label: 'Papelera', labelKey: 'menu.papelera', to: '/papelera', sprint: 'S7b' },
]

/** Opciones visibles para la persona, según los módulos de su organización y sus permisos. */
export function visibleNav(me: Me | null, look: Appearance): NavItem[] {
  return GLOBAL_NAV.filter((i) => {
    if (i.kind !== 'link') return true
    if (i.module && look.modules[i.module] === false) return false
    if (i.show) return me ? i.show(me, look) : false
    return true
  })
}

export function findNav(path: string): Link | undefined {
  return GLOBAL_NAV.find((i): i is Link => i.kind === 'link' && path.startsWith(i.to) && (i.to !== '/' || path === '/'))
}
