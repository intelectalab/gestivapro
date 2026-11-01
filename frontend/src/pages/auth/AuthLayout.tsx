import type { FormEventHandler, ReactNode } from 'react'
import { useAppearance } from '../../lib/useAppearance'

/** Pantallas de ingreso: a la izquierda la marca de la organización, a la derecha el formulario. */
export function AuthLayout({ title, children, onSubmit }: { title: string; children: ReactNode; onSubmit?: FormEventHandler<HTMLFormElement> }) {
  const look = useAppearance()

  return (
    <div className="auth">
      <section className="auth-brand" style={look.login_background_url ? { backgroundImage: `linear-gradient(160deg, rgba(10,30,60,.82), rgba(6,20,40,.9)), url(${look.login_background_url})` } : undefined}>
        {look.logo_url && <img src={look.logo_url} alt={look.display_name} />}
        <h1>{look.login_title || look.display_name}</h1>
        <p>{look.login_text}</p>
      </section>
      <main className="auth-main">
        <form className="auth-form" noValidate onSubmit={(e) => {
          e.preventDefault()
          onSubmit?.(e)
        }}>
          <h2>{title}</h2>
          {children}
        </form>
      </main>
    </div>
  )
}
