import QRCode from 'qrcode'
import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { useSession } from '../../lib/session'
import { applyTheme } from '../../lib/theme'
import { useSubmit } from '../../lib/useSubmit'
import { AuthLayout } from '../auth/AuthLayout'
import { PasswordHint } from '../auth/RecoveryPages'

function AccountTabs({ current }: { current: 'perfil' | 'mfa' }) {
  return (
    <nav className="tabs" aria-label="Mi cuenta">
      <Link className={`tb${current === 'perfil' ? ' on' : ''}`} to="/mi-cuenta">
        Perfil y contraseña
      </Link>
      <Link className={`tb${current === 'mfa' ? ' on' : ''}`} to="/mi-cuenta/segundo-factor">
        Segundo factor
      </Link>
    </nav>
  )
}

/** Mi cuenta: nombre, tema y contraseña. */
export function MyAccountPage() {
  const { me, refresh } = useSession()
  const [name, setName] = useState(me?.user.name ?? '')
  const [theme, setTheme] = useState<string>(me?.user.theme ?? 'auto')
  const [current, setCurrent] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const profile = useSubmit()
  const pass = useSubmit()

  return (
    <AppShell crumb="Proyectos" title="Mi cuenta" tabs={<AccountTabs current="perfil" />}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Tus datos y tu contraseña. Los tokens para conectar el CI se crean en cada proyecto, en Seguridad › Conectar CI.
      </p>
      <Card title="Perfil">
        <div className="grid-form">
          <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} error={profile.field('name')} />
          <TextField label="Correo" value={me?.user.email ?? ''} disabled hint="Para cambiar el correo, pídeselo al administrador." />
          <SelectField label="Tema" value={theme} onChange={(e) => { setTheme(e.target.value); applyTheme(e.target.value) }}>
            <option value="claro">Claro</option>
            <option value="oscuro">Oscuro</option>
            <option value="auto">Automático (el de la organización)</option>
          </SelectField>
        </div>
        <Notice tone="ok">{profile.ok}</Notice>
        <Notice>{profile.error && !profile.field('name') ? profile.error.message : null}</Notice>
        <Button variant="primary" disabled={profile.busy} onClick={() => profile.run(async () => { await api.put('/cuenta/perfil', { name, theme }); await refresh(); return 'Datos guardados.' })}>
          Guardar
        </Button>
      </Card>
      <Card title="Contraseña">
        <PasswordHint min={me?.password_min_length} />
        <div className="grid-form">
          <TextField label="Contraseña actual" type="password" value={current} onChange={(e) => setCurrent(e.target.value)} autoComplete="current-password" error={pass.field('current_password')} />
          <TextField label="Nueva contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" error={pass.field('password')} />
          <TextField label="Repetir" type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" />
        </div>
        <Notice tone="ok">{pass.ok}</Notice>
        <Button
          variant="primary"
          disabled={pass.busy || !current || !password || password !== confirm}
          onClick={() =>
            pass.run(async () => {
              const { data } = await api.put<{ message: string }>('/cuenta/contrasena', { current_password: current, password, password_confirmation: confirm })
              setCurrent('')
              setPassword('')
              setConfirm('')
              return data.message
            })
          }
        >
          Cambiar
        </Button>
      </Card>
    </AppShell>
  )
}

type MfaStatus = { enabled: boolean; required: boolean; recovery_codes_left: number }

/** Pasos para activar el segundo factor: QR, código de prueba y códigos de recuperación. */
function MfaSetup({ onDone }: { onDone: () => void }) {
  const [setup, setSetup] = useState<{ secret: string; uri: string } | null>(null)
  const [qr, setQr] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const [codes, setCodes] = useState<string[] | null>(null)
  const form = useSubmit()

  // Se pide una sola vez: cada pedido genera una clave nueva y, si se pidiera dos veces (React lo monta
  // dos veces en desarrollo), la clave mostrada podría no ser la guardada.
  const started = useRef(false)
  useEffect(() => {
    if (started.current) return
    started.current = true
    api.post<{ data: { secret: string; uri: string } }>('/cuenta/segundo-factor/iniciar').then(({ data }) => {
      setSetup(data.data)
      // El QR se dibuja en el navegador: la clave no sale a ningún servicio externo.
      void QRCode.toDataURL(data.data.uri, { margin: 1, width: 200 }).then(setQr)
    })
  }, [])

  if (codes) {
    return (
      <>
        <Notice tone="ok">Segundo factor activo.</Notice>
        <RecoveryCodes codes={codes} />
        <Button variant="primary" onClick={onDone}>
          Ya los guardé, continuar
        </Button>
      </>
    )
  }

  return (
    <>
      <ol style={{ margin: 0, paddingLeft: 18, display: 'flex', flexDirection: 'column', gap: 14, fontSize: 14 }}>
        <li>
          <b>Escanea el código QR</b> con Google Authenticator, Microsoft Authenticator u otra app.
          <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', alignItems: 'center', marginTop: 8 }}>
            {qr ? <img src={qr} alt="Código QR para la app autenticadora" width={200} height={200} style={{ background: '#fff', borderRadius: 8 }} /> : <span className="muted">Generando…</span>}
            {setup && (
              <span className="muted" style={{ fontSize: 13 }}>
                Si no puedes escanear, escribe esta clave:
                <br />
                <code style={{ fontSize: 14 }}>{setup.secret}</code>
              </span>
            )}
          </div>
        </li>
        <li>
          <b>Escribe el código que muestra la app.</b>
          <div style={{ maxWidth: 260, marginTop: 8 }}>
            <TextField label="Código de 6 dígitos" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))} inputMode="numeric" autoComplete="one-time-code" error={form.field('code')} />
          </div>
        </li>
      </ol>
      <Notice>{form.error && !form.field('code') ? form.error.message : null}</Notice>
      <Button variant="primary" disabled={form.busy || code.length !== 6} onClick={() => form.run(async () => setCodes((await api.post<{ data: { recovery_codes: string[] } }>('/cuenta/segundo-factor/activar', { code })).data.data.recovery_codes))}>
        Activar
      </Button>
    </>
  )
}

