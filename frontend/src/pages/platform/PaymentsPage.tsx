import { useState } from 'react'
import { Modal, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, Field } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { PlatformLayout } from './PlatformPages'

/**
 * Plataforma › Cobros y facturación (solo superadministrador): la cuenta de Mercado Pago donde llegan los pagos
 * de los planes y la facturación electrónica con Mifact (apagada de fábrica). Formato de la configuración del
 * gestor EGGP: aviso que explica, casilla «Activar…» y campos; las claves se guardan cifradas y nunca vuelven.
 * Guardar y desconectar piden el código del segundo factor.
 */

export type Secret = { saved: boolean; last4: string } | null
type MpAccount = { id: string | null; name: string; country: string | null; test: boolean }
type Mp = { enabled: boolean; access_token: Secret; public_key: string | null; webhook_secret: Secret; account: MpAccount | null; transfer_instructions: string }
type Mifact = {
  enabled: boolean; token: Secret; base_url: string
  issuer_ruc: string | null; issuer_name: string | null; issuer_trade_name: string | null; issuer_address: string | null; issuer_ubigeo: string | null
  series_factura: string; series_boleta: string; series_nota_factura: string; series_nota_boleta: string; first_number: number
}
type Payments = { mercadopago: Mp; mifact: Mifact; payments_on: boolean; invoicing_on: boolean; webhook_url: string }

const COUNTRIES: Record<string, string> = { MPE: 'Perú', MLA: 'Argentina', MLB: 'Brasil', MLC: 'Chile', MCO: 'Colombia', MLM: 'México', MLU: 'Uruguay' }

export const secretHint = (s: Secret) => (s?.saved ? `Hay una clave guardada (…termina en ${s.last4}). Déjela vacía para conservarla.` : 'Se guarda cifrada y nunca se vuelve a mostrar.')

const MIFACT_FIELDS: [keyof Mifact, string, { max?: number; mode?: 'numeric'; upper?: boolean }][] = [
  ['issuer_ruc', 'RUC del emisor', { max: 11, mode: 'numeric' }],
  ['issuer_name', 'Razón social', { max: 150 }],
  ['issuer_trade_name', 'Nombre comercial', { max: 150 }],
  ['issuer_address', 'Dirección fiscal', { max: 255 }],
  ['issuer_ubigeo', 'Ubigeo (6 dígitos)', { max: 6, mode: 'numeric' }],
]
const SERIES_FIELDS: [keyof Mifact, string][] = [
  ['series_factura', 'Facturas'], ['series_boleta', 'Boletas'], ['series_nota_factura', 'Notas de crédito de facturas'], ['series_nota_boleta', 'Notas de crédito de boletas'],
]

/** Pide el código del segundo factor antes de guardar o desconectar. */
export function CodeModal({ title, open, busy, error, onClose, onConfirm, note = 'Las claves de cobro y facturación solo se cambian con el segundo factor. El cambio queda en la bitácora sin el valor de las claves.' }: { title: string; open: boolean; busy: boolean; error: string | null; onClose: () => void; onConfirm: (code: string) => void; note?: string }) {
  const [code, setCode] = useState('')
  const close = () => { setCode(''); onClose() }
  return (
    <Modal title={title} open={open} onClose={close} footer={<><Button onClick={close}>Cancelar</Button><Button variant="primary" disabled={busy || code.trim().length < 6} onClick={() => onConfirm(code.trim())}>Confirmar</Button></>}>
      <TextField label="Código de tu app autenticadora" inputMode="numeric" autoComplete="one-time-code" value={code} maxLength={20} onChange={(e) => setCode(e.target.value)} autoFocus />
      <p className="muted" style={{ fontSize: 13 }}>{note}</p>
      <Notice>{error}</Notice>
    </Modal>
  )
}

