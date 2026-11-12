import axios, { AxiosError, AxiosHeaders, type AxiosAdapter, type InternalAxiosRequestConfig } from 'axios'
import { api, onSessionExpired } from './api'

/** S27 (UX-01): si la sesión vence, se pide ingresar de nuevo y el pedido se repite; no se pierde lo escrito. */
describe('sesión vencida', () => {
  const original = api.defaults.adapter
  let calls: string[] = []

  function adapter(failFirst: boolean): AxiosAdapter {
    let failed = false
    return async (config: InternalAxiosRequestConfig) => {
      calls.push(`${config.method} ${config.url}`)
      if (failFirst && !failed && config.url === '/incidencias/1') {
        failed = true
        const response = { status: 401, statusText: '', data: { message: 'No autenticado.' }, headers: {}, config }
        throw new AxiosError('401', 'ERR_BAD_REQUEST', config, undefined, response)
      }
      return { status: 200, statusText: 'OK', data: { data: { ok: true, body: config.data } }, headers: {}, config }
    }
  }

  beforeEach(() => {
    calls = []
    vi.spyOn(axios, 'get').mockResolvedValue({ data: {} }) // la cookie CSRF, sin servidor
  })
  afterEach(() => {
    api.defaults.adapter = original
    onSessionExpired(null)
    vi.restoreAllMocks()
  })

  it('repite el guardado con lo escrito cuando vuelve a ingresar la misma persona', async () => {
    api.defaults.adapter = adapter(true)
    const relogin = vi.fn(async () => true)
    onSessionExpired(relogin)
    const res = await api.patch('/incidencias/1', { description: 'texto largo que no se pierde' }, { headers: new AxiosHeaders() })
    expect(relogin).toHaveBeenCalledTimes(1)
    expect(res.data.data.body).toContain('texto largo que no se pierde')
    expect(calls.filter((c) => c === 'patch /incidencias/1')).toHaveLength(2)
  })

  it('si no vuelve a ingresar (o entra otra persona), el pedido falla y no se repite', async () => {
    api.defaults.adapter = adapter(true)
    onSessionExpired(async () => false)
    await expect(api.patch('/incidencias/1', { description: 'x' })).rejects.toBeInstanceOf(AxiosError)
    expect(calls.filter((c) => c === 'patch /incidencias/1')).toHaveLength(1)
  })

  it('los pedidos del propio ingreso no abren la ventana', async () => {
    const relogin = vi.fn(async () => true)
    onSessionExpired(relogin)
    api.defaults.adapter = async (config) => {
      throw new AxiosError('401', 'ERR_BAD_REQUEST', config, undefined, { status: 401, statusText: '', data: {}, headers: {}, config })
    }
    await expect(api.post('/auth/ingresar', {})).rejects.toBeInstanceOf(AxiosError)
    expect(relogin).not.toHaveBeenCalled()
  })
})
