import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Modal, Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button } from '../../components/ui'
import { api, readError, type ApiErrors } from '../../lib/api'
import { useSubmit } from '../../lib/useSubmit'
import './billing.css'

type Legal = { kind: 'terminos' | 'privacidad' | 'tratamiento'; name: string; version: string; body: string }
type SignupView = { enabled: boolean; trial_days?: number; legal?: Legal[]; stamp?: string; trap?: string }

const CHECKS: { kind: Legal['kind']; before: string; link: string; after?: (l: Legal) => string }[] = [
  { kind: 'terminos', before: 'Acepto los ', link: 'términos y condiciones', after: (l) => ` (versión ${l.version})` },
  { kind: 'privacidad', before: 'Acepto la ', link: 'política de privacidad' },
  { kind: 'tratamiento', before: 'Acepto el ', link: 'acuerdo de tratamiento de datos', after: () => ' (Ley 29733)' },
]

/** Pantalla de registro con la marca del producto (no de una organización: todavía no existe). */
function SignupLayout({ children, trialDays = 14 }: { children: ReactNode; trialDays?: number }) {
  return (
    <div className="auth signup">
      <section className="auth-brand signup-brand">
        <div className="signup-logo"><i aria-hidden="true">✓</i> Sello de Software</div>
        <h1>Sabe si el software que te entregan es seguro y está bien hecho</h1>
        <ul className="signup-checks">
          <li>Escaneo de código, secretos, dependencias y web en tu propio servidor.</li>
          <li>Ninguna entrega pasa a Producción sin el Estándar mínimo.</li>
          <li>Informes de auditoría en español con QR verificable.</li>
        </ul>
        <p className="signup-trial">{trialDays} días de prueba. Sin tarjeta.</p>
      </section>
      <main className="auth-main">{children}</main>
    </div>
  )
}

/** S14-1 · Registro público de una empresa: crea la cuenta y empieza la prueba gratuita al confirmar el correo. */
export function SignupPage() {
  const [view, setView] = useState<SignupView | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [v, setV] = useState({ business_name: '', ruc: '', name: '', email: '', password: '' })
  const [accepted, setAccepted] = useState<Record<string, boolean>>({})
  const [trap, setTrap] = useState('')
  const [reading, setReading] = useState<Legal | null>(null)
  const [sent, setSent] = useState<string | null>(null)
  const form = useSubmit()
  const top = useRef<HTMLDivElement>(null)

  useEffect(() => {
    api.get<{ data: SignupView }>('/registro').then(({ data }) => setView(data.data)).catch((e) => setLoadError(readError(e).message))
  }, [])

  const legal = (kind: Legal['kind']) => view?.legal?.find((l) => l.kind === kind)
  const allAccepted = CHECKS.every((c) => accepted[c.kind] && legal(c.kind))

  const submit = () =>
    form.run(async () => {
      if (!view?.stamp || !view.trap) return
      const body = {
        ...v,
        ruc: v.ruc.trim(),
        accepted: Object.fromEntries((view.legal ?? []).map((l) => [l.kind, l.version])),
        stamp: view.stamp,
        [view.trap]: trap,
      }
      try {
        const { data } = await api.post<{ message: string }>('/registro', body)
        setSent(data.message)
      } finally {
        top.current?.scrollIntoView({ block: 'start' })
      }
    })

  if (!view) {
    return (
      <SignupLayout>
        <div className="auth-form"><h2>Crea la cuenta de tu empresa</h2>{loadError ? <Notice>{loadError}</Notice> : <p className="muted">Cargando…</p>}</div>
      </SignupLayout>
    )
  }

  if (!view.enabled) {
    return (
      <SignupLayout>
        <div className="auth-form">
          <h2>Registro</h2>
          <Notice tone="info">El registro todavía no está abierto. Si tu empresa ya tiene cuenta, pide a su administrador que te invite.</Notice>
          <Link to="/ingresar">Ingresar</Link>
        </div>
      </SignupLayout>
    )
  }

  if (sent) {
    return (
      <SignupLayout trialDays={view.trial_days}>
        <div className="auth-form" ref={top}>
          <h2>Revisa tu correo</h2>
          <Notice tone="ok">{sent}</Notice>
          <p className="muted" style={{ margin: 0, fontSize: 14 }}>Abre el enlace del correo para crear la cuenta. Si no llega en unos minutos, revisa la carpeta de correo no deseado.</p>
          <Link to="/ingresar">Ir a ingresar</Link>
        </div>
      </SignupLayout>
    )
  }

  const err = (name: string) => form.field(name)
  const general: ApiErrors | null = form.error && !['business_name', 'ruc', 'name', 'email', 'password', 'accepted'].some((f) => form.field(f)) ? form.error : null

  return (
    <SignupLayout trialDays={view.trial_days}>
      <form className="auth-form signup-form" noValidate onSubmit={(e) => { e.preventDefault(); void submit() }}>
        <div ref={top} />
        <h2>Crea la cuenta de tu empresa</h2>
        <TextField label="Razón social" value={v.business_name} onChange={(e) => setV({ ...v, business_name: e.target.value })} autoComplete="organization" maxLength={150} required error={err('business_name')} />
        <TextField label="RUC" value={v.ruc} onChange={(e) => setV({ ...v, ruc: e.target.value.replace(/\D/g, '').slice(0, 11) })} inputMode="numeric" maxLength={11} required error={err('ruc')} hint="11 dígitos." />
        <div className="signup-row">
          <TextField label="Tu nombre" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} autoComplete="name" maxLength={120} required error={err('name')} />
          <TextField label="Correo de trabajo" type="email" value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} autoComplete="email" maxLength={255} required error={err('email')} />
        </div>
        <TextField label="Contraseña" type="password" value={v.password} onChange={(e) => setV({ ...v, password: e.target.value })} autoComplete="new-password" required error={err('password')} hint="Mínimo 12 caracteres. Una frase fácil de recordar es mejor que una palabra rara." />
        <fieldset className="card signup-legal">
          <legend className="sr-only">Textos legales</legend>
          {CHECKS.map((c) => {
            const l = legal(c.kind)
            return (
              <label key={c.kind} className="signup-check">
                <input type="checkbox" checked={!!accepted[c.kind]} disabled={!l} onChange={(e) => setAccepted({ ...accepted, [c.kind]: e.target.checked })} />
                <span>
                  {c.before}
                  <button type="button" className="linkbtn" disabled={!l} onClick={() => l && setReading(l)}>{c.link}</button>
                  {l && c.after ? c.after(l) : ''}
                </span>
              </label>
            )
          })}
          {err('accepted') && <span className="field-error">{err('accepted')}</span>}
        </fieldset>
        {/* Campo trampa: las personas no lo ven ni lo alcanzan con el teclado; los robots lo llenan. */}
        <div className="pubform-trap" aria-hidden="true">
          <label htmlFor="sg-trap">No llenar este campo</label>
          <input id="sg-trap" name={view.trap} type="text" tabIndex={-1} autoComplete="off" value={trap} onChange={(e) => setTrap(e.target.value)} />
        </div>
        <Notice>{general?.message}</Notice>
        <Button variant="accent" type="submit" disabled={form.busy || !allAccepted}>{form.busy ? 'Creando la cuenta…' : `Empezar prueba de ${view.trial_days ?? 14} días`}</Button>
        <p className="signup-login">¿Ya tienes cuenta? <Link to="/ingresar">Ingresa</Link></p>
      </form>
      <Modal title={reading ? `${reading.name} · versión ${reading.version}` : ''} open={!!reading} onClose={() => setReading(null)}>
        <div className="signup-legal-text">{reading?.body}</div>
      </Modal>
    </SignupLayout>
  )
}

