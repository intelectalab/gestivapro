import { createContext, useContext } from 'react'

export type Me = {
  user: { id: number; name: string; email: string; theme: 'claro' | 'oscuro' | 'auto'; is_platform_admin: boolean; mfa_enabled: boolean }
  organization: { id: string; name: string } | null
  role: { key: string; name: string } | null
  permissions: string[]
  memberships: { org_id: string; name: string; kind: string; role: string }[]
  requires: { password_change: boolean; mfa_setup: boolean; org_choice: boolean }
  password_min_length: number
}

export type SessionState = {
  status: 'loading' | 'guest' | 'authenticated'
  me: Me | null
  refresh: () => Promise<Me | null>
  logout: () => Promise<void>
  can: (permission: string) => boolean
}

export const SessionContext = createContext<SessionState>({
  status: 'loading',
  me: null,
  refresh: async () => null,
  logout: async () => {},
  can: () => false,
})

export function useSession(): SessionState {
  return useContext(SessionContext)
}

/** Iniciales para el avatar: «Carla Mendoza» → «CM». */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]!.toUpperCase())
    .join('')
}
