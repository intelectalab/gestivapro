/**
 * S32 · Cálculos del cronograma en el navegador: días hábiles con el calendario que manda el servidor (días de la semana
 * y feriados ya resueltos), y el árbol de filas (resúmenes con sus subtareas). El servidor vuelve a calcular todo al
 * guardar: aquí solo se usa para la vista previa y para mover con el teclado.
 */

export const DAY = 86_400_000
export const toDay = (iso: string) => Math.round(Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10)) / DAY)
export const toIso = (day: number) => new Date(day * DAY).toISOString().slice(0, 10)
export const todayIso = () => new Date().toLocaleDateString('en-CA')
/** Día de la semana ISO (1 = lunes … 7 = domingo). */
export const dowIso = (iso: string) => ((new Date(toDay(iso) * DAY).getUTCDay() + 6) % 7) + 1

export type Calendar = { workdays: number[]; holidays: Record<string, string> }

export function isWorkday(iso: string, cal: Calendar): boolean {
  return cal.workdays.includes(dowIso(iso)) && !cal.holidays[iso]
}

/** El mismo día si es hábil; si no, el siguiente (o el anterior con dir = -1). */
export function snapWorkday(iso: string, cal: Calendar, dir: 1 | -1 = 1): string {
  let d = toDay(iso)
  for (let i = 0; i < 400 && !isWorkday(toIso(d), cal); i++) d += dir
  return toIso(d)
}

/** Suma n días hábiles (n puede ser negativo) partiendo de un día hábil. */
export function addWorkdays(iso: string, n: number, cal: Calendar): string {
  let d = toDay(snapWorkday(iso, cal, n >= 0 ? 1 : -1))
  const step = n >= 0 ? 1 : -1
  for (let left = Math.abs(n), guard = 0; left > 0 && guard < 5000; guard++) {
    d += step
    if (isWorkday(toIso(d), cal)) left--
  }
  return toIso(d)
}

/** Días hábiles entre dos fechas, incluidas ambas. */
export function workdaysBetween(a: string, b: string, cal: Calendar): number {
  let n = 0
  for (let d = toDay(a), end = toDay(b); d <= end && n < 5000; d++) if (isWorkday(toIso(d), cal)) n++
  return n
}

/**
 * Mueve una tarea conservando su duración en días hábiles: el inicio nuevo cae en día hábil y el fin se calcula desde
 * ahí. Un hito (duración 0) termina el mismo día.
 */
export function shiftTask(start: string, due: string, newStart: string, cal: Calendar, milestone = false): { start_on: string; due_on: string } {
  const dur = milestone ? 0 : Math.max(1, workdaysBetween(start, due, cal))
  const s = snapWorkday(newStart, cal)
  return { start_on: s, due_on: dur === 0 ? s : addWorkdays(s, dur - 1, cal) }
}

/** Cambia el fin; nunca antes del inicio y siempre en día hábil (hacia atrás). */
export function resizeTask(start: string, newDue: string, cal: Calendar): { start_on: string; due_on: string } {
  const due = snapWorkday(newDue < start ? start : newDue, cal, -1)
  return { start_on: start, due_on: due < start ? start : due }
}

export type TreeItem = { id: number; parent_id: number | null }

/** Filas en orden: cada tarea con sus subtareas debajo (con su nivel); las de una rama plegada no se muestran. */
export function buildTree<T extends TreeItem>(items: T[], collapsed: Set<number>, keep: (i: T) => boolean = () => true): { item: T; depth: number; hasChildren: boolean }[] {
  const ids = new Set(items.map((i) => i.id))
  const children = new Map<number, T[]>()
  const roots: T[] = []
  for (const i of items) {
    if (i.parent_id && ids.has(i.parent_id)) children.set(i.parent_id, [...(children.get(i.parent_id) ?? []), i])
    else roots.push(i)
  }
  // Una tarea se muestra si cumple el filtro o si alguna de sus subtareas lo cumple.
  const visible = new Map<number, boolean>()
  const check = (i: T, depth = 0): boolean => {
    if (visible.has(i.id)) return visible.get(i.id)!
    const v = depth > 30 ? false : keep(i) || (children.get(i.id) ?? []).some((c) => check(c, depth + 1))
    visible.set(i.id, v)
    return v
  }
  const out: { item: T; depth: number; hasChildren: boolean }[] = []
  const walk = (list: T[], depth: number) => {
    for (const i of list) {
      if (!check(i)) continue
      const kids = children.get(i.id) ?? []
      out.push({ item: i, depth, hasChildren: kids.length > 0 })
      if (kids.length && !collapsed.has(i.id) && depth < 30) walk(kids, depth + 1)
    }
  }
  walk(roots, 0)
  return out
}
