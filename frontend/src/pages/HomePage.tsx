import { Link } from 'react-router'
import { EmptyState } from '../components/ui'
import { AppShell } from '../layout/AppShell'
import { useAppearance } from '../lib/useAppearance'

/** Pantalla de inicio de S0: el armazón con el diseño del prototipo, todavía sin datos. */
export function HomePage() {
  const { product_name } = useAppearance()

  return (
    <AppShell crumb="Proyectos" title="Dashboard">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Aquí verás tus proyectos y su semáforo de entrega.
      </p>
      <EmptyState title={`${product_name} está en construcción`}>
        <p className="muted">
          Esta es la base del sistema (sprint S0): el diseño, el menú y los componentes. El ingreso, las organizaciones y los usuarios llegan en S1; los
          proyectos, en S2.
        </p>
        <Link className="btn p" to="/componentes">
          Ver los componentes
        </Link>
      </EmptyState>
    </AppShell>
  )
}