/** S14-1 · Enlace del correo: confirma la cuenta y crea la organización con su prueba. */
export function SignupConfirmPage() {
  const [params] = useSearchParams()
  const token = params.get('token') ?? ''
  const [state, setState] = useState<{ ok: boolean; message: string } | null>(null)
  const done = useRef(false)

  useEffect(() => {
    if (done.current) return
    done.current = true // el enlace sirve una sola vez: no se envía dos veces (modo estricto de React)
    if (!/^[A-Za-z0-9]{48}$/.test(token)) {
      setState({ ok: false, message: 'El enlace no está completo. Ábrelo otra vez desde el correo.' })
      return
    }
    api.post<{ message: string }>('/registro/confirmar', { token })
      .then(({ data }) => setState({ ok: true, message: data.message }))
      .catch((e) => setState({ ok: false, message: readError(e).message }))
  }, [token])

  return (
    <SignupLayout>
      <div className="auth-form">
        <h2>Confirmar la cuenta</h2>
        {!state && <p className="muted">Confirmando…</p>}
        {state && <Notice tone={state.ok ? 'ok' : 'error'}>{state.message}</Notice>}
        {state?.ok && <Link className="btn p" to="/ingresar">Ingresar</Link>}
        {state && !state.ok && <Link to="/registro">Volver al registro</Link>}
      </div>
    </SignupLayout>
  )
}

/** En la pantalla de ingreso: invita a registrarse solo si el registro está abierto. */
export function SignupLink() {
  const [open, setOpen] = useState(false)
  useEffect(() => {
    api.get<{ data: SignupView }>('/registro').then(({ data }) => setOpen(data.data.enabled)).catch(() => undefined)
  }, [])
  return open ? <Link to="/registro">¿Tu empresa todavía no tiene cuenta? Prueba gratis</Link> : null
}
