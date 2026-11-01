import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { useSubmit } from '../../lib/useSubmit'
import { AuthLayout } from './AuthLayout'

/** Recuperar contraseña: siempre responde igual, exista o no la cuenta. */
export function RecoverPage() {
  const [email, setEmail] = useState('')
  const form = useSubmit()

  return (
    <AuthLayout title="Recuperar contraseña" onSubmit={() => form.run(async () => (await api.post<{ message: string }>('/auth/recuperar', { email })).data.message)}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Te enviaremos un enlace para crear una nueva contraseña.
      </p>
      <TextField label="Correo" type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="username" autoFocus error={form.field('email')} />
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error && !form.field('email') ? form.error.message : null}</Notice>
      <Button variant="primary" type="submit" disabled={form.busy || !email}>
        Enviar enlace
      </Button>
      <Link to="/ingresar">← Volver a ingresar</Link>
    </AuthLayout>
  )
}

/** Nueva contraseña desde el enlace del correo (también la primera del superadministrador). */
export function ResetPage() {
  const [params] = useSearchParams()
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const form = useSubmit()
  const navigate = useNavigate()

  const submit = () =>
    form.run(async () => {
      await api.post('/auth/restablecer', { token: params.get('token'), email: params.get('email'), password, password_confirmation: confirm })
      navigate('/ingresar?listo=1', { replace: true })
    })

  return (
    <AuthLayout title="Nueva contraseña" onSubmit={submit}>
      <PasswordHint />
      <TextField label="Nueva contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" autoFocus error={form.field('password')} />
      <TextField label="Repetir" type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="new-password" />
      <Notice>{form.error && !form.field('password') ? form.error.message : null}</Notice>
      <Button variant="primary" type="submit" disabled={form.busy || !password || password !== confirm}>
        Guardar y entrar
      </Button>
      <Link to="/ingresar">← Volver a ingresar</Link>
    </AuthLayout>
  )
}

export function PasswordHint({ min = 12 }: { min?: number }) {
  return (
    <p className="muted" style={{ margin: 0, fontSize: 13 }}>
      Usa al menos {min} caracteres. Una frase de varias palabras es fácil de recordar y difícil de adivinar. No uses tu nombre ni tu correo.
    </p>
  )
}
