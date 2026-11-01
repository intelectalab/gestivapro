import { useCallback, useEffect, useState } from 'react'
import { api } from '../../lib/api'
import type { IssueRow, SprintInfo } from '../../lib/projects'
import { useIssuesChanged } from './projectHooks'

type Params = Record<string, string | number | undefined>

/**
 * Incidencias del proyecto con filtros. Se vuelven a pedir cada 30 segundos, al volver a la
 * pestaña y cuando otra pantalla avisa que algo cambió (así el tablero se mantiene al día).
 */
export function useIssues(key: string, params: Params = {}) {
  const [issues, setIssues] = useState<IssueRow[] | null>(null)
  const [sprints, setSprints] = useState<SprintInfo[]>([])
  const query = JSON.stringify(params)

  const reload = useCallback(async () => {
    const { data } = await api.get<{ data: { issues: IssueRow[]; sprints: SprintInfo[] } }>(`/proyectos/${key}/incidencias`, { params: JSON.parse(query) })
    setIssues(data.data.issues)
    setSprints(data.data.sprints)
  }, [key, query])

  useEffect(() => {
    let alive = true
    api
      .get<{ data: { issues: IssueRow[]; sprints: SprintInfo[] } }>(`/proyectos/${key}/incidencias`, { params: JSON.parse(query) })
      .then(({ data }) => {
        if (!alive) return
        setIssues(data.data.issues)
        setSprints(data.data.sprints)
      })
      .catch(() => undefined)
    const timer = setInterval(() => document.visibilityState === 'visible' && void reload().catch(() => undefined), 30_000)
    const onFocus = () => void reload().catch(() => undefined)
    window.addEventListener('focus', onFocus)
    return () => {
      alive = false
      clearInterval(timer)
      window.removeEventListener('focus', onFocus)
    }
  }, [key, query, reload])

  useIssuesChanged(useCallback(() => void reload().catch(() => undefined), [reload]))

  return { issues, setIssues, sprints, reload }
}
