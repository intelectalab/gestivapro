import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Link, NavLink, useLocation, useNavigate } from 'react-router'
import { ThemeToggle } from '../components/ThemeToggle'
import { DefaultLogo } from '../components/DefaultLogo'
import { HelpButton } from '../help/HelpButton'
import { GlobalSearch } from '../pages/search/GlobalSearch'
import { NoticeBell } from '../pages/delivery/NoticeBell'
import { NewProjectButton } from '../pages/projects/NewProjectModal'
import { PlanBanner } from '../pages/billing/PlanBanner'
import { AiChatDrawer } from '../components/AiChatDrawer'
import { HelpDrawer } from '../help/HelpDrawer'
import { initials, useSession } from '../lib/session'
import { useAppearance, useLabel } from '../lib/useAppearance'
import { useAuditAccess } from '../lib/audits'
import { ArrowLeft, Menu } from 'lucide-react'
import { NAV_ICONS } from './navIcons'
import { visibleNav, type NavItem } from './navigation'

function Sidebar({ open, items, context }: { open: boolean; items?: NavItem[]; context?: ReactNode }) {
  const appearance = useAppearance()
  const label = useLabel()
  const { me } = useSession()
  useAuditAccess(me ? `${me.user.id}:${me.organization?.id ?? ''}` : '')

  return (
    <aside id="tf-menu" className={`tf-side${open ? ' open' : ''}`} aria-label="Menú principal">
      <Link className="tf-brand" to="/" aria-label={`Inicio de ${appearance.display_name}`}>
        {appearance.logo_url ? <img src={appearance.logo_url} alt="" /> : <DefaultLogo />}
        <b>{appearance.display_name}</b>
      </Link>
      {context ?? (me && (
        <Link className="tf-ctx" to="/mi-cuenta">
          <span className="av">{initials(me.user.name)}</span>
          <span>
            <b style={{ fontSize: 14 }}>{me.user.name}</b>
            <small>{me.user.is_platform_admin ? 'Superadministrador' : (me.role?.name ?? 'Sin organización')}</small>
          </span>
        </Link>
      ))}
      {visibleNav(me, appearance, items).map((item, i) => {
        if (item.kind === 'section') return <div key={i} className="tf-sec">{item.label}</div>
        if (item.kind === 'back') return <NavLink key={i} className="nv" to={item.to} end><ArrowLeft aria-hidden="true" /><span>{item.label.replace(/^← /, '')}</span></NavLink>
        if (item.kind === 'divider') return <div key={i} className="tf-div" />
        return (
          <NavLink key={item.to} to={item.to} end={item.to === '/'} className={({ isActive }) => `nv${isActive ? ' on' : ''}`}>
            {(() => {
              const Icon = NAV_ICONS[item.labelKey]
              return Icon ? <Icon aria-hidden="true" /> : null
            })()}
            <span>{label(item.labelKey, item.label)}</span>
            {item.count ? <span className={`nv-count${item.countBad ? ' bad' : ''}`} aria-label={`${item.count} abiertos`}>{item.count > 99 ? '99+' : item.count}</span> : null}
          </NavLink>
        )
      })}
    </aside>
  )
}

function UserMenu() {
  const { me, logout } = useSession()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const ref = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false)
    document.addEventListener('mousedown', close)
    return () => document.removeEventListener('mousedown', close)
  }, [open])

  if (!me) return null

  return (
    <div className="tf-usermenu" ref={ref}>
      <button type="button" className="tf-avatar" style={{ border: 0, cursor: 'pointer' }} aria-label="Mi cuenta" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
        {initials(me.user.name)}
      </button>
      {open && (
        <ul>
          <li className="who">
            <b>{me.user.name}</b>
            <div className="muted">{me.user.email}</div>
            {me.organization && <div className="muted">{me.organization.name}{me.role ? ` · ${me.role.name}` : ''}</div>}
          </li>
          <li>
            <Link to="/mi-cuenta">Mi cuenta</Link>
          </li>
          <li>
            <Link to="/mi-cuenta/segundo-factor">Segundo factor</Link>
          </li>
          {me.memberships.length > 1 && (
            <li>
              <Link to="/elegir-organizacion">Cambiar de organización</Link>
            </li>
          )}
          <li>
            <button
              type="button"
              onClick={async () => {
                await logout()
                navigate('/ingresar')
              }}
            >
              Salir
            </button>
          </li>
        </ul>
      )}
    </div>
  )
}

/** Banda de pestañas bajo la cabecera; la pestaña activa siempre queda a la vista. */
function SubNav({ children }: { children: ReactNode }) {
  const ref = useRef<HTMLDivElement>(null)
  const { pathname } = useLocation()
  useEffect(() => {
    ref.current?.querySelector('.tb.on')?.scrollIntoView({ block: 'nearest', inline: 'center' })
  }, [pathname])
  return (
    <div className="tf-subnav" ref={ref}>
      {children}
    </div>
  )
}

export function AppShell({ crumb, title, actions, search, tabs, hero, nav, navContext, children }: { crumb: string; title: string; actions?: ReactNode; search?: ReactNode; tabs?: ReactNode; hero?: ReactNode; nav?: NavItem[]; navContext?: ReactNode; children: ReactNode }) {
  const { pathname } = useLocation()
  // El menú del celular queda abierto solo en la página donde se abrió: al navegar se cierra.
  const [openOn, setOpenOn] = useState<string | null>(null)
  const menuOpen = openOn === pathname
  const setMenuOpen = (fn: (v: boolean) => boolean) => setOpenOn(fn(menuOpen) ? pathname : null)
  const { footer, display_name } = useAppearance()
  // La miga empieza con el nombre del sistema que eligió la organización (por defecto «Proyectos»).
  const trail = crumb.replace(/^Proyectos/, display_name)

  return (
    <div style={{ minHeight: '100vh', display: 'flex', flexWrap: 'wrap', alignItems: 'stretch' }}>
      <Sidebar open={menuOpen} items={nav} context={navContext} />
      <div style={{ flex: '999 1 560px', minWidth: 0, display: 'flex', flexDirection: 'column' }}>
        <header className="tf-top">
          <button type="button" className="btn tf-iconbtn tf-menu-toggle" aria-controls="tf-menu" aria-expanded={menuOpen} aria-label={menuOpen ? 'Cerrar menú' : 'Abrir menú'} onClick={() => setMenuOpen((v) => !v)}>
            <Menu size={18} aria-hidden="true" />
          </button>
          <div style={{ flex: '1 1 200px', minWidth: 0 }}>
            <div className="crumb">{trail}</div>
            <h1>{title}</h1>
          </div>
          {search ?? <GlobalSearch />}
          <span className="tf-actions">{actions ?? <NewProjectButton />}</span>
          <AiChatDrawer />
          <HelpDrawer />
          <HelpButton />
          <ThemeToggle />
          <NoticeBell />
          <UserMenu />
        </header>
        {hero}
        <PlanBanner />
        {tabs && <SubNav>{tabs}</SubNav>}
        <main className="tf-main">{children}</main>
        {footer && (
          <footer className="muted" style={{ padding: '0 28px 24px', fontSize: 12.5 }}>
            {footer}
          </footer>
        )}
      </div>
    </div>
  )
}
