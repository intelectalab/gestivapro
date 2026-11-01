export type Filters = { projects?: string[]; from?: string; to?: string; assignee_id?: number; priority?: string; state?: string; q?: string }

/** Dirección de descarga con los mismos filtros (la cookie de sesión viaja sola: misma dirección). */
export function exportUrl(key: string, format: 'pdf' | 'xlsx' | 'csv', f: Filters = {}) {
  const q = new URLSearchParams()
  f.projects?.forEach((p) => q.append('projects[]', p))
  for (const k of ['from', 'to', 'assignee_id', 'priority', 'state', 'q'] as const) {
    if (f[k] !== undefined && f[k] !== '' && f[k] !== null) q.set(k, String(f[k]))
  }
  const s = q.toString()
  return `/api/reportes/${key}/descargar.${format}${s ? `?${s}` : ''}`
}

