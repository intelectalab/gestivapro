import { useEffect, useRef, useState } from 'react'
import { api, onSessionExpired, readError } from '../lib/api'
import { useSession } from '../lib/session'
import { Modal, Notice } from './feedback'
import { TextField } from './forms'
import { Button } from './ui'

type Step = 'credentials' | 'mfa' | 'email_code'

/**
 * S27 (UX-01): cuando la sesión vence mientras alguien trabaja, aparece el ingreso encima de la pantalla
 * (con segundo factor si la cuenta lo tiene). Si vuelve a entrar la misma persona, el pedido que falló se
 * repite solo y no se pierde lo escrito. Si entra otra persona, o se cancela, se va al ingreso normal.
 */
export function SessionGuard() {
  const { status, me } = useSession()
  const [open, setOpen] = useState(false)
  const [step, setStep] = useState<Step>('credentials')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const resolver = useRef<((ok: boolean) => void) | null>(null)
  const who = useRef<{ id: number; email: string; org: string | null } | null>(null)

  useEffect(() => {
    if (status !== 'authenticated' || !me) {
      onSessionExpired(null)
      return
    }
    who.current = { id: me.user.id, email: me.user.email, org: me.organization?.id ?? null }
    onSessionExpired(
      () =>
        new Promise<boolean>((resolve) => {
          resolver.current = resolve
          setStep('credentials')
          setPassword('')
          setCode('')
          setError(null)
          setOpen(true)
        }),
    )
    return () => onSessionExpired(null)
  }, [status, me])

  const finish = (ok: boolean) => {
    setOpen(false)
    resolver.current?.(ok)
    resolver.current = null
    if (!ok) window.location.assign('/ingresar')
  }

  const done = async () => {
    // Misma organización que antes, y comprobar que es la misma persona.
    if (who.current?.org) await api.post('/auth/organizacion', { org_id: who.current.org }).catch(() => undefined)
    const { data } = await api.get<{ data: { user: { id: number } } }>('/auth/yo')
    finish(data.data.user.id === who.current?.id)
  }

  const submit = async () => {
    setBusy(true)
    setError(null)
    try {
      if (step === 'credentials') {
        const { data } = await api.post<{ data: { step: Step | 'done' } }>('/auth/ingresar', { email: who.current?.email, password })
        setPassword('')
        if (data.data.step === 'done') return void (await done())
        setStep(data.data.step)
        return
      }
      await api.post(step === 'mfa' ? '/auth/segundo-factor' : '/auth/codigo-correo', { code })
      await done()
    } catch (e) {
      setError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal
      title="Tu sesión terminó"
      open={open}
      onClose={() => finish(false)}
      footer={<><Button onClick={() => finish(false)}>Salir</Button><Button variant="primary" disabled={busy || (step === 'credentials' ? !password : code.length < 6)} onClick={() => void submit()}>{busy ? 'Ingresando…' : 'Continuar'}</Button></>}
    >
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Pasó mucho tiempo sin actividad. Ingresa de nuevo como <b>{who.current?.email}</b>: lo que estabas haciendo se guarda en cuanto entres.
      </p>
      <form onSubmit={(e) => { e.preventDefault(); void submit() }} style={{ display: 'grid', gap: 10 }}>
        {step === 'credentials' ? (
          <TextField label="Contraseña" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
        ) : (
          <TextField label={step === 'mfa' ? 'Código de la app autenticadora' : 'Código que te enviamos por correo'} inputMode="numeric" autoComplete="one-time-code" maxLength={9} value={code} onChange={(e) => setCode(e.target.value)} />
        )}
        <button type="submit" hidden />
      </form>
      <Notice>{error}</Notice>
    </Modal>
  )
}
