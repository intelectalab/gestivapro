import { useCallback, useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router'
import { isAxiosError } from 'axios'
import { Modal, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Chip, Table } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { ddmmyyyy, limitText, soles, stateTone, sunatTone, usageText, usageTone, type BillingData, type InvoiceRow, type PaymentRow, type PlanOffer } from '../../lib/billing'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import './billing.css'

type Cycle = 'mensual' | 'anual'
type Mode = 'suscripcion' | 'periodo' | 'transferencia'

async function blobError(e: unknown): Promise<string> {
  if (isAxiosError(e) && e.response?.data instanceof Blob) {
    try {
      return (JSON.parse(await e.response.data.text()) as { message?: string }).message ?? 'No se pudo descargar.'
    } catch {
      return 'No se pudo descargar.'
    }
  }
  return readError(e).message
}

/** Lo que dice la tarjeta «Plan actual» según la situación del cobro. */
function planNote(d: BillingData): string {
  switch (d.state) {
    case 'prueba': return `La prueba termina el ${ddmmyyyy(d.trial_ends_on)}. Al vencer sin pago, la cuenta pasa a solo lectura.`
    case 'activa': return d.auto_charge ? `Pagado hasta el ${ddmmyyyy(d.paid_until)}. Próximo cobro automático el ${ddmmyyyy(d.paid_until)}.` : `Pagado hasta el ${ddmmyyyy(d.paid_until)}. Antes de esa fecha paga el siguiente periodo.`
    case 'atrasada': return `No se pudo cobrar desde el ${ddmmyyyy(d.past_due_since)}. Mercado Pago lo reintenta; a los ${d.grace_days} días sin pago la cuenta pasa a solo lectura.`
    case 'vencida': return `La cuenta está en solo lectura: se puede ver y exportar, pero no crear ni cambiar nada. Elige un plan y paga para seguir.${d.delete_after ? ` Si no hay pago, los datos se borran el ${ddmmyyyy(d.delete_after)}.` : ''}`
    case 'cerrada': return `La cuenta está cerrada y en solo lectura. Se borra el ${ddmmyyyy(d.delete_after)}; puedes reactivarla antes.`
    default: return ''
  }
}

/** Organización › Plan, pagos y cuenta (S14-3 a S14-6). Solo el administrador de una organización SaaS. */
export function PlanPage() {
  const { data, error, reload } = useApi<BillingData>('/plan')
  const [toast, setToast] = useState<string | null>(null)
  const [cycle, setCycle] = useState<Cycle>('mensual')
  const [paying, setPaying] = useState<PlanOffer | null>(null)
  const [exporting, setExporting] = useState(false)
  const [closing, setClosing] = useState(false)
  const [params, setParams] = useSearchParams()
  const checked = useRef(false)
  const clearToast = useCallback(() => setToast(null), [])

  // Al volver de Mercado Pago se revisa una vez si el pago ya llegó (en local no llegan los avisos).
  useEffect(() => {
    if (params.get('volver') !== '1' || checked.current) return
    checked.current = true
    api.post<{ message: string }>('/plan/revisar').then(({ data }) => setToast(data.message)).catch((e) => setToast(readError(e).message)).finally(() => {
      setParams({}, { replace: true })
      void reload()
    })
  }, [params, setParams, reload])

  useEffect(() => {
    if (data?.cycle) setCycle(data.cycle)
  }, [data?.cycle])

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try {
      setToast((await fn()).data.message)
    } catch (e) {
      setToast(readError(e).message)
    }
    await reload()
  }

  return (
    <AppShell crumb="Proyectos › Organización" title="Plan, pagos y cuenta" actions={<span />}>
      {error && <Notice>{error}</Notice>}
      {!data && !error && <p className="muted">Cargando…</p>}
      {data && (
        <div className="billing">
          <div className="billing-top">
            <section className="card card-sec billing-current">
              <div className="billing-eyebrow">PLAN ACTUAL</div>
              <div className="billing-plan-name">
                <h2>{data.state === 'prueba' ? 'Prueba gratuita' : data.plan.name}</h2>
                {data.state_label && <Chip tone={stateTone(data.state)}>{data.state_label}</Chip>}
                {data.cycle === 'anual' && data.state !== 'prueba' && <Chip>Anual</Chip>}
              </div>
              <p>{planNote(data)}</p>
              {data.pending_plan && <p className="muted">En el próximo cobro pasas al plan {data.pending_plan}.</p>}
              {data.state === 'cerrada' && <Button variant="primary" onClick={() => void act(() => api.post('/plan/reactivar'))}>Reactivar la cuenta</Button>}
            </section>
            <section className="card card-sec billing-usage" aria-label="Uso del plan">
              <div className="billing-usage-grid">
                {data.usage.map((u) => {
                  const tone = usageTone(u, data.warn_percent)
                  return (
                    <div key={u.key} className="billing-meter">
                      <div>{u.label} · {usageText(u)}</div>
                      <div className={`bar billing-bar-${tone}`} role="progressbar" aria-label={u.label} aria-valuenow={u.percent ?? 0} aria-valuemin={0} aria-valuemax={100}>
                        <i style={{ width: `${Math.min(100, u.percent ?? 0)}%` }} />
                      </div>
                      {tone === 'warn' && <small className="muted">Aviso al {data.warn_percent} %</small>}
                      {tone === 'full' && <small className="billing-full">Límite alcanzado</small>}
                    </div>
                  )
                })}
                <p className="muted billing-usage-note">Al 100 % solo se bloquea crear lo nuevo; lo existente sigue funcionando.</p>
              </div>
            </section>
          </div>

          <div className="billing-head">
            <h2>Elige tu plan</h2>
            <div className="billing-cycle" role="radiogroup" aria-label="Forma de cobro">
              {(['mensual', 'anual'] as Cycle[]).map((c) => (
                <button key={c} type="button" role="radio" aria-checked={cycle === c} className={cycle === c ? 'on' : ''} onClick={() => setCycle(c)}>{c === 'mensual' ? 'Mensual' : 'Anual'}</button>
              ))}
            </div>
          </div>
          <div className="billing-plans">
            {data.plans.map((p) => {
              const current = p.key === data.plan.key && data.state !== 'prueba'
              const price = cycle === 'anual' ? p.price_year : p.price_month
              return (
                <section key={p.key} className={`card card-sec billing-offer${current ? ' on' : ''}`}>
                  <h3>{p.name}</h3>
                  <div className="billing-price"><b>{soles(price)}</b> <span className="muted">{cycle === 'anual' ? 'al año' : 'al mes'} · IGV incluido</span></div>
                  <ul>
                    {Object.entries(data.limit_names).map(([k, name]) => <li key={k}>{limitText(k, p.limits[k], name)}</li>)}
                    {p.features.map((f) => <li key={f}>{f}</li>)}
                  </ul>
                  <Button variant={current ? 'primary' : 'default'} disabled={data.state === 'cerrada' || (current && cycle === data.cycle)} onClick={() => setPaying(p)}>
                    {current && cycle === data.cycle ? 'Tu plan' : current ? 'Cambiar a ' + cycle : 'Elegir'}
                  </Button>
                </section>
              )
            })}
          </div>

          <div className="billing-bottom">
            <section className="card billing-payments">
              <h2>Pagos y comprobantes</h2>
              <Payments data={data} onCancel={(p) => void act(() => api.post(`/plan/pagos/${p.id}/cancelar`))} />
              {data.credit_notes.length > 0 && (
                <>
                  <h3 className="billing-sub">Notas de crédito</h3>
                  <Table rowKey={(r: InvoiceRow) => r.id} rows={data.credit_notes} columns={[
                    { key: 'f', title: 'Fecha', render: (r) => ddmmyyyy(r.issued_on) },
                    { key: 'c', title: 'Comprobante', render: (r) => <InvoiceCell inv={r} /> },
                    { key: 'm', title: 'Monto', render: (r) => <span className="billing-nowrap">{soles(r.total)}</span> },
                  ]} />
                </>
              )}
            </section>
            <div className="billing-side">
              <BillingDetails data={data} onSaved={(m) => { setToast(m); void reload() }} />
              <section className="card card-sec">
                <h2>Tus datos</h2>
                <Button onClick={() => setExporting(true)}>Exportar todo (ZIP con JSON, CSV y adjuntos)</Button>
                {data.state !== 'cerrada' && <Button className="billing-danger" onClick={() => setClosing(true)}>Cerrar la cuenta…</Button>}
                {data.consents.length > 0 && (
                  <div className="billing-consents">
                    <b>Textos aceptados</b>
                    <ul>{data.consents.map((c) => <li key={`${c.kind}-${c.version}`}>{c.kind} · versión {c.version} · {ddmmyyyy(c.accepted_at)}</li>)}</ul>
                  </div>
                )}
              </section>
            </div>
          </div>
        </div>
      )}
      {data && <PayModal data={data} plan={paying} cycle={cycle} onClose={() => setPaying(null)} onDone={(m) => { setPaying(null); setToast(m); void reload() }} />}
      <ExportModal open={exporting} onClose={() => setExporting(false)} onDone={setToast} />
      {data && <CloseModal open={closing} onClose={() => setClosing(false)} onDone={(m) => { setClosing(false); setToast(m); void reload() }} />}
      <Toast message={toast} onDone={clearToast} />
    </AppShell>
  )
}

