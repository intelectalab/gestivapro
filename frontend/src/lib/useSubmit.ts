import { useState } from 'react'
import { readError, type ApiErrors } from './api'

/**
 * Envía un formulario y guarda el estado: ocupado, error general, errores por campo y mensaje de éxito.
 * `run` devuelve true si salió bien.
 */
export function useSubmit() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<ApiErrors | null>(null)
  const [ok, setOk] = useState<string | null>(null)

  async function run(action: () => Promise<string | void>): Promise<boolean> {
    setBusy(true)
    setError(null)
    setOk(null)
    try {
      const message = await action()
      if (message) setOk(message)
      return true
    } catch (e) {
      setError(readError(e))
      return false
    } finally {
      setBusy(false)
    }
  }

  return { busy, error, ok, run, setOk, setError, field: (name: string) => error?.fields[name] }
}
