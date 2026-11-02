import { useEffect, useState } from 'react'
import { api } from '../../lib/api'
import type { ChipTone } from '../../components/ui'

export type Light = 'rojo' | 'ambar' | 'verde'

export const LIGHT: Record<Light, string> = { rojo: 'En rojo · no puede pasar a Producción', ambar: 'En ámbar · faltan evidencias', verde: 'En verde · lista para Producción' }
export const LIGHT_SHORT: Record<Light, string> = { rojo: 'Rojo', ambar: 'Ámbar', verde: 'Verde' }

export type PointResult = 'cumple' | 'falla' | 'sin_evidencia' | 'pendiente'
export const RESULT: Record<PointResult, [string, ChipTone]> = {
  cumple: ['Cumple', 'ok'],
  falla: ['Falla', 'crit'],
  sin_evidencia: ['Sin evidencia', 'media'],
  pendiente: ['Pendiente', 'gris'],
}
export const KIND: Record<string, string> = { auto: 'Automático', manual: 'Manual', mixed: 'Mixto (automático + evidencia)' }

/** «2026-11-05» → «05/11/2026». */
export const dmy = (iso: string | null | undefined) => (iso ? new Date(iso.slice(0, 10) + 'T12:00:00').toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '—')

/** Días que faltan para una fecha (negativo si ya pasó). */
export function daysUntil(iso: string): number {
  const today = new Date()
  today.setHours(12, 0, 0, 0)
  return Math.round((new Date(iso.slice(0, 10) + 'T12:00:00').getTime() - today.getTime()) / 86_400_000)
}

export function untilLabel(iso: string): string {
  const d = daysUntil(iso)
  if (d === 0) return 'es hoy'
  if (d === 1) return 'falta 1 día'
  if (d > 1) return `faltan ${d} días`
  return d === -1 ? 'venció ayer' : `venció hace ${-d} días`
}

/** «Hace 5 min», «Hace 3 h», «Ayer», «12/10». */
export function ago(iso: string): string {
  const s = (Date.now() - new Date(iso).getTime()) / 1000
  if (s < 60) return 'Ahora'
  if (s < 3600) return `Hace ${Math.floor(s / 60)} min`
  if (s < 86_400) return `Hace ${Math.floor(s / 3600)} h`
  if (s < 172_800) return 'Ayer'
  return new Date(iso).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' })
}

/** Aviso a la API de que se leyó, sin esperar ni mostrar errores (la campana se refresca sola). */
export const markRead = (id: number) => api.post(`/avisos/${id}/leido`).catch(() => undefined)

/** Semáforo de entrega de un proyecto, como lo devuelve /entregas. */
export type DeliveryLight = { key: string; light: Light; version: string | null; date: string | null; findings: number; pass_count: number }

/**
 * Semáforo de entrega de los proyectos que la persona puede ver con seguridad (los demás no aparecen).
 * Si no tiene permiso o falla, queda vacío: la pantalla muestra «—».
 */
export function useDeliveryLights(): Record<string, DeliveryLight> {
  const [lights, setLights] = useState<Record<string, DeliveryLight>>({})
  useEffect(() => {
    let alive = true
    api.get<{ data: { rows: DeliveryLight[] } }>('/entregas')
      .then(({ data }) => alive && setLights(Object.fromEntries(data.data.rows.map((r) => [r.key, r]))))
      .catch(() => undefined)
    return () => {
      alive = false
    }
  }, [])
  return lights
}
