import { useState } from 'react'
import { Button } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import type { Data, Run } from './VerificationPage'

const n = (v: number) => v.toLocaleString('es-PE')

/** Quién puede pausar, detener o reanudar: quien puede correr ese análisis. */
function canControl(r: Run, can: Data['can']): boolean {
  return r.kind === 'completa' ? can.full : r.kind === 'hallazgos' ? !!can.findings : can.progress
}

/** «Va gastando cerca de US$ 3.20 (980 000 tokens). 10 partes ya enviadas también se cobran.» */
function spentText(r: Run): string {
  const usd = r.spent_usd ? `cerca de US$ ${r.spent_usd.toFixed(2)} (${n(r.tokens_used)} tokens)` : r.tokens_used ? `${n(r.tokens_used)} tokens` : 'nada todavía'
  const sending = r.sending ? ` ${r.sending === 1 ? 'Hay 1 parte ya enviada a la IA, que' : `Hay ${n(r.sending)} partes ya enviadas a la IA, que`} se ${r.sending === 1 ? 'puede' : 'pueden'} cobrar igual.` : ''
  return `Lleva gastado: ${usd}.${sending}`
}

/**
 * D-TAR · Pausar, reanudar, detener y eliminar un análisis con IA, en su fila y en su resultado. Detener y eliminar piden
 * confirmación; al detener se dice cuánto va gastado.
 */
export function RunActions({ run: r, can, onDone, onDeleted }: { run: Run; can: Data['can']; onDone: (message: string) => Promise<unknown> | void; onDeleted?: () => void }) {
  const { project } = useProject()
  const [busy, setBusy] = useState(false)
  const url = `/proyectos/${project.key}/verificacion-ia/${r.id}`
  const live = r.status === 'en_cola' || r.status === 'corriendo'
  const waiting = r.status === 'pausado' || r.status === 'en_tope'
  const deletable = can.full && (r.status === 'cancelado' || r.status === 'fallo')
  if (!deletable && !((live || waiting) && canControl(r, can))) return null

  async function act(call: () => Promise<{ data: { message: string } }>, confirmText?: string) {
    if (confirmText && !window.confirm(confirmText)) return false
    setBusy(true)
    try {
      await onDone((await call()).data.message)
      return true
    } catch (e) {
      await onDone(readError(e).message)
      return false
    } finally { setBusy(false) }
  }
  const stop = () => act(() => api.post(`${url}/detener`), `¿Detener este análisis para siempre?\n\n${spentText(r)}\n\nLo que la IA ya respondió queda en el resultado, marcado como incompleto. Si quieres seguir después, usa «Pausar».`)
  const remove = async () => {
    if (await act(() => api.delete(url), '¿Eliminar este análisis y sus resultados? No se puede deshacer.\n\nEl consumo de IA y la bitácora se conservan.')) onDeleted?.()
  }

  return (
    <>
      {live && <Button small disabled={busy} aria-label={`Pausar el análisis ${r.id}`} onClick={() => void act(() => api.post(`${url}/pausar`))}>Pausar</Button>}
      {waiting && <Button small variant="primary" disabled={busy} aria-label={`Reanudar el análisis ${r.id}`} onClick={() => void act(() => api.post(`${url}/reanudar`))}>Reanudar</Button>}
      {(live || waiting) && <Button small disabled={busy} aria-label={`Detener el análisis ${r.id}`} onClick={() => void stop()}>Detener</Button>}
      {deletable && <Button small disabled={busy} aria-label={`Eliminar el análisis ${r.id}`} onClick={() => void remove()}>Eliminar</Button>}
    </>
  )
}
