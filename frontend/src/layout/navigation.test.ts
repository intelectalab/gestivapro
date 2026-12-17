import { DEFAULT_APPEARANCE } from '../lib/appearance'
import type { Me } from '../lib/session'
import { visibleNav } from './navigation'

const me = (permissions: string[], platform = false): Me => ({
  user: { id: 1, name: 'Carla Mendoza', email: 'carla@gsc.test', theme: 'auto', is_platform_admin: platform, mfa_enabled: true },
  organization: { id: 'x', name: 'GSC' },
  role: { key: 'usuario', name: 'Usuario' },
  permissions,
  memberships: [],
  requires: { password_change: false, mfa_setup: false, org_choice: false },
  password_min_length: 12,
})

const labels = (items: ReturnType<typeof visibleNav>) => items.flatMap((i) => (i.kind === 'link' ? [i.label] : []))

describe('menú según permisos y módulos', () => {
  it('un usuario común no ve Configuración ni Plataforma', () => {
    const items = labels(visibleNav(me([]), DEFAULT_APPEARANCE))
    expect(items).not.toContain('Configuración')
    expect(items).not.toContain('Plataforma')
    expect(items).toContain('Mi trabajo')
  })

  it('el administrador ve Configuración y el superadministrador, Plataforma', () => {
    expect(labels(visibleNav(me(['settings_manage']), DEFAULT_APPEARANCE))).toContain('Configuración')
    expect(labels(visibleNav(me([], true), DEFAULT_APPEARANCE))).toContain('Plataforma')
  })

  it('un módulo apagado desaparece del menú', () => {
    const look = { ...DEFAULT_APPEARANCE, modules: { ...DEFAULT_APPEARANCE.modules, audits: false } }
    expect(labels(visibleNav(me([]), look))).not.toContain('Auditorías')
  })

  it('Plan y pagos solo aparece en organizaciones SaaS', () => {
    expect(labels(visibleNav(me(['settings_manage']), { ...DEFAULT_APPEARANCE, org_kind: 'interna' }))).not.toContain('Plan y pagos')
    expect(labels(visibleNav(me(['settings_manage']), { ...DEFAULT_APPEARANCE, org_kind: 'saas' }))).toContain('Plan y pagos')
  })

  it('S46 (OPI-01): en uso interno no hay enlaces comerciales, aunque la organización sea SaaS', () => {
    const saas = { ...DEFAULT_APPEARANCE, org_kind: 'saas' }
    expect(labels(visibleNav(me(['settings_manage']), saas))).toContain('Plan y pagos')
    expect(labels(visibleNav(me(['settings_manage']), { ...saas, platform_mode: 'interna' }))).not.toContain('Plan y pagos')
  })

  it('un grupo que se queda sin opciones no muestra su título', () => {
    const look = { ...DEFAULT_APPEARANCE, modules: { ...DEFAULT_APPEARANCE.modules, audits: false } }
    const sections = visibleNav(me([]), look).flatMap((i) => (i.kind === 'section' ? [i.label] : []))
    expect(sections).not.toContain('Auditorías')
    expect(sections).toContain('Trabajo')
  })

  it('S14: lo que el plan no incluye desaparece del menú', () => {
    const admin = { ...me(['settings_manage']), role: { key: 'admin', name: 'Administrador' } }
    const plan = (audits: boolean) => ({ name: 'Básico', features: { audits, portal: false, coverage: false, cloud: false }, state: 'activa' as const, read_only: false, trial_ends_on: null, past_due_since: null })
    expect(labels(visibleNav(admin, { ...DEFAULT_APPEARANCE, plan: plan(true) }))).toContain('Auditorías')
    expect(labels(visibleNav(admin, { ...DEFAULT_APPEARANCE, plan: plan(false) }))).not.toContain('Auditorías')
  })
})
