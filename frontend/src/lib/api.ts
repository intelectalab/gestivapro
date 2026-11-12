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

/**
 * S27 (UX-01): si la sesión vence mientras alguien trabaja, la pantalla pide ingresar de nuevo encima
 * (ver SessionGuard) y, si vuelve la misma persona, se repite el pedido: no se pierde lo escrito.
 * Varios pedidos que fallan a la vez esperan el mismo reingreso.
 */
type ExpiredHandler = () => Promise<boolean>
let expiredHandler: ExpiredHandler | null = null
let pendingRelogin: Promise<boolean> | null = null

export function onSessionExpired(handler: ExpiredHandler | null): void {
  expiredHandler = handler
}

api.interceptors.response.use(undefined, async (error: AxiosError) => {
  const config = error.config as (typeof error.config & { _retried?: boolean; _replayed?: boolean }) | undefined
  // 419: el token CSRF venció; se pide otro y se reintenta una vez.
  if (error.response?.status === 419 && config && !config._retried) {
    config._retried = true
    await ensureCsrf(true)
    return api(config)
  }
  // 401 fuera del ingreso: sesión vencida. Se pide ingresar de nuevo y se repite el pedido una vez.
  if (error.response?.status === 401 && config && !config._replayed && expiredHandler && !String(config.url ?? '').startsWith('/auth/')) {
    pendingRelogin ??= expiredHandler().finally(() => {
      pendingRelogin = null
    })
    if (await pendingRelogin) {
      config._replayed = true
      await ensureCsrf(true)
      return api(config)
    }
  }
  throw error
})

export type ApiErrors = { message: string; fields: Record<string, string> ; code?: string; status?: number }

/**
 * Qué decir cuando la respuesta no trae un mensaje propio (por ejemplo, la corta el servidor web o se cae
 * la conexión). Los mismos textos que da la API en backend/app/Support/Ops/ApiErrors.php.
 */
export const STATUS_MESSAGES: Record<number, string> = {
  401: 'Tu sesión terminó. Vuelve a ingresar.',
  403: 'No tienes permiso para hacer esto. Pídelo al administrador de tu organización.',
  404: 'Esa dirección no existe en el sistema.',
  405: 'Esa acción no está disponible en esta dirección.',
  413: 'El archivo es demasiado grande para subirlo. Revisa el tamaño máximo indicado junto al campo.',
  419: 'La página estuvo abierta mucho tiempo. Recárgala e intenta de nuevo.',
  429: 'Demasiados intentos. Espera un minuto y vuelve a intentar.',
  500: 'Algo falló en el servidor y ya quedó registrado. Intenta de nuevo en unos minutos.',
  502: 'El servidor tardó demasiado en responder. Intenta de nuevo en unos minutos.',
  503: 'El sistema se está actualizando. Vuelve a intentar en un minuto.',
  504: 'El servidor tardó demasiado en responder. Intenta de nuevo en unos minutos.',
}

export const NO_CONNECTION = 'No hay conexión con el servidor. Revisa tu internet e intenta de nuevo.'

/** Convierte un error de la API en un mensaje general y mensajes por campo. */
export function readError(error: unknown): ApiErrors {
  const e = error as AxiosError<{ message?: string; errors?: Record<string, string[]>; code?: string }>
  const status = e.response?.status
  // Si responde el servidor web (una página HTML) en vez de la API, no hay mensaje que leer.
  const data = typeof e.response?.data === 'object' ? e.response?.data : undefined
  const fields: Record<string, string> = {}
  Object.entries(data?.errors ?? {}).forEach(([k, v]) => {
    fields[k] = v[0]
  })
  const fallback = !e.response ? NO_CONNECTION : (status && STATUS_MESSAGES[status]) || (status && status >= 500 ? STATUS_MESSAGES[500] : 'No se pudo completar la acción. Intenta de nuevo.')
  const message = Object.values(fields)[0] ?? data?.message ?? fallback
  return { message, fields, code: data?.code, status }
}
