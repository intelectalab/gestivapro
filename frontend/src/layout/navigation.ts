/**
 * Menú lateral general, en el mismo orden que el prototipo (assets/shell.js).
 * `sprint` dice en qué sprint llega la pantalla; mientras tanto se muestra un aviso.
 * `labelKey` permite que cada organización cambie el nombre en Etiquetas.
 */
export type NavItem = { kind: 'link'; label: string; labelKey: string; to: string; sprint: string; isNew?: boolean } | { kind: 'section'; label: string } | { kind: 'divider' }

export const GLOBAL_NAV: NavItem[] = [
  { kind: 'section', label: 'MENÚ' },
  { kind: 'link', label: 'Dashboard', labelKey: 'menu.dashboard', to: '/', sprint: 'S5 (mínimo) y S8' },
  { kind: 'link', label: 'Mi trabajo', labelKey: 'menu.mi_trabajo', to: '/mi-trabajo', sprint: 'S2' },
  { kind: 'link', label: 'Proyectos', labelKey: 'menu.proyectos', to: '/proyectos', sprint: 'S2' },
  { kind: 'link', label: 'Hoja de ruta', labelKey: 'menu.hoja_de_ruta', to: '/hoja-de-ruta', sprint: 'S6' },
  { kind: 'link', label: 'Objetivos', labelKey: 'menu.objetivos', to: '/objetivos', sprint: 'S6' },
  { kind: 'link', label: 'Portafolios', labelKey: 'menu.portafolios', to: '/portafolios', sprint: 'S6' },
  { kind: 'link', label: 'Ciclo de vida', labelKey: 'menu.ciclo_de_vida', to: '/ciclo-de-vida', sprint: 'S3' },
  { kind: 'link', label: 'Equipos', labelKey: 'menu.equipos', to: '/equipos', sprint: 'S7' },
  { kind: 'link', label: 'Carga de trabajo', labelKey: 'menu.carga', to: '/carga-de-trabajo', sprint: 'S6' },
  { kind: 'link', label: 'Reportes', labelKey: 'menu.reportes', to: '/reportes', sprint: 'S8' },
  { kind: 'link', label: 'Tiempo', labelKey: 'menu.tiempo', to: '/tiempo', sprint: 'S6' },
  { kind: 'link', label: 'Filtros', labelKey: 'menu.filtros', to: '/filtros', sprint: 'S7' },
  { kind: 'link', label: 'Notificaciones', labelKey: 'menu.notificaciones', to: '/notificaciones', sprint: 'S5 (básico) y S7' },
  { kind: 'link', label: 'Entregas', labelKey: 'menu.entregas', to: '/entregas', sprint: 'S5', isNew: true },
  { kind: 'link', label: 'Auditorías', labelKey: 'menu.auditorias', to: '/auditorias', sprint: 'S11', isNew: true },
  { kind: 'divider' },
  { kind: 'link', label: 'Configuración', labelKey: 'menu.configuracion', to: '/configuracion', sprint: 'S1' },
  { kind: 'link', label: 'Plan y pagos', labelKey: 'menu.plan', to: '/plan-y-pagos', sprint: 'S14', isNew: true },
  { kind: 'link', label: 'Plataforma', labelKey: 'menu.plataforma', to: '/plataforma', sprint: 'S1 y S9' },
  { kind: 'link', label: 'Ayuda', labelKey: 'menu.ayuda', to: '/ayuda', sprint: 'S5' },
  { kind: 'link', label: 'Papelera', labelKey: 'menu.papelera', to: '/papelera', sprint: 'S7' },
  { kind: 'divider' },
  { kind: 'link', label: 'Componentes (S0)', labelKey: 'menu.componentes', to: '/componentes', sprint: 'S0' },
]

export function findNav(path: string): Extract<NavItem, { kind: 'link' }> | undefined {
  return GLOBAL_NAV.find((i): i is Extract<NavItem, { kind: 'link' }> => i.kind === 'link' && i.to === path)
}
