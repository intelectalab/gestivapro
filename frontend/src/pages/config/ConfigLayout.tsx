import type { ReactNode } from 'react'
import { NavLink } from 'react-router'
import { EmptyState, NewBadge } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { useSession } from '../../lib/session'
import { CONFIG_TABS } from './configTabs'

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
              {t.label} {t.isNew && <NewBadge />}
            </NavLink>
          ))}
        </nav>
      }
    >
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
