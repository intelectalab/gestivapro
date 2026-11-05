import { useState } from 'react'
import { Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { CodeModal, secretHint, type Secret } from './PaymentsPage'
import { PlatformLayout } from './PlatformPages'

/**
 * Plataforma › Correo (solo superadministrador, decisiones C-1 a C-6 del 02/11/2026): el correo general que usan
 * los avisos del sistema y las organizaciones que no ponen el suyo. Sin configurar aquí se usa el del archivo .env.
 * Guardar primero envía un correo de prueba con estos mismos datos: si no sale, no se guarda nada.
 */

type Settings = { host: string | null; port: number; encryption: string; username: string | null; password: Secret; from_address: string | null; from_name: string | null }
type MailData = {
  settings: Settings
  source: 'pantalla' | 'env'
  env: { host: string | null; from_address: string | null; has_password: boolean }
  status: { last_ok_at: string | null; last_error: string | null; last_error_at: string | null }
  elastic: { host: string; port: number; encryption: string }
}
type Form = { host: string; port: string; encryption: string; username: string; password: string; from_address: string; from_name: string }

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : 'nunca')

export function PlatformMailPage() {
  const { data, error, reload } = useApi<MailData>('/plataforma/correo')
  const [form, setForm] = useState<Form | null>(null)
  const [loaded, setLoaded] = useState<MailData | null>(null)
  const [fields, setFields] = useState<Record<string, string>>({})
  const [toast, setToast] = useState<string | null>(null)
  const [ask, setAsk] = useState<null | 'save' | 'remove'>(null)
  const [modalError, setModalError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  // Al llegar (o recargar) los datos, el formulario parte de lo guardado; la clave siempre vacía.
  if (data && data !== loaded) {
    setLoaded(data)
    const s = data.settings
    setForm({ host: s.host ?? '', port: String(s.port), encryption: s.encryption, username: s.username ?? '', password: '', from_address: s.from_address ?? '', from_name: s.from_name ?? '' })
  }

  const payload = (f: Form) => ({ ...f, port: Number(f.port) || 0, username: f.username.trim() || null, password: f.password.trim() || null, from_name: f.from_name.trim() || null })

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
    if (ask === 'save' && form) void run(() => api.put('/plataforma/correo', { ...payload(form), code }), true)
    else if (ask === 'remove') void run(() => api.delete('/plataforma/correo', { data: { code } }), true)
  }

  if (error && !data) {
    return <PlatformLayout title="Correo" intro=""><Notice>{error}</Notice></PlatformLayout>
  }
  const status = data?.status
  // Un error viejo no se muestra si después hubo un envío correcto.
  const failing = !!status?.last_error && (!status.last_ok_at || new Date(status.last_error_at ?? 0) > new Date(status.last_ok_at))

  return (
    <PlatformLayout title="Correo" intro="El servidor de correo general: lo usan los avisos del sistema y las organizaciones que no ponen el suyo. Solo el superadministrador lo cambia, con su segundo factor.">
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <Chip tone={data?.source === 'pantalla' ? 'ok' : 'media'}>
          {data ? (data.source === 'pantalla' ? `Se usa el de esta pantalla (${data.settings.from_address})` : `Se usa el del archivo .env del servidor${data.env.host ? ` (${data.env.host}${data.env.has_password ? '' : ', sin clave'})` : ''}`) : '…'}
        </Chip>
        {status && <Chip tone={status.last_ok_at ? 'ok' : 'gris'}>Último envío correcto: {when(status.last_ok_at)}</Chip>}
        {failing && <Chip tone="alta">Último error: {when(status?.last_error_at ?? null)}</Chip>}
      </div>
      {failing && <Notice>{status?.last_error}</Notice>}

      <Card title="Servidor de correo (SMTP)">
        <Notice tone="info">
          Con Elastic Email: crea un usuario SMTP en su panel (Settings › Create SMTP credentials), verifica el dominio del remitente con los registros SPF y DKIM
          que te indique y pega aquí el usuario y la clave. Cada organización puede usar este correo, poner el suyo propio o solo registrar los correos, desde
          Configuración › Correo. Cuando usan este, sus correos salen desde la dirección de abajo con el nombre de la organización.
        </Notice>
        {form && data && (
          <div style={{ display: 'grid', gap: 10, marginTop: 12 }}>
            <div>
              <Button disabled={busy} onClick={() => setForm({ ...form, host: data.elastic.host, port: String(data.elastic.port), encryption: data.elastic.encryption })}>Llenar con Elastic Email</Button>
            </div>
            <div className="grid-form">
              <TextField label="Servidor" value={form.host} maxLength={255} placeholder="smtp.elasticemail.com" error={fields.host} onChange={(e) => setForm({ ...form, host: e.target.value.trim() })} />
              <SelectField label="Puerto" value={form.port} error={fields.port} onChange={(e) => setForm({ ...form, port: e.target.value })}>
                {['2525', '587', '465', '25'].map((p) => <option key={p} value={p}>{p}</option>)}
              </SelectField>
              <SelectField label="Cifrado" value={form.encryption} error={fields.encryption} onChange={(e) => setForm({ ...form, encryption: e.target.value })}>
                <option value="tls">TLS (recomendado)</option>
                <option value="ssl">SSL</option>
                <option value="none">Ninguno</option>
              </SelectField>
              <TextField label="Usuario" autoComplete="off" value={form.username} maxLength={255} error={fields.username} onChange={(e) => setForm({ ...form, username: e.target.value })} />
              <TextField label="Clave" type="password" autoComplete="new-password" value={form.password} maxLength={255} placeholder={data.settings.password?.saved ? 'Clave guardada' : ''}
                hint={secretHint(data.settings.password)} error={fields.password} onChange={(e) => setForm({ ...form, password: e.target.value })} />
              <TextField label="Dirección del remitente" type="email" value={form.from_address} maxLength={255} placeholder="no-responder@tu-dominio" error={fields.from_address} onChange={(e) => setForm({ ...form, from_address: e.target.value.trim() })} />
              <TextField label="Nombre del remitente" value={form.from_name} maxLength={120} hint="Para los correos del sistema. Los de cada organización llevan su nombre." error={fields.from_name} onChange={(e) => setForm({ ...form, from_name: e.target.value })} />
            </div>
            <p className="muted" style={{ margin: 0, fontSize: 13 }}>Al guardar se envía primero un correo de prueba a tu dirección con estos mismos datos; si no sale, no se guarda nada.</p>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <Button variant="primary" disabled={busy} onClick={() => { setModalError(null); setAsk('save') }}>Probar y guardar</Button>
              <Button disabled={busy} onClick={() => void run(() => api.post('/plataforma/correo/probar', payload(form)), false)}>Enviar correo de prueba</Button>
              {data.source === 'pantalla' && (
                <Button disabled={busy} onClick={() => { if (window.confirm('¿Quitar este correo? Se borra la clave y se vuelve a usar el del archivo .env del servidor.')) { setModalError(null); setAsk('remove') } }}>Quitar</Button>
              )}
            </div>
          </div>
        )}
      </Card>

      <CodeModal
        title={ask === 'remove' ? 'Quitar el correo de la plataforma' : 'Guardar el correo de la plataforma'}
        note="El correo de la plataforma solo se cambia con el segundo factor. El cambio queda en la bitácora sin la clave."
        open={ask !== null} busy={busy} error={modalError} onClose={() => setAsk(null)} onConfirm={confirm}
      />
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
