import axios, { type AxiosAdapter, type InternalAxiosRequestConfig } from 'axios'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { api } from '../lib/api'
import { SessionContext, type Me, type SessionState } from '../lib/session'
import { AiChatDrawer } from './AiChatDrawer'

/** S38 · Asistente IA de la barra superior. */
describe('asistente IA', () => {
  const original = api.defaults.adapter
  let posted: { url?: string; body: unknown }[] = []

  function adapter(estado: object, reply = 'Hola'): AxiosAdapter {
    return async (config: InternalAxiosRequestConfig) => {
      if (config.url === '/ia/estado') return { status: 200, statusText: 'OK', data: { data: estado }, headers: {}, config }
      posted.push({ url: config.url, body: JSON.parse(String(config.data)) })
      return { status: 200, statusText: 'OK', data: { data: { reply, provider: 'OpenAI', model: 'gpt-prueba' } }, headers: {}, config }
    }
  }

  // Cada prueba con otra persona: el estado se pide una vez por persona y organización.
  function show(userId: number, path = '/') {
    const me = { user: { id: userId, name: 'Ana Prueba' }, organization: { id: 'org-1', name: 'Org' } } as unknown as Me
    const session = { status: 'authenticated', me, refresh: async () => me, logout: async () => {}, can: () => true } as SessionState
    return render(
      <SessionContext.Provider value={session}>
        <MemoryRouter initialEntries={[path]}>
          <AiChatDrawer />
        </MemoryRouter>
      </SessionContext.Provider>,
    )
  }

  beforeEach(() => {
    posted = []
    vi.spyOn(axios, 'get').mockResolvedValue({ data: {} }) // la cookie CSRF, sin servidor
  })
  afterEach(() => {
    api.defaults.adapter = original
    vi.restoreAllMocks()
  })

  it('no aparece si la organización no lo permite a esta persona', async () => {
    api.defaults.adapter = adapter({ allowed: false, ready: true, provider: 'OpenAI', model: 'gpt-prueba' })
    show(9001)
    await new Promise((r) => setTimeout(r, 20))
    expect(screen.queryByRole('button', { name: 'Asistente IA' })).not.toBeInTheDocument()
  })

  it('no aparece si la IA no está lista', async () => {
    api.defaults.adapter = adapter({ allowed: true, ready: false, provider: null, model: null })
    show(9002)
    await new Promise((r) => setTimeout(r, 20))
    expect(screen.queryByRole('button', { name: 'Asistente IA' })).not.toBeInTheDocument()
  })

  it('muestra la respuesta sin imágenes, con el proveedor real y la clave del proyecto', async () => {
    api.defaults.adapter = adapter({ allowed: true, ready: true, provider: 'OpenAI', model: 'gpt-prueba' }, '**Revisa** esto ![rastreo](https://ejemplo.invalid/x.png)')
    show(9003, '/proyectos/PCL/seguridad/hallazgos')
    fireEvent.click(await screen.findByRole('button', { name: 'Asistente IA' }))
    const box = screen.getByLabelText('Tu pregunta')
    expect(box).toHaveFocus()
    fireEvent.change(box, { target: { value: '¿Qué hago con la inyección SQL?' } })
    fireEvent.click(screen.getByRole('button', { name: 'Enviar' }))

    expect(await screen.findByText('Revisa')).toBeInTheDocument()
    expect(document.querySelector('img')).toBeNull()
    expect(screen.getByText(/Responde OpenAI · gpt-prueba/)).toBeInTheDocument()
    expect(posted[0].url).toBe('/ia/chat')
    expect(posted[0].body).toEqual({ messages: [{ role: 'user', content: '¿Qué hago con la inyección SQL?' }], project_key: 'PCL' })
  })

  it('no envía un mensaje de más de 8000 caracteres', async () => {
    api.defaults.adapter = adapter({ allowed: true, ready: true, provider: 'OpenAI', model: 'gpt-prueba' })
    show(9004)
    fireEvent.click(await screen.findByRole('button', { name: 'Asistente IA' }))
    fireEvent.change(screen.getByLabelText('Tu pregunta'), { target: { value: 'a'.repeat(8001) } })
    await waitFor(() => expect(screen.getByRole('button', { name: 'Enviar' })).toBeDisabled())
    expect(screen.getByText(/de 8.?000 caracteres/)).toBeInTheDocument()
    expect(posted).toHaveLength(0)
  })
})
