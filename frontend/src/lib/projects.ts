import { createContext, useContext } from 'react'
import type { ChipTone } from '../components/ui'

export type State = { id: number; name: string; category: 'pendiente' | 'en_curso' | 'terminado'; wip_limit: number | null; allowed_role_keys: string[] | null; position: number }
export type Transition = { id: number; from_state_id: number | null; to_state_id: number; rule: 'approval' | 'criteria' }
export type Label = { id: number; name: string; color: string }
export type IssueType = { id: number; key: string; name: string; color: string }
export type Field = { id: number; name: string; type: 'text' | 'number' | 'date' | 'list' | 'checkbox'; options: string[] | null; issue_type_keys: string[] | null; required: boolean; position: number }
export type SprintInfo = { id: number; name: string; goal: string | null; status: 'planificado' | 'activo' | 'cerrado'; starts_on: string | null; ends_on: string | null }

export type ProjectDetail = {
  key: string
  name: string
  description: string | null
  methodology: 'scrum' | 'kanban' | 'cascada'
  lifecycle: string
  sprint_days: number
  visibility: 'privado' | 'organizacion' | 'equipo'
  status: 'activo' | 'pausado' | 'finalizado' | 'archivado'
  category: string
  client_name: string | null
  require_acceptance: boolean
  apply_delivery_standard: boolean
  block_closing_blocked?: boolean
  lead: { id: number; name: string } | null
  permissions: string[]
  my_role: string | null
  states: State[]
  transitions: Transition[]
  labels: Label[]
  components: { id: number; name: string; description: string | null }[]
  fields: Field[]
  types: IssueType[]
  summary: {
    total: number
    done: number
    progress: number
    in_progress: number
    open: number
    overdue: number
    sprint: null | { id: number; name: string; goal: string | null; issues: number; issues_done: number; points: number; points_done: number; days_total: number | null; days_elapsed: number | null }
  }
}

export type IssueRow = {
  id: number
  number: number
  key: string
  title: string
  type: IssueType | null
  status_id: number
  priority: Priority
  assignee: { id: number; name: string } | null
  sprint_id: number | null
  points: number | null
  due_on: string | null
  start_on?: string | null
  row_version?: number
  estimate_hours?: number | null
  rank: number
  labels: Label[]
  parent_number: number | null
  subtasks_count: number | null
  criteria_total: number
  criteria_done: number
  /** S46: código de la historia del kit (ENT-01), vigente o retirada, y si hay que volver a verificarla. */
  kit_code?: string | null
  kit_status?: 'vigente' | 'retirada' | null
  kit_needs_review?: boolean
}

export type IssueDep = { dependency_id: number; number: number; key: string; title: string; status: string | null; done: boolean }

export type IssueDetail = IssueRow & {
  description: string | null
  acceptance_criteria: { text: string; done: boolean }[]
  custom_values: Record<string, string | number | boolean>
  component_id: number | null
  reporter: string | null
  sprint: string | null
  parent: { number: number; key: string; title: string } | null
  created_at: string
  subtasks: { number: number; key: string; title: string; status: string; done: boolean; assignee: string | null }[]
  comments: { id: number; user: string | null; mine: boolean; body: string; at: string; edited: boolean }[]
  activity: { at: string; user: string; summary: string }[]
  can_edit: boolean
  version: { id: number; name: string } | null
  version_options: { id: number; name: string; status: string }[]
  requirements: { id: number; key: string; number: number; title: string }[]
  covered_by: { key: string; number: number; title: string }[]
  requirement_options: { id: number; key: string; title: string }[]
  blocked_by: IssueDep[]
  blocks: IssueDep[]
  following: boolean
  followers: number
  mentionable: { id: number; name: string }[]
  time: { minutes: number; mine_running: boolean; can_log: boolean }
  code: null | { pull_requests: { number: number; title: string; state: string; url: string | null }[]; commits: { short: string; message: string; url: string | null }[] }
}

export type Priority = 'critica' | 'alta' | 'media' | 'baja'

export const PRIORITIES: { key: Priority; label: string; tone: ChipTone }[] = [
  { key: 'critica', label: 'Crítica', tone: 'crit' },
  { key: 'alta', label: 'Alta', tone: 'alta' },
  { key: 'media', label: 'Media', tone: 'media' },
  { key: 'baja', label: 'Baja', tone: 'baja' },
]

export const priority = (p: Priority) => PRIORITIES.find((x) => x.key === p) ?? PRIORITIES[2]

export const METHODOLOGY: Record<string, string> = { scrum: 'Scrum', kanban: 'Kanban', cascada: 'Cascada' }

export const CATEGORY_TONE: Record<State['category'], ChipTone> = { pendiente: 'gris', en_curso: 'baja', terminado: 'ok' }

export const shortDate = (iso: string | null) => (iso ? new Date(iso + (iso.length === 10 ? 'T12:00:00' : '')).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' }) : '—')

/** «Hoy 10:02», «Ayer 17:20» o la fecha corta. */
export function when(iso: string | null): string {
  if (!iso) return '—'
  const d = new Date(iso)
  const time = d.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit', hour12: false })
  const days = Math.round((new Date(new Date().toDateString()).getTime() - new Date(d.toDateString()).getTime()) / 86400000)
  if (days === 0) return `Hoy ${time}`
  if (days === 1) return `Ayer ${time}`
  return shortDate(iso)
}

/** S46: título tachado si el kit retiró la historia (nunca se borra). */
export const kitTitleStyle = (issue: { kit_status?: string | null }) => (issue.kit_status === 'retirada' ? { textDecoration: 'line-through' } : undefined)

export const dateTime = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '—')

/** Posición entre dos tarjetas (para ordenar arrastrando). */
export function rankBetween(before: number | undefined, after: number | undefined): number {
  if (before === undefined && after === undefined) return 1000
  if (before === undefined) return (after as number) - 1000
  if (after === undefined) return before + 1000
  return (before + after) / 2
}

/** Rediseño «sello»: datos de la cabecera del proyecto. Nulos si la persona no ve la seguridad del proyecto. */
export type ProjectHeader = {
  standard: null | { light: 'rojo' | 'ambar' | 'verde'; pass_count: number; fail_count: number; missing_count: number; total: number; blocking_count: number; allows_production: boolean; version: string | null }
  findings: null | { open: number; critical: number; high: number; to_verify: number; overdue: number; last_scan_at: string | null }
}

type ProjectContextValue = { project: ProjectDetail; header: ProjectHeader | null; reload: () => Promise<void>; can: (p: string) => boolean }

export const ProjectContext = createContext<ProjectContextValue | null>(null)

export function useProject(): ProjectContextValue {
  const ctx = useContext(ProjectContext)
  if (!ctx) throw new Error('useProject fuera de un proyecto')
  return ctx
}

/** Clave sugerida a partir del nombre: «Portal de Pagos PCL» → «PDPP» (2 a 10 letras). */
export function suggestKey(name: string): string {
  const words = name.normalize('NFD').replace(/[̀-ͯ]/g, '').toUpperCase().replace(/[^A-Z\s]/g, ' ').split(/\s+/).filter(Boolean)
  const key = words.length > 1 ? words.map((w) => w[0]).join('') : (words[0] ?? '').slice(0, 4)
  return key.slice(0, 10)
}
