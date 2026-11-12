import { useCallback, useEffect, useState } from 'react'
import { api, readError } from './api'

/** Carga `url` (GET a la API) y permite volver a cargarla. `error` trae el mensaje de la API (por ejemplo, sin permiso). */
export function useApi<T>(url: string) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  const reload = useCallback(async () => {
    if (!url) return
    setLoading(true)
    try {
      const { data } = await api.get<{ data: T }>(url)
      setData(data.data)
      setError(null)
    } catch (e) {
      setError(readError(e).message)
    } finally {
      setLoading(false)
    }
  }, [url])

  useEffect(() => {
    let alive = true
    // Sin dirección no se pide nada (por ejemplo, un formulario que solo a veces parte de datos existentes).
    if (!url) {
      setLoading(false)
      return
    }
    setLoading(true)
    api
      .get<{ data: T }>(url)
      .then(({ data }) => alive && (setData(data.data), setError(null)))
      .catch((e) => alive && setError(readError(e).message))
      .finally(() => alive && setLoading(false))
    return () => {
      alive = false
    }
  }, [url])

  return { data, error, loading, reload, setData }
}
