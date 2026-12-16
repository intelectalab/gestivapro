import type { ProjectDetail, ProjectHeader } from '../../lib/projects'
import { heroSentence } from './ProjectHero'

const project = { description: 'Portal de pagos para clientes', summary: { progress: 40 } } as unknown as ProjectDetail
const st = (over: Partial<NonNullable<ProjectHeader['standard']>>): ProjectHeader => ({
  standard: { light: 'verde', pass_count: 21, fail_count: 0, missing_count: 0, total: 21, blocking_count: 0, allows_production: true, version: '2.4', ...over },
  findings: { open: 0, critical: 0, high: 0, to_verify: 0, overdue: 0, last_scan_at: null },
})

describe('frase de la cabecera del proyecto', () => {
  it('en verde dice que puede pasar a Producción', () => {
    expect(heroSentence(project, st({}))).toEqual({ text: 'La versión 2.4 cumple los 21 puntos del Estándar mínimo: puede pasar a Producción.', bad: false })
  })

  it('en rojo dice por qué no puede pasar', () => {
    const say = heroSentence(project, st({ light: 'rojo', fail_count: 3, blocking_count: 1, allows_production: false }))
    expect(say.bad).toBe(true)
    expect(say.text).toBe('La versión 2.4 no puede pasar a Producción: 3 puntos del Estándar mínimo fallan y 1 hallazgo la bloquea.')
  })

  it('sin permiso de seguridad muestra la descripción del proyecto', () => {
    expect(heroSentence(project, { standard: null, findings: null }).text).toBe('Portal de pagos para clientes')
  })
})