function Switch({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
  return (
    <label style={{ display: 'flex', gap: 10, alignItems: 'center', fontSize: 14, fontWeight: 600 }}>
      <input type="checkbox" role="switch" checked={checked} onChange={(e) => onChange(e.target.checked)} /> {label}
    </label>
  )
}

/** Plataforma › Cobros y facturación. */
export function PaymentsPage() {
  const { data, error, reload } = useApi<Payments>('/plataforma/cobros')
  const [toast, setToast] = useState<string | null>(null)
  const [mp, setMp] = useState<{ enabled: boolean; access_token: string; public_key: string; webhook_secret: string; transfer_instructions: string } | null>(null)
  const [mf, setMf] = useState<Record<string, string | boolean> | null>(null)
  const [loaded, setLoaded] = useState<Payments | null>(null)
  const [fields, setFields] = useState<Record<string, string>>({})
  const [ask, setAsk] = useState<null | 'mp' | 'mp-off' | 'mifact'>(null)
  const [modalError, setModalError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  // Al llegar (o recargar) los datos, el formulario parte de lo guardado; las claves siempre vacías.
  if (data && data !== loaded) {
    setLoaded(data)
    setMp({ enabled: data.mercadopago.enabled, access_token: '', public_key: data.mercadopago.public_key ?? '', webhook_secret: '', transfer_instructions: data.mercadopago.transfer_instructions ?? '' })
    const m = data.mifact
    setMf({
      enabled: m.enabled, token: '', base_url: m.base_url, issuer_ruc: m.issuer_ruc ?? '', issuer_name: m.issuer_name ?? '', issuer_trade_name: m.issuer_trade_name ?? '',
      issuer_address: m.issuer_address ?? '', issuer_ubigeo: m.issuer_ubigeo ?? '', series_factura: m.series_factura, series_boleta: m.series_boleta,
      series_nota_factura: m.series_nota_factura, series_nota_boleta: m.series_nota_boleta, first_number: String(m.first_number),
    })
  }

  const run = async (fn: () => Promise<{ data: { message: string } }>, inModal: boolean) => {
    setBusy(true)
    setModalError(null)
    try {
      const { data: res } = await fn()
      setToast(res.message)
      setFields({})
      setAsk(null)
      await reload()
    } catch (e) {
      const err = readError(e)
      setFields(err.fields)
      // Un error de un campo se ve junto al campo; el del código queda en la ventana.
      if (inModal && (err.fields.code || Object.keys(err.fields).length === 0)) setModalError(err.message)
      else {
        setAsk(null)
        setToast(err.message)
      }
    } finally {
      setBusy(false)
    }
  }

  const confirm = (code: string) => {
    if (ask === 'mp' && mp) {
      void run(() => api.put('/plataforma/cobros/mercadopago', {
        enabled: mp.enabled, access_token: mp.access_token.trim() || null, public_key: mp.public_key.trim() || null,
        webhook_secret: mp.webhook_secret.trim() || null, transfer_instructions: mp.transfer_instructions, code,
      }), true)
    } else if (ask === 'mp-off') {
      void run(() => api.delete('/plataforma/cobros/mercadopago', { data: { code } }), true)
    } else if (ask === 'mifact' && mf) {
      void run(() => api.put('/plataforma/cobros/mifact', { ...mf, token: String(mf.token).trim() || null, first_number: Number(mf.first_number) || 1, code }), true)
    }
  }

  if (error && !data) {
    return <PlatformLayout title="Cobros y facturación" intro=""><Notice>{error}</Notice></PlatformLayout>
  }
  const account = data?.mercadopago.account

  return (
    <PlatformLayout title="Cobros y facturación" intro="Dónde llegan los pagos de los planes y cómo se emiten los comprobantes. Solo el superadministrador lo cambia, con su segundo factor.">
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <Chip tone={data?.payments_on ? 'ok' : 'gris'}>Pagos en línea: {data ? (data.payments_on ? 'activos' : 'apagados') : '…'}</Chip>
        <Chip tone={data?.invoicing_on ? 'ok' : 'media'}>Facturación electrónica: {data ? (data.invoicing_on ? 'activa' : 'apagada') : '…'}</Chip>
      </div>

      <Card title="Mercado Pago (pagos en línea)">
        <Notice tone="info">
          Es la cuenta de la plataforma: aquí llegan los pagos de los planes de todas las organizaciones. Se crea en Mercado Pago › Tus integraciones, con una
          aplicación «Sello de Software»: las claves que empiezan con TEST- son de prueba (no mueven dinero) y las que empiezan con APP_USR- son reales.
          Con los pagos en línea apagados, «Plan y pagos» ofrece solo la transferencia.
        </Notice>
        {account && (
          <p style={{ margin: '10px 0 0' }}>
            <Chip tone={account.test ? 'media' : 'ok'}>Cuenta conectada: {account.name} · {COUNTRIES[account.country ?? ''] ?? account.country ?? '—'} · {account.test ? 'Modo de prueba' : 'Real'}</Chip>
          </p>
        )}
        {mp && (
          <div style={{ display: 'grid', gap: 10, marginTop: 12 }}>
            <Switch label="Activar pagos en línea" checked={mp.enabled} onChange={(v) => setMp({ ...mp, enabled: v })} />
            <div className="grid-form">
              <TextField label="Access Token" type="password" autoComplete="off" value={mp.access_token} placeholder={data?.mercadopago.access_token?.saved ? 'Clave guardada' : 'TEST-… o APP_USR-…'}
                hint={secretHint(data?.mercadopago.access_token ?? null)} error={fields.access_token} onChange={(e) => setMp({ ...mp, access_token: e.target.value })} />
              <TextField label="Clave pública" autoComplete="off" value={mp.public_key} placeholder="TEST-… o APP_USR-…" error={fields.public_key} onChange={(e) => setMp({ ...mp, public_key: e.target.value })} />
              <TextField label="Clave secreta de los avisos" type="password" autoComplete="off" value={mp.webhook_secret} placeholder={data?.mercadopago.webhook_secret?.saved ? 'Clave guardada' : ''}
                hint={secretHint(data?.mercadopago.webhook_secret ?? null)} error={fields.webhook_secret} onChange={(e) => setMp({ ...mp, webhook_secret: e.target.value })} />
            </div>
            <Field label="Datos para transferencia">
              <textarea className="in" rows={3} maxLength={1000} value={mp.transfer_instructions} placeholder="Banco, número de cuenta, CCI y a nombre de quién." onChange={(e) => setMp({ ...mp, transfer_instructions: e.target.value })} />
            </Field>
            <p className="muted" style={{ margin: 0, fontSize: 13 }}>Se muestran al cliente cuando elige pagar por transferencia.</p>
            <p style={{ margin: 0, fontSize: 13, overflowWrap: 'anywhere' }}>
              Dirección para los avisos (webhook): <code>{data?.webhook_url}</code> — en Mercado Pago, eventos «Pagos» y «Planes y suscripciones».
            </p>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <Button variant="primary" disabled={busy} onClick={() => { setModalError(null); setAsk('mp') }}>Guardar</Button>
              <Button disabled={busy} onClick={() => void run(() => api.post('/plataforma/cobros/mercadopago/probar'), false)}>Probar conexión</Button>
              {data?.mercadopago.access_token?.saved && (
                <Button disabled={busy} onClick={() => { if (window.confirm('¿Desconectar la cuenta de Mercado Pago? Se borran sus claves y solo se ofrecerá la transferencia.')) { setModalError(null); setAsk('mp-off') } }}>Desconectar</Button>
              )}
            </div>
          </div>
        )}
      </Card>

      <Card title="Facturación electrónica (Mifact · SUNAT)">
        <Notice tone="info">
          Apagada de fábrica. Mientras esté apagada, los pagos no generan comprobante. Hay que activarla antes de cobrar a clientes reales: cada venta en Perú
          lleva su comprobante. Al activarla, Mifact comprueba el token y el RUC del emisor; se factura desde ese momento.
        </Notice>
        {mf && (
          <div style={{ display: 'grid', gap: 10, marginTop: 12 }}>
            <Switch label="Activar facturación electrónica" checked={!!mf.enabled} onChange={(v) => setMf({ ...mf, enabled: v })} />
            <div className="grid-form">
              <TextField label="Token de Mifact" type="password" autoComplete="off" value={String(mf.token)} placeholder={data?.mifact.token?.saved ? 'Token guardado' : ''}
                hint={secretHint(data?.mifact.token ?? null)} error={fields.token} onChange={(e) => setMf({ ...mf, token: e.target.value })} />
              <TextField label="Dirección del servicio" value={String(mf.base_url)} maxLength={300} hint="La que entrega Mifact. La de demostración empieza con https://demo.mifact.net.pe." error={fields.base_url} onChange={(e) => setMf({ ...mf, base_url: e.target.value })} />
            </div>
            <h3 className="muted" style={{ fontSize: 12, textTransform: 'uppercase', letterSpacing: '0.04em', margin: '6px 0 0' }}>Emisor</h3>
            <div className="grid-form">
              {MIFACT_FIELDS.map(([k, label, o]) => (
                <TextField key={k} label={label} value={String(mf[k] ?? '')} maxLength={o.max} inputMode={o.mode} error={fields[k]}
                  onChange={(e) => setMf({ ...mf, [k]: o.mode ? e.target.value.replace(/\D/g, '') : e.target.value })} />
              ))}
            </div>
            <h3 className="muted" style={{ fontSize: 12, textTransform: 'uppercase', letterSpacing: '0.04em', margin: '6px 0 0' }}>Series</h3>
            <div className="grid-form">
              {SERIES_FIELDS.map(([k, label]) => (
                <TextField key={k} label={label} value={String(mf[k] ?? '')} maxLength={4} error={fields[k]} onChange={(e) => setMf({ ...mf, [k]: e.target.value.toUpperCase() })} />
              ))}
              <TextField label="Primer número" inputMode="numeric" value={String(mf.first_number)} error={fields.first_number} hint="Para series nuevas. En producción, 1." onChange={(e) => setMf({ ...mf, first_number: e.target.value.replace(/\D/g, '') })} />
            </div>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <Button variant="primary" disabled={busy} onClick={() => { setModalError(null); setAsk('mifact') }}>Guardar</Button>
              <Button disabled={busy} onClick={() => void run(() => api.post('/plataforma/cobros/mifact/probar'), false)}>Probar conexión</Button>
            </div>
          </div>
        )}
      </Card>

      <CodeModal
        title={ask === 'mp-off' ? 'Desconectar Mercado Pago' : ask === 'mifact' ? 'Guardar la facturación electrónica' : 'Guardar la cuenta de Mercado Pago'}
        open={ask !== null} busy={busy} error={modalError} onClose={() => setAsk(null)} onConfirm={confirm}
      />
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
