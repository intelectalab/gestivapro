import { useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api } from '../../lib/api'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'
import { SignupLink } from '../billing/SignupPages'
import { AuthLayout } from './AuthLayout'

type Step = 'credentials' | 'mfa' | 'email_code'

/** Ingresar: correo y contraseña; luego, si corresponde, código de la app o código por correo. */
export function LoginPage() {
  const [step, setStep] = useState<Step>('credentials')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [useRecovery, setUseRecovery] = useState(false)
  const form = useSubmit()
  const { refresh } = useSession()
  const navigate = useNavigate()

  // Si se recarga la página a mitad del ingreso, se retoma el paso pendiente.
  useEffect(() => {
    api.get<{ data: { step: Step | null } }>('/auth/paso').then(({ data }) => data.data.step && setStep(data.data.step)).catch(() => undefined)
  }, [])

  async function finish() {
    await refresh()
    navigate('/', { replace: true })
  }

  const submit = () =>
    form.run(async () => {
      if (step === 'credentials') {
        const { data } = await api.post<{ data: { step: Step | 'done' } }>('/auth/ingresar', { email, password })
        setPassword('')
        if (data.data.step === 'done') return void (await finish())
        setStep(data.data.step)
        return
      }
      await api.post(step === 'mfa' ? '/auth/segundo-factor' : '/auth/codigo-correo', { code })
      await finish()
    })

  if (step === 'mfa') {
    return (
      <AuthLayout title="Segundo factor" onSubmit={submit}>
        <p className="muted" style={{ margin: 0, fontSize: 14 }}>
          {useRecovery ? 'Escribe uno de tus códigos de recuperación. Cada uno sirve una sola vez.' : 'Abre tu app autenticadora y escribe el código de 6 dígitos.'}
        </p>
        <TextField label={useRecovery ? 'Código de recuperación' : 'Código de la app autenticadora'} value={code} onChange={(e) => setCode(e.target.value)} inputMode={useRecovery ? 'text' : 'numeric'} autoComplete="one-time-code" maxLength={useRecovery ? 9 : 6} autoFocus error={form.field('code')} />
        <Notice>{form.error && !form.field('code') ? form.error.message : null}</Notice>
        <Button variant="primary" type="submit" disabled={form.busy || code.length < 6}>
          Verificar
        </Button>
        <button type="button" className="btn" onClick={() => { setUseRecovery((v) => !v); setCode('') }}>
          {useRecovery ? 'Usar el código de la app' : 'Perdí mi celular: usar un código de recuperación'}
        </button>
        <a href="/ingresar" onClick={() => setStep('credentials')}>← Volver a ingresar</a>
      </AuthLayout>
    )
  }

  if (step === 'email_code') {
    return (
      <AuthLayout title="Código de ingreso" onSubmit={submit}>
        <p className="muted" style={{ margin: 0, fontSize: 14 }}>
          Enviamos un código de 6 dígitos a tu correo. Vence en 10 minutos.
        </p>
        <TextField label="Código" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} inputMode="numeric" autoComplete="one-time-code" maxLength={6} autoFocus error={form.field('code')} />
        <Notice>{form.error && !form.field('code') ? form.error.message : null}</Notice>
        <Notice tone="ok">{form.ok}</Notice>
        <Button variant="primary" type="submit" disabled={form.busy || code.length !== 6}>
          Verificar
        </Button>
        <button type="button" className="btn" disabled={form.busy} onClick={() => form.run(async () => (await api.post<{ message: string }>('/auth/codigo-correo/reenviar')).data.message)}>
          Enviar otro código
        </button>
        <a href="/ingresar" onClick={() => setStep('credentials')}>← Volver a ingresar</a>
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Ingresar" onSubmit={submit}>
      <TextField label="Correo" type="email" value={email} onChange={(e) => setEmail(e.target.value)} autoComplete="username" autoFocus required />
      <TextField label="Contraseña" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" required />
      <Notice>{form.error?.message}</Notice>
      <Button variant="primary" type="submit" disabled={form.busy || !email || !password}>
        {form.busy ? 'Ingresando…' : 'Ingresar'}
      </Button>
      <Link to="/recuperar">¿Olvidaste tu contraseña?</Link>
      <SignupLink />
    </AuthLayout>
  )
}
