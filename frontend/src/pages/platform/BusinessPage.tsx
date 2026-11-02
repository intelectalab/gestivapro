import { useState } from 'react'
import { Link } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Field, Kpi, KpiGrid, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, shortDate } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { PlatformLayout } from './PlatformPages'

/**
 * Plataforma › Negocio y planes (S14, solo superadministrador): métricas del negocio, estado del servicio,
 * planes y límites (precios de prueba hasta D-05), organizaciones que requieren atención, transferencias
 * por confirmar, devoluciones con nota de crédito, comprobantes por reenviar, registro público y textos legales.
 */

type LimitKey = 'users' | 'projects' | 'assets' | 'scan_minutes' | 'storage_gb'
type FeatureKey = 'audits' | 'portal' | 'coverage' | 'cloud'
type Plan = { key: string; name: string; price_month: string | null; price_year: string | null; limits: Record<LimitKey, number | null>; features: Record<FeatureKey, boolean>; public: boolean; orgs: number }
type Attention = { org: string; org_id: string; situation: string; since: string | null; next: string }
type Transfer = { id: number; org: string | null; plan: string; cycle: string; amount: string; note: string | null; created_at: string }
type Payment = { id: number; org: string | null; plan: string; amount: string; status: string; method: string | null; paid_at: string | null; invoice: { id: number; status: string } | null }
type PendingInvoice = { id: number; code: string; org: string | null; status: string; status_label: string; message: string | null; attempts: number }
type Legal = { kind: string; name: string; version: string; body: string; updated_at: string }
type Business = {
  metrics: { paying: number; trial: number; conversion: number | null; past_due: number; read_only: number; month_income: string; month_refunds: number; currency: string }
  service: { name: string; state: string; count?: number }[]
  plans: Plan[]
  limit_names: Record<LimitKey, string>
  feature_names: Record<FeatureKey, string>
  attention: Attention[]
  transfers: Transfer[]
  payments: Payment[]
  invoices_pending: PendingInvoice[]
  signup: { enabled: boolean }
  legal: Legal[]
  invoicing_on: boolean
}

const LIMITS: LimitKey[] = ['users', 'projects', 'assets', 'scan_minutes', 'storage_gb']
const FEATURES: FeatureKey[] = ['audits', 'portal', 'coverage', 'cloud']
const LIMIT_SHORT: Record<LimitKey, string> = { users: 'Usuarios', projects: 'Proyectos', assets: 'Activos', scan_minutes: 'Min. escaneo', storage_gb: 'Almac. (GB)' }
const FEATURE_SHORT: Record<FeatureKey, string> = { audits: 'Auditorías', portal: 'Portal', coverage: 'Cobertura', cloud: 'Nube' }
const LEGAL_KINDS: Record<string, string> = { terminos: 'Términos y condiciones', privacidad: 'Política de privacidad', tratamiento: 'Acuerdo de tratamiento de datos (Ley 29733)' }

const money = (v: string | null) => (v === null || v === '' ? '—' : `S/ ${Number(v).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`)

function serviceChip(state: string, count?: number): { tone: ChipTone; label: string } {
  switch (state) {
    case 'ok': return { tone: 'ok', label: 'Operativo' }
    case 'prueba': return { tone: 'media', label: 'Modo de prueba' }
    case 'sin_configurar': return { tone: 'gris', label: 'Sin configurar' }
    case 'apagada': return { tone: 'media', label: 'Apagada' }
    case 'pendiente': return { tone: 'media', label: `${count ?? ''} por reenviar`.trim() }
    default: return { tone: 'crit', label: 'Falla' }
  }
}

function situationTone(s: string): ChipTone {
  if (s.startsWith('Pago atrasado')) return 'crit'
  if (s.startsWith('Solo lectura') || s.startsWith('Cuenta cerrada')) return 'alta'
  return 'media'
}

const PAYMENT_STATUS: Record<string, { tone: ChipTone; label: string }> = { aprobado: { tone: 'ok', label: 'Pagado' }, reembolsado: { tone: 'gris', label: 'Devuelto' } }
const INVOICE_STATUS: Record<string, { tone: ChipTone; label: string }> = {
  aceptado: { tone: 'ok', label: 'Aceptado' }, observado: { tone: 'media', label: 'Con observaciones' }, pendiente: { tone: 'media', label: 'Pendiente' },
  enviado: { tone: 'baja', label: 'En proceso' }, rechazado: { tone: 'crit', label: 'Rechazado' }, anulado: { tone: 'gris', label: 'Anulado' },
}

