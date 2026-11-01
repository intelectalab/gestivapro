import { useEffect, useState } from 'react'
import { api } from '../../lib/api'
import type { Field, IssueType } from '../../lib/projects'

/** Aviso entre pantallas: algo cambió en las incidencias del proyecto (para volver a cargar listas). */
export const ISSUES_CHANGED = 'tf:issues-changed'
export const notifyIssuesChanged = () => window.dispatchEvent(new Event(ISSUES_CHANGED))

export function useIssuesChanged(callback: () => void) {
  useEffect(() => {
    window.addEventListener(ISSUES_CHANGED, callback)
    return () => window.removeEventListener(ISSUES_CHANGED, callback)
  }, [callback])
}

export type Member = { id: number; user_id: number; name: string; email: string; role: { id: number; key: string; name: string }; since: string; is_lead: boolean }

/** Integrantes del proyecto (para elegir responsable). */
export function useMembers(key: string) {
  const [members, setMembers] = useState<Member[]>([])
  useEffect(() => {
    let alive = true
    api.get<{ data: { members: Member[] } }>(`/proyectos/${key}/equipo`).then(({ data }) => alive && setMembers(data.data.members)).catch(() => undefined)
    return () => {
      alive = false
    }
  }, [key])
  return members
}

/** Campos personalizados que aplican al tipo de incidencia elegido. */
export function fieldsFor(fields: Field[], type: IssueType | undefined): Field[] {
  return fields.filter((f) => !f.issue_type_keys?.length || (type && f.issue_type_keys.includes(type.key)))
}
