import { Link } from 'react-router'
import { EmptyState } from '../components/ui'
import { AppShell } from '../layout/AppShell'
import { useSession } from '../lib/session'

/** Inicio: por ahora da la bienvenida y lleva a lo que ya existe. El dashboard con datos llega en S5 y S8. */
export function HomePage() {
  const { me, can } = useSession()
  const first = me?.user.name.split(' ')[0] ?? ''

  return (
    <AppShell crumb="Proyectos" title="Dashboard">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Aquí verás tus proyectos y su semáforo de entrega.
      </p>
      <EmptyState title={`Hola, ${first}`}>
        <p className="muted">
          {me?.organization ? `Estás en ${me.organization.name}.` : 'Todavía no estás en ninguna organización.'} Los proyectos llegan en S2 y el dashboard con el semáforo de entregas, en S5.
        </p>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', justifyContent: 'center' }}>
          {can('users_manage') && <Link className="btn p" to="/configuracion/usuarios">Invitar a tu equipo</Link>}
          {can('settings_manage') && <Link className="btn" to="/configuracion/organizacion">Personalizar la apariencia</Link>}
          {me?.user.is_platform_admin && <Link className="btn" to="/plataforma/organizaciones">Ir a la Plataforma</Link>}
          {!me?.user.mfa_enabled && <Link className="btn" to="/mi-cuenta/segundo-factor">Activar el segundo factor</Link>}
        </div>
      </EmptyState>
    </AppShell>
  )
}