function RecoveryCodes({ codes }: { codes: string[] }) {
  const download = () => {
    const blob = new Blob([`Códigos de recuperación de Sello de Software\nCada uno sirve una sola vez.\n\n${codes.join('\n')}\n`], { type: 'text/plain' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = 'codigos-de-recuperacion.txt'
    a.click()
    URL.revokeObjectURL(a.href)
  }
  return (
    <>
      <p style={{ margin: 0, fontSize: 14 }}>
        <b>Guarda tus códigos de recuperación.</b> Cada uno sirve una sola vez si pierdes el celular. No se volverán a mostrar.
      </p>
      <div className="codes">{codes.map((c) => <span key={c}>{c}</span>)}</div>
      <Button onClick={download}>Descargar códigos</Button>
    </>
  )
}

/** Mi cuenta · Segundo factor. */
export function MfaPage() {
  const { me, refresh } = useSession()
  const [status, setStatus] = useState<MfaStatus | null>(null)
  const [setupOpen, setSetupOpen] = useState(false)
  const [password, setPassword] = useState('')
  const [newCodes, setNewCodes] = useState<string[] | null>(null)
  const form = useSubmit()

  const load = () => api.get<{ data: MfaStatus }>('/cuenta/segundo-factor').then(({ data }) => setStatus(data.data))
  useEffect(() => void load(), [])

  // Si el rol lo exige y todavía no está activo, se muestra a pantalla completa (no se puede seguir sin activarlo).
  if (me?.requires.mfa_setup) return <ForcedMfaPage />

  return (
    <AppShell crumb="Proyectos › Mi cuenta" title="Segundo factor" actions={status && <Chip tone={status.enabled ? 'ok' : 'gris'}>{status.enabled ? 'Activo' : 'Sin activar'}</Chip>} tabs={<AccountTabs current="mfa" />}>
      <Card>
        <p style={{ margin: 0, fontSize: 14 }}>
          Además de tu contraseña, se pedirá un código de 6 dígitos que cambia cada 30 segundos en tu celular.
          {status?.required && ' Tu organización lo exige para tu rol.'}
        </p>
        {status && !status.enabled && !setupOpen && (
          <Button variant="primary" onClick={() => setSetupOpen(true)}>
            Activar segundo factor
          </Button>
        )}
        {setupOpen && <MfaSetup onDone={() => { setSetupOpen(false); void load(); void refresh() }} />}
        {status?.enabled && (
          <>
            <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
              Te quedan {status.recovery_codes_left} códigos de recuperación.
            </p>
            {newCodes && <RecoveryCodes codes={newCodes} />}
            <div style={{ maxWidth: 320 }}>
              <TextField label="Tu contraseña (para confirmar)" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" error={form.field('password')} />
            </div>
            <Notice tone="ok">{form.ok}</Notice>
            <Notice>{form.error && !form.field('password') ? form.error.message : null}</Notice>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <Button disabled={form.busy || !password} onClick={() => form.run(async () => { setNewCodes((await api.post<{ data: { recovery_codes: string[] } }>('/cuenta/segundo-factor/codigos', { password })).data.data.recovery_codes); setPassword('') })}>
                Generar códigos nuevos
              </Button>
              {!status.required && (
                <Button disabled={form.busy || !password} onClick={() => form.run(async () => { const { data } = await api.post<{ message: string }>('/cuenta/segundo-factor/desactivar', { password }); setPassword(''); await load(); return data.message })}>
                  Desactivar
                </Button>
              )}
            </div>
          </>
        )}
      </Card>
      <Card title="Firma de entregas" isNew>
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
          Para registrar un despliegue a Producción se pide el código de tu segundo factor. El registro guarda la huella del paquete (si la indicas) y queda firmado: no se puede borrar ni cambiar.
        </p>
      </Card>
    </AppShell>
  )
}

/** Activación obligatoria antes de usar el sistema. */
function ForcedMfaPage() {
  const { refresh, logout } = useSession()
  const navigate = useNavigate()

  return (
    <AuthLayout title="Activa el segundo factor">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Tu rol exige un código de tu celular además de la contraseña. Actívalo para continuar.
      </p>
      <MfaSetup onDone={() => void refresh().then(() => navigate('/', { replace: true }))} />
      <button type="button" className="btn" onClick={() => void logout().then(() => navigate('/ingresar'))}>
        Salir
      </button>
    </AuthLayout>
  )
}
