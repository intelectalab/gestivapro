import type { Appearance } from '../lib/appearance'
import { auditAccess } from '../lib/audits'
import type { Me } from '../lib/session'

/**
 * Menú lateral general, en el mismo orden que el prototipo (assets/shell.js).
 * `sprint` dice en qué sprint llega la pantalla; mientras tanto se muestra un aviso.
 * `labelKey` permite que cada organización cambie el nombre en Etiquetas.
 * `module` oculta la opción si la organización apagó ese módulo; `feature`, si su plan no lo incluye (S14);
 * `show` decide por permisos.
 */
type Link = {
  kind: 'link'
  label: string
  labelKey: string
  to: string
  sprint: string
  module?: string
  feature?: string
  show?: (me: Me, look: Appearance) => boolean
  /** Rediseño «sello»: contador al lado (por ejemplo, hallazgos abiertos en Seguridad); `countBad` lo pinta de rojo. */
  count?: number
  countBad?: boolean
}

export type NavItem = Link | { kind: 'section'; label: string } | { kind: 'divider' } | { kind: 'back'; label: string; to: string }

/** S11: auditorías para quien audita o revisa en algún proyecto; portal para el cliente auditado. */
const canAudit = (me: Me) => me.role?.key === 'admin' || auditAccess().team
const canPortal = () => auditAccess().portal
/** S12: proveedores para el Administrador, el Área de revisión y quien audita o revisa. */
const canVendors = (me: Me) => canAudit(me) || me.permissions.includes('projects_all')

const canConfigure = (me: Me) => ['settings_manage', 'users_manage', 'roles_manage', 'audit_log_view'].some((p) => me.permissions.includes(p))

export const GLOBAL_NAV: NavItem[] = [
  { kind: 'section', label: 'Trabajo' },
  { kind: 'link', label: 'Dashboard', labelKey: 'menu.dashboard', to: '/', sprint: 'S5 (mínimo) y S8' },
  { kind: 'link', label: 'Mi trabajo', labelKey: 'menu.mi_trabajo', to: '/mi-trabajo', sprint: 'S2' },
  { kind: 'link', label: 'Proyectos', labelKey: 'menu.proyectos', to: '/proyectos', sprint: 'S2' },
  { kind: 'link', label: 'Cartera', labelKey: 'menu.cartera', to: '/cartera', sprint: 'S48' },
  { kind: 'link', label: 'Notificaciones', labelKey: 'menu.notificaciones', to: '/notificaciones', sprint: 'S5 (básico) y S7b' },
  { kind: 'section', label: 'Planificación' },
  { kind: 'link', label: 'Hoja de ruta', labelKey: 'menu.hoja_de_ruta', to: '/hoja-de-ruta', sprint: 'S6' },
  { kind: 'link', label: 'Objetivos', labelKey: 'menu.objetivos', to: '/objetivos', sprint: 'S6' },
  { kind: 'link', label: 'Portafolios', labelKey: 'menu.portafolios', to: '/portafolios', sprint: 'S6' },
  { kind: 'link', label: 'Ciclo de vida', labelKey: 'menu.ciclo_de_vida', to: '/ciclo-de-vida', sprint: 'S3' },
  { kind: 'section', label: 'Equipo y tiempo' },
  { kind: 'link', label: 'Equipos', labelKey: 'menu.equipos', to: '/equipos', sprint: 'S7a' },
  { kind: 'link', label: 'Carga de trabajo', labelKey: 'menu.carga', to: '/carga-de-trabajo', sprint: 'S6' },
  { kind: 'link', label: 'Tiempo', labelKey: 'menu.tiempo', to: '/tiempo', sprint: 'S6' },
  { kind: 'section', label: 'Calidad y entrega' },
  { kind: 'link', label: 'Entregas', labelKey: 'menu.entregas', to: '/entregas', sprint: 'S28', module: 'delivery' },
  { kind: 'link', label: 'Estándar de entrega', labelKey: 'menu.estandar_entrega', to: '/estandar-entrega', sprint: 'S5', module: 'delivery' },
  { kind: 'link', label: 'Centro de calidad', labelKey: 'menu.calidad', to: '/calidad', sprint: 'S31', module: 'delivery' },
  { kind: 'link', label: 'Errores recurrentes', labelKey: 'menu.errores', to: '/errores-recurrentes', sprint: 'S34b', module: 'delivery' },
  { kind: 'link', label: 'Perfiles de evaluación', labelKey: 'menu.perfiles_ia', to: '/perfiles-ia', sprint: 'S49', show: (me) => me.permissions.includes('settings_manage') || me.permissions.includes('projects_create') },
  { kind: 'section', label: 'Auditorías' },
  { kind: 'link', label: 'Auditorías', labelKey: 'menu.auditorias', to: '/auditorias', sprint: 'S11', module: 'audits', feature: 'audits', show: canAudit },
  { kind: 'link', label: 'Portal del cliente', labelKey: 'menu.portal', to: '/portal', sprint: 'S11', module: 'audits', feature: 'portal', show: canPortal },
  { kind: 'link', label: 'Proveedores', labelKey: 'menu.proveedores', to: '/proveedores', sprint: 'S12', module: 'audits', show: canVendors },
  { kind: 'section', label: 'Reportes' },
  { kind: 'link', label: 'Reportes', labelKey: 'menu.reportes', to: '/reportes', sprint: 'S8' },
  { kind: 'link', label: 'Mi dashboard', labelKey: 'menu.mi_dashboard', to: '/dashboards', sprint: 'S8' },
  { kind: 'link', label: 'Filtros', labelKey: 'menu.filtros', to: '/filtros', sprint: 'S7b' },
  { kind: 'divider' },
  { kind: 'link', label: 'Configuración', labelKey: 'menu.configuracion', to: '/configuracion', sprint: 'S1', show: canConfigure },
  { kind: 'link', label: 'Plan y pagos', labelKey: 'menu.plan', to: '/plan-y-pagos', sprint: 'S14', module: 'billing', show: (me, look) => look.org_kind === 'saas' && look.platform_mode !== 'interna' && me.permissions.includes('settings_manage') },
  { kind: 'link', label: 'Plataforma', labelKey: 'menu.plataforma', to: '/plataforma', sprint: 'S1', show: (me) => me.user.is_platform_admin },
  { kind: 'link', label: 'Ayuda', labelKey: 'menu.ayuda', to: '/ayuda', sprint: 'S5' },
  { kind: 'link', label: 'Papelera', labelKey: 'menu.papelera', to: '/papelera', sprint: 'S7b' },
]

