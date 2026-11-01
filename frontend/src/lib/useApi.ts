import { useCallback, useEffect, useState } from 'react'
import { api, readError } from './api'

/** Carga `url` (GET a la API) y permite volver a cargarla. `error` trae el mensaje de la API (por ejemplo, sin permiso). */
export function useApi<T>(url: string) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)

  const reload = useCallback(async () => {
    try {
      const { data } = await api.get<{ data: T }>(url)
      setData(data.data)
      setError(null)
    } catch (e) {
      setError(readError(e).message)
    }
  }, [url])

  useEffect(() => {
    let alive = true
    api
      .get<{ data: T }>(url)
      .then(({ data }) => alive && (setData(data.data), setError(null)))
      .catch((e) => alive && setError(readError(e).message))
    return () => {
      alive = false
    }
  }, [url])

  return { data, error, reload, setData }
}
