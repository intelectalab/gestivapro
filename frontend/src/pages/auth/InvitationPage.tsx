import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useSubmit } from '../../lib/useSubmit'
import { AuthLayout } from './AuthLayout'
import { PasswordHint } from './RecoveryPages'

type InvitationInfo = { organization: string; role: string; inviter: string | null; email: string; has_account: boolean }

/** Aceptar invitación: crea la cuenta o, si ya existe, confirma la contraseña. */
export function InvitationPage() {
  const { token = '' } = useParams()
  const [info, setInfo] = useState<InvitationInfo | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [name, setName] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const form = useSubmit()

  useEffect(() => {
    api
      .get<{ data: InvitationInfo }>(`/invitaciones/${encodeURIComponent(token)}`)
      .then(({ data }) => setInfo(data.data))
      .catch((e) => setLoadError(readError(e).message))
  }, [token])

  if (loadError) {
    return (
      <AuthLayout title="Aceptar invitación">
        <Notice>{loadError}</Notice>
        <Link to="/ingresar">← Ir a ingresar</Link>
      </AuthLayout>
    )
  }
  if (!info) return <AuthLayout title="Aceptar invitación"><p className="muted">Cargando…</p></AuthLayout>

  const submit = () =>
    form.run(async () => {
      const body = info.has_account ? { password } : { name, password, password_confirmation: confirm }
      return (await api.post<{ message: string }>(`/invitaciones/${encodeURIComponent(token)}`, body)).data.message
    })

  return (
    <AuthLayout title="Aceptar invitación" onSubmit={submit}>
      <p style={{ margin: 0, fontSize: 14.5 }}>
        {info.inviter ?? 'Te'} {info.inviter ? 'te invitó' : 'invitaron'} a <b>{info.organization}</b> como <b>{info.role}</b>.
      </p>
      {form.ok ? (
        <>
          <Notice tone="ok">{form.ok}</Notice>
          <Link className="btn p" to="/ingresar">
            Ingresar
          </Link>
        </>
      ) : (
        <>
          <TextField label="Correo" value={info.email} disabled />
          {info.has_account ? (
            <>
              <p className="muted" style={{ margin: 0, fontSize: 13 }}>
                Ya tienes una cuenta con este correo. Confirma tu contraseña para unirte.
              </p>
              <TextField label="Tu contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" autoFocus error={form.field('password')} />
            </>
          ) : (
            <>
              <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} autoComplete="name" autoFocus error={form.field('name')} />
              <PasswordHint />
              <TextField label="Contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" error={form.field('password')} />
              <TextField label="Repetir contraseña" type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" />
            </>
          )}
          <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
          <Button variant="primary" type="submit" disabled={form.busy || !password || (!info.has_account && (!name || password !== confirm))}>
            {info.has_account ? 'Unirme' : 'Crear cuenta y unirme'}
          </Button>
        </>
      )}
    </AuthLayout>
  )
}
