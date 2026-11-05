import { AxiosError, AxiosHeaders, type AxiosResponse } from 'axios'
import { NO_CONNECTION, readError, STATUS_MESSAGES } from './api'

function failure(status?: number, data?: unknown): AxiosError {
  const response = status ? ({ status, data, statusText: '', headers: {}, config: { headers: new AxiosHeaders() } } as AxiosResponse) : undefined
  return new AxiosError('falla', undefined, undefined, undefined, response)
}

describe('mensajes de error', () => {
  it('usa el mensaje propio de la API y el primero de los campos', () => {
    expect(readError(failure(404, { message: 'No encontramos ese proyecto.' })).message).toBe('No encontramos ese proyecto.')
    expect(readError(failure(422, { message: 'x', errors: { name: ['Escribe un nombre.'] } })).message).toBe('Escribe un nombre.')
  })

  it('sin mensaje (página del servidor web o sin internet) explica qué pasó según el tipo', () => {
    expect(readError(failure(413, '<html>413</html>')).message).toBe(STATUS_MESSAGES[413])
    expect(readError(failure(504, '<html>504</html>')).message).toBe(STATUS_MESSAGES[504])
    expect(readError(failure(500)).message).toBe(STATUS_MESSAGES[500])
    expect(readError(failure(507)).message).toBe(STATUS_MESSAGES[500])
    expect(readError(failure()).message).toBe(NO_CONNECTION)
  })
})
