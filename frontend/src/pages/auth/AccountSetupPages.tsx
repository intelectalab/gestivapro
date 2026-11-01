import { useState } from 'react'
import { useNavigate } from 'react-router'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'
import { AuthLayout } from './AuthLayout'
import { PasswordHint } from './RecoveryPages'

/** Cambio obligatorio: primer ingreso o contraseña vencida. */
export function ForcedPasswordPage() {
  const { me, refresh, logout } = useSession()
  const [current, setCurrent] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const form = useSubmit()
  const navigate = useNavigate()

  const submit = () =>
    form.run(async () => {
      await api.put('/cuenta/contrasena', { current_password: current, password, password_confirmation: confirm })
      await refresh()
      navigate('/', { replace: true })
    })

  return (
    <AuthLayout title="Cambia tu contraseña" onSubmit={submit}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Es tu primer ingreso o tu contraseña venció.
      </p>
      <PasswordHint min={me?.password_min_length} />
      <TextField label="Contraseña actual" type="password" value={current} onChange={(e) => setCurrent(e.target.value)} autoComplete="current-password" autoFocus error={form.field('current_password')} />
      <TextField label="Nueva contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" error={form.field('password')} />
      <TextField label="Repetir" type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" />
      <Button variant="primary" type="submit" disabled={form.busy || !current || !password || password !== confirm}>
        Guardar
      </Button>
      <button type="button" className="btn" onClick={() => void logout().then(() => navigate('/ingresar'))}>
        Salir
      </button>
    </AuthLayout>
  )
}

/** Elegir con qué organización trabajar (si la persona está en varias). */
export function ChooseOrgPage() {
  const { me, refresh, logout } = useSession()
  const form = useSubmit()
  const navigate = useNavigate()

  const choose = (orgId: string) =>
    form.run(async () => {
      await api.post('/auth/organizacion', { org_id: orgId })
      await refresh()
      navigate('/', { replace: true })
    })

  return (
    <AuthLayout title="Elige una organización">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Perteneces a varias organizaciones. Cada una tiene sus propios proyectos y datos.
      </p>
      {me?.memberships.map((m) => (
        <button key={m.org_id} type="button" className="btn" style={{ justifyContent: 'space-between' }} disabled={form.busy} onClick={() => void choose(m.org_id)}>
          <span>{m.name}</span>
          <small className="muted">{m.role}</small>
        </button>
      ))}
      {me?.memberships.length === 0 && <Notice tone="info">Todavía no perteneces a ninguna organización.</Notice>}
      <Notice>{form.error?.message}</Notice>
      <button type="button" className="btn" onClick={() => void logout().then(() => navigate('/ingresar'))}>
        Salir
      </button>
    </AuthLayout>
  )
}
