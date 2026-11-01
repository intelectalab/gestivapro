import axios, { AxiosError } from 'axios'

/**
 * Cliente de la API. La sesión viaja en una cookie que JavaScript no puede leer
 * (HttpOnly) y cada envío lleva el token CSRF que Laravel deja en XSRF-TOKEN.
 */
export const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json' },
})

let csrfReady: Promise<unknown> | null = null

function hasXsrfCookie(): boolean {
  return document.cookie.split('; ').some((c) => c.startsWith('XSRF-TOKEN='))
}

/** Pide la cookie CSRF antes del primer envío (y otra vez si venció). */
export function ensureCsrf(force = false): Promise<unknown> {
  if (force || !hasXsrfCookie()) {
    csrfReady = axios.get('/sanctum/csrf-cookie', { withCredentials: true })
  }
  return csrfReady ?? Promise.resolve()
}

api.interceptors.request.use(async (config) => {
  if (config.method && config.method.toLowerCase() !== 'get') {
    await ensureCsrf()
  }
  return config
})

api.interceptors.response.use(undefined, async (error: AxiosError) => {
  const config = error.config as (typeof error.config & { _retried?: boolean }) | undefined
  // 419: el token CSRF venció; se pide otro y se reintenta una vez.
  if (error.response?.status === 419 && config && !config._retried) {
    config._retried = true
    await ensureCsrf(true)
    return api(config)
  }
  throw error
})

export type ApiErrors = { message: string; fields: Record<string, string> ; code?: string; status?: number }

/** Convierte un error de la API en un mensaje general y mensajes por campo. */
export function readError(error: unknown): ApiErrors {
  const e = error as AxiosError<{ message?: string; errors?: Record<string, string[]>; code?: string }>
  const data = e.response?.data
  const fields: Record<string, string> = {}
  Object.entries(data?.errors ?? {}).forEach(([k, v]) => {
    fields[k] = v[0]
  })
  const message = Object.values(fields)[0] ?? data?.message ?? (e.response ? 'No se pudo completar la acción.' : 'No hay conexión con el servidor.')
  return { message, fields, code: data?.code, status: e.response?.status }
}
