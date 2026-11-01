import { useSyncExternalStore } from 'react'
import type { ChipTone } from '../components/ui'
import { api } from './api'

/** S11 · Auditorías: tipos de la API, etiquetas y qué entradas del menú ve la persona. */

export type AuditStatus = 'planificada' | 'en_ejecucion' | 'en_revision' | 'emitida' | 'revocada'
export type Verdict = 'aprobado' | 'observaciones' | 'no_aprobado'
export type ControlResult = 'pendiente' | 'cumple' | 'parcial' | 'no_cumple' | 'no_aplica'
export type Retest = 'no_iniciado' | 'pendiente' | 'corregido' | 'no_corregido'

export type AuditRow = {
  id: number
  code: string
  title: string
  client_name: string
  provider_name: string | null
  project: { id: number; name: string; key: string } | null
  auditor: string | null
  reviewer: string | null
  standards_label: string
  status: AuditStatus
  score: number | null
  verdict: Verdict | null
  valid_until: string | null
  revoked_at: string | null
  report_state: string | null
}

export type ReportRow = {
  id: number
  version: number
  status: 'vigente' | 'reemplazado' | 'revocado'
  state: 'vigente' | 'vencido' | 'reemplazado' | 'revocado'
  sha256: string
  score: number
  verdict: Verdict
  issued_at: string
  issued_by: string
  valid_until: string
  revoked_at: string | null
  revoke_reason: string | null
  verify_url: string
  auditor: string | null
}

export type Score = {
  dimensions: Record<string, number | null>
  total: number | null
  verdict: Verdict | null
  capped: boolean
  evaluated: number
  total_controls: number
  pending: number
  missing_evidence: number
  by_standard: { code: string; name: string; version: string | null; cumple: number; parcial: number; no_cumple: number; no_aplica: number; pendiente: number; score: number | null }[]
}

export type Options = {
  auditors: { id: number; name: string }[]
  reviewers: { id: number; name: string }[]
  assets: { id: number; name: string; kind: string }[]
  versions: { id: number; name: string; status: string }[]
}

export type Standard = {
  id: number
  code: string
  name: string
  version: string | null
  dimension: string
  has_levels: boolean
  controls: number
  factory: boolean
  attribution: string | null
  source_url: string | null
  levels: Record<string, number> | null
}

export type Comment = { id: number; who: string; body: string; at: string }

export const STATUS: Record<AuditStatus, [string, ChipTone]> = {
  planificada: ['Planificada', 'gris'],
  en_ejecucion: ['En ejecución', 'baja'],
  en_revision: ['En revisión', 'lila'],
  emitida: ['Emitida', 'ok'],
  revocada: ['Revocada', 'crit'],
}

export const VERDICT: Record<Verdict, [string, ChipTone]> = {
  aprobado: ['Aprobado', 'ok'],
  observaciones: ['Con observaciones', 'media'],
  no_aprobado: ['No aprobado', 'crit'],
}

export const RESULT: Record<ControlResult, [string, ChipTone]> = {
  pendiente: ['Pendiente', 'gris'],
  cumple: ['Cumple', 'ok'],
  parcial: ['Parcial', 'media'],
  no_cumple: ['No cumple', 'crit'],
  no_aplica: ['No aplica', 'gris'],
}

export const RETEST: Record<Retest, [string, ChipTone]> = {
  no_iniciado: ['No iniciado', 'gris'],
  pendiente: ['Pendiente', 'media'],
  corregido: ['Corregido', 'ok'],
  no_corregido: ['No corregido', 'crit'],
}

export const REPORT_STATE: Record<ReportRow['state'], [string, ChipTone]> = {
  vigente: ['Vigente', 'ok'],
  vencido: ['Vencido', 'media'],
  reemplazado: ['Reemplazado', 'gris'],
  revocado: ['Revocado', 'crit'],
}

export const DIMENSIONS: Record<string, string> = { seguridad: 'Seguridad', calidad: 'Calidad', dependencias: 'Dependencias', procesos: 'Procesos', cumplimiento: 'Cumplimiento' }

/** «14/10/2027» desde «2027-10-14» o una fecha ISO. */
export const dmy = (iso: string | null | undefined) => (iso ? new Date(iso.length === 10 ? `${iso}T12:00:00` : iso).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '—')

/** Nombres cortos de las normas de fábrica para la lista: «Ley 29733», «ISO 27001», «MASVS»… */
const SHORT: [RegExp, string][] = [
  [/^Ley 29733.*/, 'Ley 29733'],
  [/^Resolución SBS.*/, 'SBS 504-2021'],
  [/^ISO\/IEC 27001.*/, 'ISO 27001'],
  [/^ISO\/IEC 25010.*/, 'ISO 25010'],
  [/^OWASP Mobile Application Security Verification Standard.*/, 'MASVS'],
  [/^OWASP Top 10 para aplicaciones con LLM.*/, 'Top 10 LLM'],
  [/^OWASP API Security Top 10.*/, 'API Top 10'],
  [/^OWASP Top 10$/, 'Top 10'],
]
export const shortStandards = (label: string) =>
  label
    .split(/, (?=[A-ZÁÉÍÓÚ])/)
    .map((s) => SHORT.find(([re]) => re.test(s.trim()))?.[1] ?? s)
    .join(', ')

/** Puntaje sin decimales sobrantes: 72 o 66,4. */
export const points = (n: number | null | undefined) => (n === null || n === undefined ? '—' : Number(n).toLocaleString('es-PE', { maximumFractionDigits: 1 }))

/**
 * Qué entradas de auditorías del menú ve la persona: «Auditorías» si audita o revisa en algún proyecto
 * (o tiene auditorías), «Portal del cliente» si ve alguna auditoría como cliente auditado.
 * Se pide una vez por persona y organización; el menú se vuelve a dibujar al llegar la respuesta.
 */
type Access = { key: string; team: boolean; portal: boolean }
let access: Access = { key: '', team: false, portal: false }
const listeners = new Set<() => void>()

export function loadAuditAccess(key: string) {
  if (!key || access.key === key) return
  access = { key, team: false, portal: false }
  const done = (patch: Partial<Access>) => {
    if (access.key !== key) return
    access = { ...access, ...patch }
    listeners.forEach((l) => l())
  }
  // Consulta liviana (sin puntajes): se hace en cada carga de la aplicación.
  api.get<{ data: { team: boolean; portal: boolean } }>('/auditorias/acceso').then(({ data }) => done(data.data)).catch(() => {})
}

export const auditAccess = () => access

export function useAuditAccess(key: string): Access {
  loadAuditAccess(key)
  return useSyncExternalStore(
    (cb) => {
      listeners.add(cb)
      return () => listeners.delete(cb)
    },
    () => access,
  )
}