/** Menú dentro de un proyecto, agrupado. `counts` pone un contador al lado de una opción (por su dirección). */
export function projectNav(key: string, counts: Record<string, { count: number; bad?: boolean }> = {}): NavItem[] {
  const p = (label: string, slug: string, sprint: string, module?: string): Link => ({ kind: 'link', label, labelKey: `proyecto.menu.${slug}`, to: `/proyectos/${key}/${slug}`, sprint, module, count: counts[slug]?.count, countBad: counts[slug]?.bad })
  return [
    { kind: 'back', label: '← Todos los proyectos', to: '/proyectos' },
    { kind: 'section', label: 'Trabajo' },
    p('Resumen', 'resumen', 'S2'),
    p('Backlog y sprints', 'backlog', 'S2'),
    p('Tablero', 'tablero', 'S2'),
    p('Lista', 'lista', 'S2'),
    p('Tabla', 'tabla', 'S2'),
    { kind: 'section', label: 'Planificación' },
    p('Gantt', 'gantt', 'S6'),
    p('Calendario', 'calendario', 'S6'),
    p('Dependencias', 'dependencias', 'S6'),
    p('Carga de trabajo', 'carga', 'S6'),
    p('Riesgos', 'riesgos', 'S6'),
    p('Informes', 'informes', 'S8'),
    { kind: 'section', label: 'Código y seguridad' },
    p('Código (GitHub)', 'codigo', 'S3'),
    p('Seguridad', 'seguridad', 'S4', 'security'),
    // S39: el análisis con IA va junto a Seguridad. El menú no admite dos entradas a la misma dirección (se marcarían las
    // dos como activas), así que la del grupo de entregas solo aparece si la organización apagó el módulo de Seguridad.
    p('Análisis con IA', 'verificacion-ia', 'S39', 'security'),
    p('Modelo de amenazas', 'modelo-amenazas', 'S13', 'security'),
    { kind: 'section', label: 'Entrega' },
    p('Versiones', 'versiones', 'S3'),
    p('Ciclo de vida', 'ciclo', 'S3'),
    p('Entregas', 'entregas', 'S28', 'delivery'),
    p('Pruebas', 'pruebas', 'S29', 'delivery'),
    { ...p('Análisis con IA', 'verificacion-ia', 'S37', 'delivery'), show: (_me, look) => look.modules.security === false },
    p('Estándar de entrega', 'entrega', 'S5', 'delivery'),
    { kind: 'section', label: 'Equipo y archivos' },
    p('Documentación', 'documentacion', 'S7a'),
    p('Archivos', 'archivos', 'S7a'),
    p('Formularios', 'formularios', 'S7a'),
    p('Equipo', 'equipo', 'S2'),
    p('Actividad', 'actividad', 'S2'),
    p('Importar', 'importar', 'S7a'),
    p('Importar kit', 'importar-kit', 'S46'),
    p('Configuración', 'configuracion', 'S2'),
    { kind: 'divider' },
    { kind: 'link', label: 'Dashboard', labelKey: 'menu.dashboard', to: '/', sprint: 'S5' },
    { kind: 'link', label: 'Entregas', labelKey: 'menu.entregas', to: '/entregas', sprint: 'S5', module: 'delivery' },
    { kind: 'link', label: 'Auditorías', labelKey: 'menu.auditorias', to: '/auditorias', sprint: 'S11', module: 'audits', feature: 'audits', show: canAudit },
    { kind: 'link', label: 'Configuración general', labelKey: 'menu.configuracion', to: '/configuracion', sprint: 'S1', show: canConfigure },
    { kind: 'link', label: 'Plataforma', labelKey: 'menu.plataforma', to: '/plataforma', sprint: 'S1', show: (me) => me.user.is_platform_admin },
    { kind: 'link', label: 'Ayuda', labelKey: 'menu.ayuda', to: '/ayuda', sprint: 'S5' },
  ]
}

/** Opciones visibles para la persona, según los módulos de su organización y sus permisos. Un grupo sin opciones no se muestra. */
export function visibleNav(me: Me | null, look: Appearance, items: NavItem[] = GLOBAL_NAV): NavItem[] {
  const shown = items.filter((i) => {
    if (i.kind !== 'link') return true
    if (i.module && look.modules[i.module] === false) return false
    if (i.feature && look.plan?.features?.[i.feature] === false) return false
    if (i.show) return me ? i.show(me, look) : false
    return true
  })
  return shown.filter((i, n) => i.kind !== 'section' || shown[n + 1]?.kind === 'link')
}

export function findNav(path: string): Link | undefined {
  const projectKey = /^\/proyectos\/([A-Z]{2,10})\//.exec(path)?.[1]
  const items = projectKey ? projectNav(projectKey) : GLOBAL_NAV
  return items.find((i): i is Link => i.kind === 'link' && path.startsWith(i.to) && (i.to !== '/' || path === '/'))
}
