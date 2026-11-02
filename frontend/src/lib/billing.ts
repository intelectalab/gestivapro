/** S14 · Venta del SaaS: tipos de «Plan y pagos» y formatos (soles, fechas, uso del plan). */

export type PlanState = 'prueba' | 'activa' | 'atrasada' | 'vencida' | 'cerrada'

export type Usage = { key: string; label: string; used: number; limit: number | null; percent: number | null }

export type PlanOffer = { key: string; name: string; price_month: string | null; price_year: string | null; limits: Record<string, number | null>; features: string[] }

export type InvoiceRow = { id: number; type: string; code: string; total: string; currency: string; status: string; status_label: string; issued_on: string; pdf: boolean; xml: boolean; cdr: boolean }

export type PaymentRow = {
  id: number
  kind: string
  plan: string
  cycle: string
  amount: string
  currency: string
  status: string
  status_label: string
  method: string | null
  period: string | null
  paid_at: string | null
  created_at: string
  checkout_url: string | null
  invoice: InvoiceRow | null
}

export type BillingData = {
  org: { name: string; ruc: string | null; billing_name: string | null; billing_address: string | null; billing_email: string | null; billing_dni: string | null }
  state: PlanState | null
  state_label: string | null
  read_only: boolean
  plan: { key: string; name: string }
  cycle: 'mensual' | 'anual'
  pending_plan: string | null
  trial_ends_on: string | null
  paid_until: string | null
  past_due_since: string | null
  delete_after: string | null
  grace_days: number
  auto_charge: boolean
  usage: Usage[]
  warn_percent: number
  plans: PlanOffer[]
  limit_names: Record<string, string>
  gateway: { configured: boolean; sandbox: boolean }
  /** Facturación electrónica activa: apagada, los pagos no generan comprobante. */
  invoicing_on: boolean
  transfer_instructions: string
  payments: PaymentRow[]
  credit_notes: InvoiceRow[]
  consents: { kind: string; version: string; accepted_at: string }[]
}

/** Plan que llega en la apariencia: el menú y la barra de aviso lo usan. */
export type PlanLook = { name: string; features: Record<string, boolean>; state: PlanState | null; read_only: boolean; trial_ends_on: string | null; past_due_since: string | null }

/** «S/ 299.00» (precios con IGV). */
export function soles(amount: string | number | null | undefined): string {
  if (amount === null || amount === undefined || amount === '') return '—'
  return `S/ ${Number(amount).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

/** dd/mm/aaaa a partir de una fecha ISO (sin correrse de día por la zona horaria). */
export function ddmmyyyy(iso: string | null | undefined): string {
  if (!iso) return '—'
  const [y, m, d] = iso.slice(0, 10).split('-')
  return `${d}/${m}/${y}`
}

/** Días que faltan hasta una fecha (0 = hoy, negativo = ya pasó). */
export function daysUntil(iso: string, today: Date = new Date()): number {
  const [y, m, d] = iso.slice(0, 10).split('-').map(Number)
  const target = Date.UTC(y, m - 1, d)
  const now = Date.UTC(today.getFullYear(), today.getMonth(), today.getDate())
  return Math.round((target - now) / 86400000)
}

/** Color de la barra de uso: normal, aviso desde el porcentaje de aviso, rojo al 100 %. */
export function usageTone(u: Usage, warnPercent: number): 'ok' | 'warn' | 'full' | 'free' {
  if (u.limit === null || u.percent === null) return 'free'
  if (u.percent >= 100) return 'full'
  return u.percent >= warnPercent ? 'warn' : 'ok'
}

/** «412 de 600», «1,2 de 5 GB» o «3 · sin límite». */
export function usageText(u: Usage): string {
  const fmt = (n: number) => n.toLocaleString('es-PE', { maximumFractionDigits: 2 })
  const unit = u.key === 'storage_gb' ? ' GB' : ''
  return u.limit === null ? `${fmt(u.used)}${unit} · sin límite` : `${fmt(u.used)} de ${fmt(u.limit)}${unit}`
}

/** Texto de un límite en la tarjeta del plan. */
export function limitText(key: string, value: number | null | undefined, name: string): string {
  if (value === null || value === undefined) return `${name}: sin límite`
  return key === 'storage_gb' ? `${name}: ${value} GB` : `${name}: ${value.toLocaleString('es-PE')}`
}

/** Tono del chip de estado del plan. */
export function stateTone(state: PlanState | null): 'ok' | 'media' | 'alta' | 'crit' | 'gris' {
  switch (state) {
    case 'activa': return 'ok'
    case 'prueba': return 'media'
    case 'atrasada': return 'alta'
    case 'vencida':
    case 'cerrada': return 'crit'
    default: return 'gris'
  }
}

/** Tono del chip del estado SUNAT del comprobante. */
export function sunatTone(status: string): 'ok' | 'media' | 'crit' | 'gris' {
  if (status === 'aceptado' || status === 'observado') return 'ok'
  if (status === 'rechazado' || status === 'anulado') return 'crit'
  return status === 'pendiente' || status === 'enviado' ? 'media' : 'gris'
}