/** Editar un plan: nombre, precios con IGV, límites (vacío = sin límite), módulos y si se ofrece al público. */
function PlanModal({ plan, onClose, onDone }: { plan: Plan | null; onClose: () => void; onDone: (msg: string) => void }) {
  const [v, setV] = useState<{ name: string; price_month: string; price_year: string; public: boolean; limits: Record<LimitKey, string>; features: Record<FeatureKey, boolean> } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [loadedFor, setLoadedFor] = useState<string | null>(null)
  if (plan && loadedFor !== plan.key) {
    setLoadedFor(plan.key)
    setError(null)
    setV({
      name: plan.name, price_month: plan.price_month ?? '', price_year: plan.price_year ?? '', public: plan.public,
      limits: Object.fromEntries(LIMITS.map((k) => [k, plan.limits?.[k] == null ? '' : String(plan.limits[k])])) as Record<LimitKey, string>,
      features: Object.fromEntries(FEATURES.map((k) => [k, !!plan.features?.[k]])) as Record<FeatureKey, boolean>,
    })
  }
  if (!plan && loadedFor) setLoadedFor(null)
  const fixed = plan?.key === 'prueba' || plan?.key === 'interno'
  const close = () => { setLoadedFor(null); onClose() }
  const save = async () => {
    if (!plan || !v) return
    setBusy(true)
    setError(null)
    try {
      const { data } = await api.put<{ message: string }>(`/plataforma/planes/${plan.key}`, {
        name: v.name.trim(), public: fixed ? false : v.public,
        price_month: v.price_month === '' ? null : Number(v.price_month), price_year: v.price_year === '' ? null : Number(v.price_year),
        limits: Object.fromEntries(LIMITS.map((k) => [k, v.limits[k] === '' ? null : Number(v.limits[k])])),
        features: v.features,
      })
      close()
      onDone(data.message)
    } catch (e) {
      setError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title={plan ? `Editar plan ${plan.name}` : 'Editar plan'} open={!!plan} onClose={close} footer={<><Button onClick={close}>Cancelar</Button><Button variant="primary" disabled={busy || !v?.name.trim()} onClick={() => void save()}>Guardar</Button></>}>
      {v && (
        <>
          <TextField label="Nombre" value={v.name} maxLength={60} onChange={(e) => setV({ ...v, name: e.target.value })} />
          <div className="grid-form">
            <TextField label="Precio al mes (S/, con IGV)" inputMode="decimal" value={v.price_month} onChange={(e) => setV({ ...v, price_month: e.target.value.replace(/[^\d.]/g, '') })} />
            <TextField label="Precio al año (S/, con IGV)" inputMode="decimal" value={v.price_year} onChange={(e) => setV({ ...v, price_year: e.target.value.replace(/[^\d.]/g, '') })} />
            {LIMITS.map((k) => (
              <TextField key={k} label={LIMIT_SHORT[k]} inputMode="numeric" placeholder="Sin límite" value={v.limits[k]} onChange={(e) => setV({ ...v, limits: { ...v.limits, [k]: e.target.value.replace(/\D/g, '') } })} />
            ))}
          </div>
          <Field label="Módulos incluidos">
            <div style={{ display: 'grid', gap: 6 }}>
              {FEATURES.map((k) => (
                <label key={k} style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
                  <input type="checkbox" checked={v.features[k]} onChange={(e) => setV({ ...v, features: { ...v.features, [k]: e.target.checked } })} /> {FEATURE_SHORT[k]}
                </label>
              ))}
            </div>
          </Field>
          <label style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 14, marginTop: 10 }}>
            <input type="checkbox" checked={fixed ? false : v.public} disabled={fixed} onChange={(e) => setV({ ...v, public: e.target.checked })} /> Se ofrece en «Elige tu plan»
          </label>
          {fixed && <p className="muted" style={{ fontSize: 13, margin: '6px 0 0' }}>La prueba gratuita y el uso interno no se venden: no aparecen en «Elige tu plan».</p>}
          <p className="muted" style={{ fontSize: 13 }}>Los cobros automáticos vigentes mantienen su precio hasta que la organización cambie de plan.</p>
          <Notice>{error}</Notice>
        </>
      )}
    </Modal>
  )
}

