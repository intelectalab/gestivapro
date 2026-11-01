import axios from 'axios'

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
