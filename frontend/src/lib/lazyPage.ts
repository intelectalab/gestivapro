import { lazy, type ComponentType } from 'react'

const RELOAD_FLAG = 'gp-chunk-reload'

/**
 * S36 · D-36-5: carga una pantalla recién cuando se abre (su sección va en un archivo aparte).
 * Si el archivo ya no existe porque se publicó una versión nueva mientras la pestaña seguía abierta,
 * recarga la página una sola vez para traer la versión nueva en lugar de mostrar un error.
 */
export function lazyPage<M, P extends object = object>(load: () => Promise<M>, pick: (m: M) => ComponentType<P>) {
  return lazy(async () => {
    try {
      const mod = await load()
      try { sessionStorage.removeItem(RELOAD_FLAG) } catch { /* sin almacenamiento: no pasa nada */ }
      return { default: pick(mod) }
    } catch (error) {
      let reloaded = false
      try { reloaded = sessionStorage.getItem(RELOAD_FLAG) === '1'; sessionStorage.setItem(RELOAD_FLAG, '1') } catch { reloaded = true }
      if (!reloaded) {
        window.location.reload()
        return new Promise<never>(() => {})
      }
      throw error
    }
  })
}