/** Plataforma › Negocio y planes (superadministrador). */
export function BusinessPage() {
  const { data, error, reload } = useApi<Business>('/plataforma/negocio')
  const [toast, setToast] = useState<string | null>(null)
  const [editPlan, setEditPlan] = useState<Plan | null>(null)
  const [extend, setExtend] = useState<Attention | null>(null)
  const [days, setDays] = useState('7')
  const [refund, setRefund] = useState<Payment | null>(null)
  const [reason, setReason] = useState('')
  const [viewLegal, setViewLegal] = useState<Legal | null>(null)
  const [newLegal, setNewLegal] = useState<{ kind: string; version: string; body: string } | null>(null)
  const [modalError, setModalError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  /** Ejecuta una acción, muestra el mensaje y recarga. Devuelve si salió bien. */
  const act = async (fn: () => Promise<{ data: { message: string } }>, inModal = false): Promise<boolean> => {
    setBusy(true)
    setModalError(null)
    try {
      setToast((await fn()).data.message)
      await reload()
      return true
    } catch (e) {
      const msg = readError(e).message
      if (inModal) setModalError(msg)
      else setToast(msg)
      return false
    } finally {
      setBusy(false)
    }
  }

  if (error && !data) {
    return <PlatformLayout title="Negocio y planes" intro=""><Notice>{error}</Notice></PlatformLayout>
  }

  const m = data?.metrics
  const planCols: Column<Plan>[] = [
    { key: 'n', title: 'Plan', render: (p) => <b>{p.name}</b> },
    { key: 'p', title: 'Precio', render: (p) => (p.price_month === null && p.price_year === null ? (p.key === 'prueba' ? 'Gratis' : '—') : <span style={{ whiteSpace: 'nowrap' }}>{money(p.price_month)} / mes<div className="muted" style={{ fontSize: 12 }}>{money(p.price_year)} / año</div></span>) },
    ...LIMITS.map((k): Column<Plan> => ({ key: k, title: LIMIT_SHORT[k], render: (p) => (p.limits?.[k] == null ? <span className="muted">Sin límite</span> : p.limits[k]) })),
    { key: 'f', title: 'Módulos', render: (p) => { const on = FEATURES.filter((k) => p.features?.[k]); return on.length ? on.map((k) => FEATURE_SHORT[k]).join(', ') : <span className="muted">Base</span> } },
    { key: 'pub', title: 'Público', render: (p) => (p.public ? 'Sí' : 'No') },
    { key: 'o', title: 'En uso', render: (p) => p.orgs },
    { key: 'e', title: '', render: (p) => <Button small onClick={() => setEditPlan(p)}>Editar</Button> },
  ]
  const attentionCols: Column<Attention>[] = [
    { key: 'o', title: 'Organización', render: (a) => <b>{a.org}</b> },
    { key: 's', title: 'Situación', render: (a) => <Chip tone={situationTone(a.situation)}>{a.situation}</Chip> },
    { key: 'd', title: 'Desde', render: (a) => shortDate(a.since) },
    { key: 'n', title: 'Qué pasa después', render: (a) => a.next },
    { key: 'a', title: '', render: (a) => (a.situation === 'Prueba por vencer' || a.situation === 'Solo lectura') && <Button small onClick={() => { setDays('7'); setModalError(null); setExtend(a) }}>Alargar prueba</Button> },
  ]
  const transferCols: Column<Transfer>[] = [
    { key: 'o', title: 'Organización', render: (t) => <b>{t.org ?? '—'}</b> },
    { key: 'p', title: 'Plan', render: (t) => `${t.plan} · ${t.cycle}` },
    { key: 'm', title: 'Monto', render: (t) => money(t.amount) },
    { key: 'n', title: 'Detalle', render: (t) => <span style={{ overflowWrap: 'anywhere' }}>{t.note ?? '—'}</span> },
    { key: 'f', title: 'Informada', render: (t) => dateTime(t.created_at) },
    {
      key: 'a', title: '', render: (t) => (
        <span style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          <Button small variant="primary" disabled={busy} onClick={() => window.confirm(`¿Confirmas que llegó la transferencia de ${t.org} por ${money(t.amount)}? Se activa el plan y se emite el comprobante.`) && void act(() => api.post(`/plataforma/pagos/${t.id}/confirmar`))}>Confirmar</Button>
          <Button small disabled={busy} onClick={() => window.confirm(`¿Marcar la transferencia de ${t.org} como no recibida?`) && void act(() => api.post(`/plataforma/pagos/${t.id}/rechazar`))}>No llegó</Button>
        </span>
      ),
    },
  ]
  const paymentCols: Column<Payment>[] = [
    { key: 'o', title: 'Organización', render: (p) => <b>{p.org ?? '—'}</b> },
    { key: 'p', title: 'Plan', render: (p) => p.plan },
    { key: 'm', title: 'Monto', render: (p) => money(p.amount) },
    { key: 'f', title: 'Forma de pago', render: (p) => p.method ?? '—' },
    { key: 'd', title: 'Fecha', render: (p) => dateTime(p.paid_at) },
    { key: 's', title: 'Estado', render: (p) => { const s = PAYMENT_STATUS[p.status] ?? { tone: 'gris' as ChipTone, label: p.status }; return <Chip tone={s.tone}>{s.label}</Chip> } },
    { key: 'c', title: 'Comprobante', render: (p) => { if (!p.invoice) return <span className="muted">—</span>; const s = INVOICE_STATUS[p.invoice.status] ?? { tone: 'gris' as ChipTone, label: p.invoice.status }; return <Chip tone={s.tone}>{s.label}</Chip> } },
    { key: 'a', title: '', render: (p) => p.status === 'aprobado' && <Button small onClick={() => { setReason(''); setModalError(null); setRefund(p) }}>Devolver…</Button> },
  ]
  const invoiceCols: Column<PendingInvoice>[] = [
    { key: 'c', title: 'Comprobante', render: (i) => <b>{i.code}</b> },
    { key: 'o', title: 'Organización', render: (i) => i.org ?? '—' },
    { key: 's', title: 'Estado', render: (i) => <Chip tone={INVOICE_STATUS[i.status]?.tone ?? 'gris'}>{i.status_label}</Chip> },
    { key: 'm', title: 'Último mensaje', render: (i) => <span className="muted" style={{ overflowWrap: 'anywhere' }}>{i.message ?? '—'}{i.attempts ? ` · ${i.attempts} intento(s)` : ''}</span> },
    { key: 'a', title: '', render: (i) => i.status !== 'rechazado' && <Button small disabled={busy} onClick={() => void act(() => api.post(`/plataforma/comprobantes/${i.id}/reintentar`))}>Reintentar</Button> },
  ]
  const legalCols: Column<Legal>[] = [
    { key: 'n', title: 'Texto', render: (l) => <b>{l.name}</b> },
    { key: 'v', title: 'Versión', render: (l) => l.version },
    { key: 'f', title: 'Publicado', render: (l) => dateTime(l.updated_at) },
    { key: 'a', title: '', render: (l) => <Button small onClick={() => setViewLegal(l)}>Ver</Button> },
  ]

  return (
    <PlatformLayout title="Negocio y planes" intro="Cómo va la venta del sistema: quién paga, quién está en prueba, qué falta cobrar y el estado de la pasarela y la facturación electrónica.">
      {data && !data.invoicing_on && (
        <Notice tone="error">
          Facturación electrónica apagada: hay que activarla antes de cobrar a clientes reales. <Link to="/plataforma/cobros">Ir a Cobros y facturación</Link>
        </Notice>
      )}
      <KpiGrid>
        <Kpi value={m ? m.paying : '…'} label="Organizaciones pagando" color="var(--info)" />
        <Kpi value={m ? m.trial : '…'} label="En prueba" />
        <Kpi value={m ? (m.conversion === null ? 'Sin datos todavía' : `${m.conversion} %`) : '…'} label="Prueba → pago (90 días)" />
        <Kpi value={m ? m.past_due : '…'} label="Con pago atrasado" color={m && m.past_due > 0 ? 'var(--danger)' : undefined} />
        <Kpi value={m ? money(m.month_income) : '…'} label={m && m.month_refunds > 0 ? `Ingreso del mes (${m.month_refunds} devuelto/s)` : 'Ingreso del mes'} />
        <Kpi value={m ? m.read_only : '…'} label="En solo lectura" color={m && m.read_only > 0 ? 'var(--warning)' : undefined} />
      </KpiGrid>

      <Card title="Estado del servicio">
        <ul style={{ listStyle: 'none', margin: 0, padding: 0, display: 'grid', gap: 8 }}>
          {(data?.service ?? []).map((s) => {
            const c = s.state === 'ok' && s.count !== undefined ? { tone: 'ok' as ChipTone, label: 'Ninguno' } : serviceChip(s.state, s.count)
            return (
              <li key={s.name} style={{ display: 'flex', justifyContent: 'space-between', gap: 10, alignItems: 'center', fontSize: 14, flexWrap: 'wrap' }}>
                <span>{s.name}</span>
                <Chip tone={c.tone}>{c.label}</Chip>
              </li>
            )
          })}
        </ul>
        <p className="muted" style={{ margin: '10px 0 0', fontSize: 13 }}>Página pública de estado: se define con el dominio (D-01). Las cuentas de Mercado Pago y Mifact se conectan en «Cobros y facturación».</p>
      </Card>

      <Card title="Planes y límites">
        <p className="muted" style={{ marginTop: 0, fontSize: 13 }}>Precios de prueba hasta que la empresa defina los reales (D-05). Vacío = sin límite. Precios con IGV incluido.</p>
        <Table columns={planCols} rows={data?.plans ?? []} rowKey={(p) => p.key} empty={data ? 'No hay planes.' : 'Cargando…'} />
      </Card>

      <Card title="Requieren atención">
        <Table columns={attentionCols} rows={data?.attention ?? []} rowKey={(a) => `${a.org_id}-${a.situation}`} empty={data ? 'Ninguna organización requiere atención.' : 'Cargando…'} />
      </Card>

      <Card title="Transferencias por confirmar">
        <Table columns={transferCols} rows={data?.transfers ?? []} rowKey={(t) => t.id} empty={data ? 'No hay transferencias por confirmar.' : 'Cargando…'} />
      </Card>

      <Card title="Pagos recientes">
        <Table columns={paymentCols} rows={data?.payments ?? []} rowKey={(p) => p.id} empty={data ? 'Todavía no hay pagos.' : 'Cargando…'} />
      </Card>

      {(data?.invoices_pending.length ?? 0) > 0 && (
        <Card title="Comprobantes por reenviar">
          <p className="muted" style={{ marginTop: 0, fontSize: 13 }}>Se reintentan solos cada pocos minutos; aquí puedes forzar el intento.</p>
          <Table columns={invoiceCols} rows={data?.invoices_pending ?? []} rowKey={(i) => i.id} />
        </Card>
      )}

      <Card title="Registro público">
        <label style={{ display: 'flex', gap: 10, alignItems: 'center', fontSize: 14 }}>
          <input type="checkbox" role="switch" checked={!!data?.signup.enabled} disabled={!data || busy} onChange={(e) => {
            const enabled = e.target.checked
            if (enabled && !window.confirm('¿Abrir el registro público? Cualquier empresa podrá crear su cuenta de prueba con los textos legales vigentes.')) return
            void act(() => api.put('/plataforma/registro', { enabled }))
          }} />
          {data?.signup.enabled ? <b>Abierto: cualquier empresa puede crear su cuenta de prueba en /registro</b> : <b>Cerrado</b>}
        </label>
        <p className="muted" style={{ margin: '8px 0 0', fontSize: 13 }}>Queda cerrado hasta que asesoría legal apruebe los textos. Para crear una organización mientras tanto, usa «Organizaciones › Nueva organización».</p>
      </Card>

      <Card title="Textos legales">
        <Table columns={legalCols} rows={data?.legal ?? []} rowKey={(l) => l.kind} empty={data ? 'No hay textos.' : 'Cargando…'} />
        <div style={{ marginTop: 10 }}>
          <Button onClick={() => { setModalError(null); setNewLegal({ kind: 'terminos', version: '', body: '' }) }}>Publicar versión nueva</Button>
        </div>
      </Card>

      <PlanModal plan={editPlan} onClose={() => setEditPlan(null)} onDone={(msg) => { setToast(msg); void reload() }} />

      <Modal title={extend ? `Alargar la prueba de ${extend.org}` : 'Alargar prueba'} open={!!extend} onClose={() => setExtend(null)} footer={<><Button onClick={() => setExtend(null)}>Cancelar</Button><Button variant="primary" disabled={busy || !(Number(days) >= 1 && Number(days) <= 60)} onClick={() => void act(() => api.post(`/plataforma/organizaciones/${extend?.org_id}/prueba`, { days: Number(days) }), true).then((ok) => ok && setExtend(null))}>Alargar</Button></>}>
        <p className="muted" style={{ marginTop: 0, fontSize: 14 }}>Útil para una demostración que necesita más tiempo. Si estaba en solo lectura, vuelve a la prueba. Una organización que ya pagó antes no recibe otra prueba.</p>
        <TextField label="Días más (1 a 60)" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value.replace(/\D/g, '').slice(0, 2))} />
        <Notice>{modalError}</Notice>
      </Modal>

      <Modal title="Devolver el pago" open={!!refund} onClose={() => setRefund(null)} footer={<><Button onClick={() => setRefund(null)}>Cancelar</Button><Button variant="primary" disabled={busy || reason.trim().length < 10} onClick={() => void act(() => api.post(`/plataforma/pagos/${refund?.id}/devolver`, { reason: reason.trim() }), true).then((ok) => ok && setRefund(null))}>Devolver</Button></>}>
        {refund && <p style={{ marginTop: 0, fontSize: 14 }}>{refund.org} · plan {refund.plan} · {money(refund.amount)}</p>}
        <p className="muted" style={{ fontSize: 14 }}>Mercado Pago devuelve el dinero y se emite la nota de crédito que anula el comprobante. No se puede deshacer.</p>
        <Field label="Motivo (va en la nota de crédito)">
          <textarea className="in" value={reason} maxLength={250} onChange={(e) => setReason(e.target.value)} placeholder="El cliente pidió la devolución dentro del plazo" />
        </Field>
        <Notice>{modalError}</Notice>
      </Modal>

      <Modal title={viewLegal ? `${viewLegal.name} · versión ${viewLegal.version}` : 'Texto legal'} open={!!viewLegal} onClose={() => setViewLegal(null)} footer={<Button onClick={() => setViewLegal(null)}>Cerrar</Button>}>
        <div style={{ whiteSpace: 'pre-wrap', fontSize: 14, maxHeight: '60vh', overflowY: 'auto', overflowWrap: 'anywhere' }}>{viewLegal?.body}</div>
      </Modal>

      <Modal title="Publicar versión nueva" open={!!newLegal} onClose={() => setNewLegal(null)} footer={<><Button onClick={() => setNewLegal(null)}>Cancelar</Button><Button variant="primary" disabled={busy || !newLegal?.version || (newLegal?.body.trim().length ?? 0) < 50} onClick={() => void act(() => api.post('/plataforma/textos-legales', newLegal), true).then((ok) => ok && setNewLegal(null))}>Publicar</Button></>}>
        {newLegal && (
          <>
            <SelectField label="Texto" value={newLegal.kind} onChange={(e) => setNewLegal({ ...newLegal, kind: e.target.value })}>
              {Object.entries(LEGAL_KINDS).map(([k, n]) => <option key={k} value={k}>{n}</option>)}
            </SelectField>
            <TextField label="Versión" placeholder="1.1" value={newLegal.version} maxLength={10} onChange={(e) => setNewLegal({ ...newLegal, version: e.target.value })} hint={`Vigente: ${data?.legal.find((l) => l.kind === newLegal.kind)?.version ?? '—'}. Usa un número nuevo.`} />
            <Field label="Texto aprobado por asesoría legal (mínimo 50 caracteres)">
              <textarea className="in" rows={10} value={newLegal.body} maxLength={100000} onChange={(e) => setNewLegal({ ...newLegal, body: e.target.value })} />
            </Field>
            <p className="muted" style={{ fontSize: 13, margin: 0 }}>Desde que se publica, los registros nuevos aceptan esta versión. Las aceptaciones anteriores se conservan.</p>
            <Notice>{modalError}</Notice>
          </>
        )}
      </Modal>

      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
