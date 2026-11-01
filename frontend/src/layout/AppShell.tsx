import type { ReactNode } from 'react'
import { Link, NavLink } from 'react-router'
import { NewBadge } from '../components/ui'
import { useAppearance, useLabel } from '../lib/useAppearance'
import { GLOBAL_NAV } from './navigation'

const BRAND_ICON = (
  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" style={{ color: 'var(--brand)' }}>
    <rect x="4" y="4" width="16" height="16" rx="3" />
    <path d="M9 9h6M9 13h4" />
  </svg>
)

function Sidebar() {
  const appearance = useAppearance()
  const label = useLabel()

  return (
    <aside className="tf-side" aria-label="Menú principal">
      <Link className="tf-brand" to="/" aria-label={`Inicio de ${appearance.display_name}`}>
        {appearance.logo_url ? <img src={appearance.logo_url} alt="" /> : <i>{BRAND_ICON}</i>}
        <b>{appearance.display_name}</b>
      </Link>
      <div className="tf-ctx">
        <span className="av">?</span>
        <span>
          <b style={{ fontSize: 14 }}>Sin sesión</b>
          <small>El ingreso llega en S1</small>
        </span>
      </div>
      {GLOBAL_NAV.map((item, i) => {
        if (item.kind === 'section') return <div key={i} className="tf-sec">{item.label}</div>
        if (item.kind === 'divider') return <div key={i} className="tf-div" />
        return (
          <NavLink key={item.to} to={item.to} end className={({ isActive }) => `nv${isActive ? ' on' : ''}`}>
            <span>{label(item.labelKey, item.label)}</span>
            {item.isNew && <NewBadge />}
          </NavLink>
        )
      })}
    </aside>
  )
}

export function AppShell({ crumb, title, actions, children }: { crumb: string; title: string; actions?: ReactNode; children: ReactNode }) {
  return (
    <div style={{ minHeight: '100vh', display: 'flex', flexWrap: 'wrap', alignItems: 'stretch' }}>
      <Sidebar />
      <div style={{ flex: '999 1 560px', minWidth: 0, display: 'flex', flexDirection: 'column' }}>
        <header className="tf-top">
          <div style={{ flex: '1 1 260px' }}>
            <div className="crumb">{crumb}</div>
            <h1>{title}</h1>
          </div>
          <label className="tf-search">
            Buscar
            <input type="search" placeholder="Buscar o ejecutar un comando…" disabled title="La búsqueda llega en S7" />
          </label>
          {actions}
        </header>
        <main className="tf-main">{children}</main>
      </div>
    </div>
  )
}
