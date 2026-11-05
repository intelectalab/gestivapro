import type { FormEventHandler, ReactNode } from 'react'
import { ClipboardCheck, PackageCheck, ShieldCheck } from 'lucide-react'
import { DefaultLogo } from '../../components/DefaultLogo'
import { ThemeToggle } from '../../components/ThemeToggle'
import { useAppearance } from '../../lib/useAppearance'

/** Lo que hace el sistema, en tres tarjetas del panel de marca (como la portada del gestor EGGP). */
const FEATURES = [
  { icon: ShieldCheck, title: 'Seguridad', text: 'Escaneo de código, dependencias y web' },
  { icon: PackageCheck, title: 'Entregas', text: 'Estándar mínimo antes de Producción' },
  { icon: ClipboardCheck, title: 'Auditorías', text: 'Informes con QR verificable' },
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

/**
 * Pantallas de ingreso con el estilo del gestor EGGP: a la izquierda el panel con el degradado del color
 * principal (o la imagen de fondo de la organización), a la derecha el formulario sobre blanco.
 * Sin selector de perfil: el rol sale de la cuenta (entrada única, S1).
 */
export function AuthLayout({ title, children, onSubmit }: { title: string; children: ReactNode; onSubmit?: FormEventHandler<HTMLFormElement> }) {
  const look = useAppearance()
  const year = new Date().getFullYear()

  return (
    <div className="auth">
      <section className="auth-brand" style={look.login_background_url ? { backgroundImage: `linear-gradient(160deg, rgba(10,30,60,.82), rgba(6,20,40,.9)), url(${look.login_background_url})` } : undefined}>
        <Brand light />
        <div className="auth-hero">
          <h1>{look.login_title || look.display_name}</h1>
          <p>{look.login_text}</p>
          <ul className="auth-cards">
            {FEATURES.map(({ icon: Icon, title: t, text }) => (
              <li key={t}>
                <Icon size={18} aria-hidden="true" />
                <b>{t}</b>
                <span>{text}</span>
              </li>
            ))}
          </ul>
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
