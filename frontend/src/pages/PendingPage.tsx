import { Link, useLocation } from 'react-router'
import { EmptyState } from '../components/ui'
import { AppShell } from '../layout/AppShell'
import { findNav } from '../layout/navigation'

/** Aviso para las opciones del menú que todavía no se construyen. */
export function PendingPage() {
  const { pathname } = useLocation()
  const item = findNav(pathname)
  const title = item?.label ?? 'Página no encontrada'

  return (
    <AppShell crumb="Proyectos" title={title}>
      {item ? (
        <EmptyState title="Esta pantalla todavía no existe">
          <p className="muted">Llega en el sprint {item.sprint}. Puedes ver cómo será en el prototipo.</p>
        </EmptyState>
      ) : (
        <EmptyState title="No encontramos esta página">
          <p className="muted">Revisa la dirección o vuelve al inicio desde el menú.</p>
        </EmptyState>
      )}
    </AppShell>
  )
}

/** La persona no tiene permiso para esta sección (el servidor también lo niega). */
export function NoAccessPage() {
  const { pathname } = useLocation()
  const item = findNav(pathname)

  return (
    <AppShell crumb="Proyectos" title={item?.label ?? 'Sin permiso'}>
      <EmptyState title="No tienes permiso para ver esta sección">
        <p className="muted">Si la necesitas, pídele acceso al administrador de tu organización. <Link to="/">Volver al inicio</Link></p>
      </EmptyState>
    </AppShell>
  )
}