function InvoiceCell({ inv }: { inv: InvoiceRow }) {
  const link = (kind: 'pdf' | 'xml' | 'cdr', label: string) => <a href={`/api/plan/comprobantes/${inv.id}/${kind}`} download>{label}</a>
  const files = [inv.pdf && link('pdf', 'PDF'), inv.xml && link('xml', 'XML'), inv.cdr && link('cdr', 'CDR')].filter(Boolean)
  return (
    <div className="billing-invoice">
      <span>{inv.type} <span className="billing-nowrap">{inv.code}</span></span>
      <Chip tone={sunatTone(inv.status)}>{inv.status_label}</Chip>
      {files.length > 0 && <span className="billing-files">{files.map((f, i) => <span key={i}>{i > 0 && ' · '}{f}</span>)}</span>}
    </div>
  )
}

function Payments({ data, onCancel }: { data: BillingData; onCancel: (p: PaymentRow) => void }) {
  return (
    <Table
      rowKey={(r: PaymentRow) => r.id}
      rows={data.payments}
      empty={data.state === 'prueba' ? 'Durante la prueba no hay cobros.' : 'Todavía no hay pagos.'}
      columns={[
        { key: 'f', title: 'Fecha', render: (r) => <span className="billing-nowrap">{ddmmyyyy(r.paid_at ?? r.created_at)}</span> },
        { key: 'p', title: 'Plan', render: (r) => <>{r.plan} <span className="muted">· {r.cycle}</span>{r.period && <div className="muted billing-small">{r.period}</div>}</> },
        { key: 'k', title: 'Forma', render: (r) => <>{r.kind}{r.method && <div className="muted billing-small">{r.method}</div>}</> },
        { key: 'm', title: 'Monto', render: (r) => <span className="billing-nowrap">{soles(r.amount)}</span> },
        { key: 's', title: 'Estado', render: (r) => <Chip tone={r.status === 'aprobado' ? 'ok' : r.status === 'pendiente' ? 'media' : r.status === 'rechazado' ? 'crit' : 'gris'}>{r.status_label}</Chip> },
        {
          key: 'c', title: 'Comprobante', render: (r) => r.invoice ? <InvoiceCell inv={r.invoice} /> : r.status === 'pendiente' ? (
            <span className="billing-files">
              {r.checkout_url && <a className="btn s p" href={r.checkout_url}>Ir a pagar</a>}
              <Button small onClick={() => onCancel(r)}>Cancelar</Button>
            </span>
          ) : r.status === 'aprobado' && !data.invoicing_on ? <span className="muted billing-small">Se emitirá cuando se active la facturación electrónica</span> : <span className="muted">—</span>,
        },
      ]}
    />
  )
}

