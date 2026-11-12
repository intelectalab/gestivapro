import { describe, expect, it } from 'vitest'
import { addWorkdays, buildTree, resizeTask, shiftTask, snapWorkday, workdaysBetween, type Calendar } from './ganttMath'

const cal: Calendar = { workdays: [1, 2, 3, 4, 5], holidays: { '2026-07-28': 'Fiestas Patrias', '2026-07-29': 'Fiestas Patrias' } }

describe('días hábiles del cronograma', () => {
  it('salta fines de semana y feriados', () => {
    expect(snapWorkday('2026-08-01', cal)).toBe('2026-08-03') // sábado → lunes
    expect(snapWorkday('2026-08-02', cal, -1)).toBe('2026-07-31') // domingo → viernes anterior
    expect(addWorkdays('2026-07-27', 1, cal)).toBe('2026-07-30') // lunes + 1 salta martes y miércoles feriados
    expect(addWorkdays('2026-07-31', 1, cal)).toBe('2026-08-03')
    expect(addWorkdays('2026-08-03', -1, cal)).toBe('2026-07-31')
    expect(workdaysBetween('2026-07-27', '2026-07-31', cal)).toBe(3)
  })

  it('al mover conserva la duración en días hábiles', () => {
    // Una tarea de viernes a lunes dura 2 días hábiles; movida al martes 4 queda del martes al miércoles.
    expect(shiftTask('2026-07-31', '2026-08-03', '2026-08-04', cal)).toEqual({ start_on: '2026-08-04', due_on: '2026-08-05' })
    expect(shiftTask('2026-08-03', '2026-08-03', '2026-08-08', cal, true)).toEqual({ start_on: '2026-08-10', due_on: '2026-08-10' })
    expect(resizeTask('2026-08-03', '2026-08-09', cal)).toEqual({ start_on: '2026-08-03', due_on: '2026-08-07' })
    expect(resizeTask('2026-08-05', '2026-08-01', cal).due_on).toBe('2026-08-05')
  })

  it('arma el árbol con resúmenes, plegado y filtro', () => {
    const items = [{ id: 1, parent_id: null, t: 'Fase' }, { id: 2, parent_id: 1, t: 'Login' }, { id: 3, parent_id: 1, t: 'Pagos' }, { id: 4, parent_id: null, t: 'Salida' }]
    expect(buildTree(items, new Set()).map((r) => [r.item.id, r.depth, r.hasChildren])).toEqual([[1, 0, true], [2, 1, false], [3, 1, false], [4, 0, false]])
    expect(buildTree(items, new Set([1])).map((r) => r.item.id)).toEqual([1, 4])
    // El filtro deja la fase porque una subtarea lo cumple.
    expect(buildTree(items, new Set(), (i) => i.t === 'Pagos').map((r) => r.item.id)).toEqual([1, 3])
  })
})
