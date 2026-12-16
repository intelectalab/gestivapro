import type { FormEventHandler, ReactNode } from 'react'
import { DefaultLogo } from '../../components/DefaultLogo'
import { ThemeToggle } from '../../components/ThemeToggle'
import { DEFAULT_APPEARANCE } from '../../lib/appearance'
import { useAppearance } from '../../lib/useAppearance'

/** Lo que hace el sistema, en tres pasos que sí son una secuencia: se planifica, se revisa y se certifica. */
const STEPS = [
  { title: 'Planifica', text: 'Sprints, Gantt y entregas' },
  { title: 'Revisa', text: 'Código, dependencias y web' },
  { title: 'Certifica', text: 'Informes con QR verificable' },
]

function Brand({ light }: { light?: boolean }) {
  const look = useAppearance()
  return (
    <div className={`auth-mark${light ? ' light' : ''}`}>
      {look.logo_url ? <img src={look.logo_url} alt="" /> : <DefaultLogo />}
      <b>{look.display_name}</b>
    </div>
  )
}

/** Sello de fondo del panel: «apto para Producción», con el visto en el color de acento de la organización. */
function PanelSeal() {
  return (
    <svg className="auth-seal" viewBox="0 0 150 150" aria-hidden="true">
      <defs>
        <path id="auth-seal-ring" d="M75,75 m-58,0 a58,58 0 1,1 116,0 a58,58 0 1,1 -116,0" />
      </defs>
      <circle cx="75" cy="75" r="72" fill="none" stroke="currentColor" strokeWidth="1.5" />
      <circle cx="75" cy="75" r="46" fill="none" stroke="currentColor" strokeWidth="1" strokeDasharray="2 3" />
      <text fill="currentColor" style={{ font: '700 10.5px var(--font-title)' }} textLength="364" lengthAdjust="spacing">
        <textPath href="#auth-seal-ring">ESTÁNDAR MÍNIMO · 21 DE 21 · APTO PARA PRODUCCIÓN · </textPath>
      </text>
      <path d="M58 76l11 11 23-24" fill="none" stroke="var(--accent)" strokeWidth="5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  )
}

/**
 * Pantallas de ingreso. Rediseño «sello» (16/12/2026): a la izquierda el panel grafito con la frase de la
 * organización (o la de fábrica), el sello y los tres pasos; a la derecha el formulario sobre blanco.
 * Si la organización subió una imagen de fondo, va bajo el grafito. Sin selector de perfil (S1).
 */
export function AuthLayout({ title, children, onSubmit }: { title: string; children: ReactNode; onSubmit?: FormEventHandler<HTMLFormElement> }) {
  const look = useAppearance()
  const year = new Date().getFullYear()
  // Organizaciones que guardaron el título viejo de fábrica (su propio nombre) ven la frase nueva.
  const heading = !look.login_title || look.login_title === look.display_name ? DEFAULT_APPEARANCE.login_title : look.login_title

  return (
    <div className="auth">
      <section className="auth-brand" style={look.login_background_url ? { backgroundImage: `linear-gradient(160deg, rgba(27,34,48,.9), rgba(14,18,24,.94)), url(${look.login_background_url})` } : undefined}>
        <Brand light />
        <PanelSeal />
        <div className="auth-hero">
          <h1>{heading}</h1>
          <p>{look.login_text}</p>
          <ol className="auth-steps">
            {STEPS.map((s) => (
              <li key={s.title}>
                <b>{s.title}</b>
                <span>{s.text}</span>
              </li>
            ))}
          </ol>
        </div>
        <small className="auth-foot">© {year} {look.display_name}{look.footer ? ` · ${look.footer}` : ''}</small>
      </section>
      <main className="auth-main">
        <ThemeToggle className="btn tf-iconbtn auth-theme" />
        <form className="auth-form" noValidate onSubmit={(e) => {
          e.preventDefault()
          onSubmit?.(e)
        }}>
          <Brand />
          <h2>{title}</h2>
          {children}
        </form>
      </main>
    </div>
  )
}
