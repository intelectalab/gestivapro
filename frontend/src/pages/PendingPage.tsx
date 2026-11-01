import { useLocation } from 'react-router'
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
