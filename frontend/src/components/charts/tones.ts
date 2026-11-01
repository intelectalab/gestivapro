/** Color por tono (prioridad, semáforo o estado); sin tono, el color de una sola serie. */
const TONE: Record<string, string> = {
  critica: 'var(--viz-crit)', crit: 'var(--viz-crit)', rojo: 'var(--viz-crit)',
  alta: 'var(--viz-alta)',
  media: 'var(--viz-media)', ambar: 'var(--viz-media)',
  baja: 'var(--viz-baja)',
  ok: 'var(--viz-ok)', verde: 'var(--viz-ok)',
  gris: 'var(--viz-gris)',
}
export const toneColor = (tone?: string) => (tone && TONE[tone]) || 'var(--viz-1)'
