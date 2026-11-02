import { describe, expect, it } from 'vitest'
import { daysUntil, ddmmyyyy, limitText, soles, stateTone, usageText, usageTone } from './billing'

describe('formatos de Plan y pagos', () => {
  it('escribe soles con dos decimales', () => {
    expect(soles('299')).toMatch(/^S\/ 299[.,]00$/)
    expect(soles(null)).toBe('—')
  })

  it('escribe fechas dd/mm/aaaa sin correrse de día', () => {
    expect(ddmmyyyy('2026-11-10')).toBe('10/11/2026')
    expect(ddmmyyyy('2026-11-10T00:00:00-05:00')).toBe('10/11/2026')
    expect(ddmmyyyy(null)).toBe('—')
  })

  it('cuenta los días que faltan', () => {
    const today = new Date(2026, 10, 1)
    expect(daysUntil('2026-11-04', today)).toBe(3)
    expect(daysUntil('2026-11-01', today)).toBe(0)
    expect(daysUntil('2026-10-30', today)).toBe(-2)
  })

  it('colorea el uso: aviso desde el 80 % y rojo al 100 %', () => {
    const u = (percent: number | null, limit: number | null = 10) => ({ key: 'users', label: 'Usuarios', used: 1, limit, percent })
    expect(usageTone(u(50), 80)).toBe('ok')
    expect(usageTone(u(80), 80)).toBe('warn')
    expect(usageTone(u(100), 80)).toBe('full')
    expect(usageTone(u(null, null), 80)).toBe('free')
  })

  it('escribe uso y límites', () => {
    expect(usageText({ key: 'scan_minutes', label: 'Minutos', used: 412, limit: 600, percent: 68 })).toBe('412 de 600')
    expect(usageText({ key: 'storage_gb', label: 'Almacenamiento', used: 1.2, limit: 5, percent: 24 })).toMatch(/^1[.,]2 de 5 GB$/)
    expect(usageText({ key: 'projects', label: 'Proyectos', used: 3, limit: null, percent: null })).toBe('3 · sin límite')
    expect(limitText('projects', null, 'Proyectos')).toBe('Proyectos: sin límite')
    expect(limitText('storage_gb', 5, 'Almacenamiento')).toBe('Almacenamiento: 5 GB')
  })

  it('elige el tono del estado del plan', () => {
    expect(stateTone('activa')).toBe('ok')
    expect(stateTone('vencida')).toBe('crit')
    expect(stateTone(null)).toBe('gris')
  })
})
