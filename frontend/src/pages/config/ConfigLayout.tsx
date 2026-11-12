import { useState, type ReactNode } from 'react'
import { Link, NavLink } from 'react-router'
import { EmptyState } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { useSession } from '../../lib/session'
import { CONFIG_TABS, SETTING_INDEX } from './configTabs'

export function ConfigLayout({ title, intro, actions, children }: { title: string; intro: string; actions?: ReactNode; children: ReactNode }) {
  const { can } = useSession()
  const tabs = CONFIG_TABS.filter((t) => !t.perm || can(t.perm))

  return (
    <AppShell
      crumb="Proyectos › Configuración"
      title={title}
      actions={actions}
      tabs={
      <nav className="tabs" aria-label="Secciones de configuración">
          {tabs.map((t) => (
            <NavLink key={t.slug} to={`/configuracion/${t.slug}`} className={({ isActive }) => `tb${isActive ? ' on' : ''}`}>
              {t.label}
            </NavLink>
          ))}
        </nav>
      }
    >
      <SettingsSearch tabs={tabs} />
      {intro && (
        <p className="muted" style={{ margin: 0, fontSize: 14 }}>
          {intro}
        </p>
      )}
      {children}
    </AppShell>
  )
}

export function PendingConfigTab({ slug }: { slug: string }) {
  const tab = CONFIG_TABS.find((t) => t.slug === slug)
  return (
    <ConfigLayout title={tab?.label ?? 'Configuración'} intro="">
      <EmptyState title="Esta sección todavía no existe">
        <p className="muted">{tab ? `Llega en el sprint ${tab.sprint}.` : 'Revisa la dirección.'} Puedes ver cómo será en el prototipo.</p>
      </EmptyState>
    </ConfigLayout>
  )
}

/** S33b (UX-03): buscador de ajustes. Lleva a la sección donde está cada ajuste. */
function SettingsSearch({ tabs }: { tabs: { slug: string; label: string }[] }) {
  const [q, setQ] = useState('')
  const allowed = new Map(tabs.map((t) => [t.slug, t.label]))
  const words = q.trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').split(/\s+/).filter(Boolean)
  const plain = (s: string) => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  const hits = words.length === 0 ? [] : [...tabs.map((t) => ({ slug: t.slug, label: t.label })), ...SETTING_INDEX.filter((s) => allowed.has(s.slug))]
    .filter((s) => words.every((w) => plain(`${s.label} ${allowed.get(s.slug) ?? ''}`).includes(w))).slice(0, 8)
  return (
    <div className="cfg-search">
      <input className="in" type="search" placeholder="Buscar un ajuste (por ejemplo «contraseña» o «SLA»)…" aria-label="Buscar un ajuste" value={q} onChange={(e) => setQ(e.target.value)} />
      {words.length > 0 && (
        <ul className="cfg-hits" aria-live="polite">
          {hits.map((h, i) => <li key={i}><Link to={`/configuracion/${h.slug}`} onClick={() => setQ('')}>{h.label}</Link>{h.label !== allowed.get(h.slug) && <span className="muted"> · {allowed.get(h.slug)}</span>}</li>)}
          {hits.length === 0 && <li className="muted">No encontramos ese ajuste en las secciones que puedes abrir.</li>}
        </ul>
      )}
    </div>
  )
}