function PayModal({ data, plan, cycle, onClose, onDone }: { data: BillingData; plan: PlanOffer | null; cycle: Cycle; onClose: () => void; onDone: (m: string) => void }) {
  const online = data.gateway.configured
  const [mode, setMode] = useState<Mode>(online ? 'suscripcion' : 'transferencia')
  const [invoice, setInvoice] = useState<'factura' | 'boleta'>(data.org.ruc ? 'factura' : 'boleta')
  const [note, setNote] = useState('')
  const form = useSubmit()

  useEffect(() => {
    if (plan) { setMode(online ? 'suscripcion' : 'transferencia'); setNote(''); form.setError(null) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [plan])

  if (!plan) return null
  const price = cycle === 'anual' ? plan.price_year : plan.price_month
  const changeOnly = data.auto_charge && mode === 'suscripcion'

  const pay = () => form.run(async () => {
    const res = await api.post<{ message: string; data?: { checkout_url: string | null } }>('/plan/pagar', { plan: plan.key, cycle, mode, invoice_type: invoice, note: mode === 'transferencia' ? note.trim() : null })
    if (res.data.data?.checkout_url) {
      window.location.assign(res.data.data.checkout_url)
      return
    }
    onDone(res.data.message)
  })

  const option = (value: Mode, title: string, text: string, disabled = false) => (
    <label className={`billing-mode${mode === value ? ' on' : ''}${disabled ? ' off' : ''}`}>
      <input type="radio" name="billing-mode" value={value} checked={mode === value} disabled={disabled} onChange={() => setMode(value)} />
      <span><b>{title}</b><small className="muted">{text}</small></span>
    </label>
  )

  return (
    <Modal title={`Plan ${plan.name} · ${soles(price)} ${cycle === 'anual' ? 'al año' : 'al mes'}`} open onClose={onClose} footer={<>
      <Button onClick={onClose}>Cancelar</Button>
      <Button variant="primary" disabled={form.busy || (mode === 'transferencia' && note.trim().length < 4)} onClick={() => void pay()}>{form.busy ? 'Un momento…' : changeOnly ? 'Cambiar de plan' : mode === 'transferencia' ? 'Informar la transferencia' : 'Ir a pagar'}</Button>
    </>}>
      <fieldset className="billing-fs">
        <legend>Forma de pago {data.gateway.sandbox && <Chip tone="lila">Modo de prueba de Mercado Pago</Chip>}</legend>
        {option('suscripcion', 'Cobro automático con Mercado Pago', data.auto_charge ? 'Ya tienes cobro automático: subir de plan entra hoy y el nuevo precio va desde el próximo cobro; bajar entra en el próximo cobro.' : `Se cobra solo cada ${cycle === 'anual' ? 'año' : 'mes'} con tarjeta, saldo o Yape. Puedes cancelarlo cuando quieras.`, !online)}
        {option('periodo', 'Pagar este periodo con Mercado Pago', `Un solo pago por ${cycle === 'anual' ? 'un año' : 'un mes'}. Antes de que venza, pagas el siguiente.`, !online)}
        {option('transferencia', 'Transferencia bancaria', 'La confirmamos a mano y te llega el comprobante.')}
        {!online && <p className="muted billing-small">La pasarela de pago todavía no está configurada: por ahora solo se puede pagar por transferencia.</p>}
      </fieldset>
      {mode === 'transferencia' && (
        <>
          {data.transfer_instructions && <Notice tone="info">{data.transfer_instructions}</Notice>}
          <TextField label="Número de operación o detalle de la transferencia" value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} error={form.field('note')} />
        </>
      )}
      <fieldset className="billing-fs">
        <legend>Comprobante</legend>
        <label className="billing-radio"><input type="radio" name="billing-invoice" checked={invoice === 'factura'} disabled={!data.org.ruc} onChange={() => setInvoice('factura')} /> Factura {data.org.ruc ? `(RUC ${data.org.ruc})` : '(guarda primero el RUC en Datos de facturación)'}</label>
        <label className="billing-radio"><input type="radio" name="billing-invoice" checked={invoice === 'boleta'} onChange={() => setInvoice('boleta')} /> Boleta</label>
      </fieldset>
      <p className="muted billing-small">Sello de Software nunca ve los datos de la tarjeta: el pago se hace en la página de Mercado Pago. Recibirás tu comprobante electrónico SUNAT por correo.</p>
      <Notice>{form.error && !form.field('note') ? form.error.message : null}</Notice>
    </Modal>
  )
}

function BillingDetails({ data, onSaved }: { data: BillingData; onSaved: (m: string) => void }) {
  const [v, setV] = useState({ billing_name: data.org.billing_name ?? data.org.name, ruc: data.org.ruc ?? '', billing_dni: data.org.billing_dni ?? '', billing_address: data.org.billing_address ?? '', billing_email: data.org.billing_email ?? '' })
  const form = useSubmit()
  const save = () => form.run(async () => {
    const { data: r } = await api.put<{ message: string }>('/plan/datos', { ...v, ruc: v.ruc || null, billing_dni: v.billing_dni || null, billing_address: v.billing_address || null })
    onSaved(r.message)
  })
  return (
    <form className="card card-sec" noValidate onSubmit={(e) => { e.preventDefault(); void save() }}>
      <h2>Datos de facturación</h2>
      <TextField label="Razón social o nombre" value={v.billing_name} onChange={(e) => setV({ ...v, billing_name: e.target.value })} maxLength={150} error={form.field('billing_name')} />
      <div className="billing-two">
        <TextField label="RUC (para factura)" value={v.ruc} onChange={(e) => setV({ ...v, ruc: e.target.value.replace(/\D/g, '').slice(0, 11) })} inputMode="numeric" error={form.field('ruc')} />
        <TextField label="DNI (boleta, opcional)" value={v.billing_dni} onChange={(e) => setV({ ...v, billing_dni: e.target.value.replace(/\D/g, '').slice(0, 8) })} inputMode="numeric" error={form.field('billing_dni')} />
      </div>
      <TextField label="Dirección fiscal" value={v.billing_address} onChange={(e) => setV({ ...v, billing_address: e.target.value })} maxLength={255} error={form.field('billing_address')} />
      <TextField label="Correo para los comprobantes" type="email" value={v.billing_email} onChange={(e) => setV({ ...v, billing_email: e.target.value })} maxLength={255} error={form.field('billing_email')} />
      <Notice>{form.error && Object.keys(form.error.fields).length === 0 ? form.error.message : null}</Notice>
      <Button type="submit" disabled={form.busy}>Guardar datos</Button>
    </form>
  )
}

function ExportModal({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: (m: string) => void }) {
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const close = () => { setCode(''); setError(null); onClose() }
  const run = async () => {
    setBusy(true)
    setError(null)
    try {
      const res = await api.post<Blob>('/plan/exportar', { code }, { responseType: 'blob' })
      const name = /filename="?([^";]+)"?/.exec(String(res.headers['content-disposition'] ?? ''))?.[1] ?? 'sello-de-software-exportacion.zip'
      const a = document.createElement('a')
      a.href = URL.createObjectURL(res.data)
      a.download = name
      a.click()
      URL.revokeObjectURL(a.href)
      close()
      onDone('Exportación descargada. Guárdala en un lugar seguro: trae todos los datos de la organización.')
    } catch (e) {
      setError(await blobError(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title="Exportar todo" open={open} onClose={close} footer={<><Button onClick={close}>Cancelar</Button><Button variant="primary" disabled={busy || code.length < 6} onClick={() => void run()}>{busy ? 'Armando el ZIP…' : 'Descargar'}</Button></>}>
      <p className="muted" style={{ marginTop: 0, fontSize: 14 }}>Un ZIP con todas las tablas de la organización en JSON, las incidencias y los hallazgos en CSV y los archivos adjuntos. No incluye claves ni contraseñas. Por seguridad se pide el código de tu app autenticadora y la descarga queda en la bitácora.</p>
      <TextField label="Código de 6 dígitos" value={code} onChange={(e) => setCode(e.target.value.replace(/\s/g, '').slice(0, 9))} inputMode="numeric" autoComplete="one-time-code" maxLength={9} autoFocus error={error ?? undefined} />
    </Modal>
  )
}

function CloseModal({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: (m: string) => void }) {
  const [reason, setReason] = useState('')
  const [code, setCode] = useState('')
  const form = useSubmit()
  const close = () => { setReason(''); setCode(''); form.setError(null); onClose() }
  const run = () => form.run(async () => {
    const { data } = await api.post<{ message: string }>('/plan/cerrar', { reason: reason.trim(), code })
    setReason('')
    setCode('')
    onDone(data.message)
  })
  return (
    <Modal title="Cerrar la cuenta" open={open} onClose={close} footer={<><Button onClick={close}>No cerrar</Button><Button className="billing-danger" disabled={form.busy || reason.trim().length < 5 || code.length < 6} onClick={() => void run()}>Confirmar cierre</Button></>}>
      <Notice tone="info">La cuenta queda en solo lectura y se borra en 30 días. Puedes reactivarla antes. Se detiene el cobro automático. Te recomendamos exportar primero.</Notice>
      <label className="fl">Motivo
        <textarea className="in" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} />
        {form.field('reason') && <span className="field-error">{form.field('reason')}</span>}
      </label>
      <TextField label="Código de tu app autenticadora" value={code} onChange={(e) => setCode(e.target.value.replace(/\s/g, '').slice(0, 9))} inputMode="numeric" autoComplete="one-time-code" maxLength={9} error={form.field('code')} />
      <Notice>{form.error && !form.field('code') && !form.field('reason') ? form.error.message : null}</Notice>
    </Modal>
  )
}
