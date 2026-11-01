import type { ReactNode } from 'react'
import { BrowserRouter, Navigate, Route, Routes, useLocation, useParams } from 'react-router'
import { AppearanceProvider } from './components/AppearanceProvider'
import { SessionProvider } from './components/SessionProvider'
import { useSession } from './lib/session'
import { MfaPage, MyAccountPage } from './pages/account/AccountPages'
import { ChooseOrgPage, ForcedPasswordPage } from './pages/auth/AccountSetupPages'
import { InvitationPage } from './pages/auth/InvitationPage'
import { LoginPage } from './pages/auth/LoginPage'
import { RecoverPage, ResetPage } from './pages/auth/RecoveryPages'
import { ComponentsPage } from './pages/ComponentsPage'
import { PendingConfigTab } from './pages/config/ConfigLayout'
import { CONFIG_TABS } from './pages/config/configTabs'
import { AuditLogPage, RolesPage, UsersPage } from './pages/config/PeoplePages'
import { AccessPage, AppearancePage, GeneralPage, MailPage } from './pages/config/SettingsPages'
import { HomePage } from './pages/HomePage'
import { PendingPage } from './pages/PendingPage'
import { OrganizationsPage, PendingPlatformTab, PlatformUsersPage } from './pages/platform/PlatformPages'

function Splash() {
  return (
    <div style={{ minHeight: '100vh', display: 'grid', placeItems: 'center' }} className="muted">
      Cargando…
    </div>
  )
}

/**
 * Exige sesión y, antes de cualquier pantalla, lo que la cuenta deba completar:
 * cambiar la contraseña, activar el segundo factor o elegir organización.
 */
function Protected({ children, allowIncomplete = false }: { children: ReactNode; allowIncomplete?: boolean }) {
  const { status, me } = useSession()
  const location = useLocation()

  if (status === 'loading') return <Splash />
  if (status === 'guest' || !me) return <Navigate to="/ingresar" replace state={{ from: location.pathname }} />
  if (!allowIncomplete) {
    if (me.requires.password_change) return <Navigate to="/cambiar-contrasena" replace />
    if (me.requires.mfa_setup) return <Navigate to="/mi-cuenta/segundo-factor" replace />
    if (me.requires.org_choice) return <Navigate to="/elegir-organizacion" replace />
  }
  return <>{children}</>
}

function GuestOnly({ children }: { children: ReactNode }) {
  const { status } = useSession()
  if (status === 'loading') return <Splash />
  if (status === 'authenticated') return <Navigate to="/" replace />
  return <>{children}</>
}

function ConfigRoute() {
  const { tab = 'general' } = useParams()
  const { can } = useSession()
  const pages: Record<string, ReactNode> = {
    general: <GeneralPage />,
    organizacion: <AppearancePage />,
    usuarios: <UsersPage />,
    roles: <RolesPage />,
    correo: <MailPage />,
    acceso: <AccessPage />,
    auditoria: <AuditLogPage />,
  }
  const meta = CONFIG_TABS.find((t) => t.slug === tab)
  if (meta?.perm && !can(meta.perm)) return <PendingPage />
  return <>{pages[tab] ?? <PendingConfigTab slug={tab} />}</>
}

function PlatformRoute() {
  const { tab = 'organizaciones' } = useParams()
  const { me } = useSession()
  if (!me?.user.is_platform_admin) return <PendingPage />
  if (tab === 'organizaciones') return <OrganizationsPage />
  if (tab === 'usuarios') return <PlatformUsersPage />
  return <PendingPlatformTab slug={tab} />
}

/** La primera pestaña de Configuración que la persona puede ver. */
function ConfigHome() {
  const { can } = useSession()
  const first = CONFIG_TABS.find((t) => t.perm && can(t.perm))
  return <Navigate to={`/configuracion/${first?.slug ?? 'general'}`} replace />
}

export default function App() {
  return (
    <SessionProvider>
      <AppearanceProvider>
        <BrowserRouter>
          <Routes>
            <Route path="/ingresar" element={<GuestOnly><LoginPage /></GuestOnly>} />
            <Route path="/recuperar" element={<GuestOnly><RecoverPage /></GuestOnly>} />
            <Route path="/restablecer" element={<ResetPage />} />
            <Route path="/invitacion/:token" element={<InvitationPage />} />
            <Route path="/cambiar-contrasena" element={<Protected allowIncomplete><ForcedPasswordPage /></Protected>} />
            <Route path="/elegir-organizacion" element={<Protected allowIncomplete><ChooseOrgPage /></Protected>} />
            <Route path="/mi-cuenta/segundo-factor" element={<Protected allowIncomplete><MfaPage /></Protected>} />

            <Route path="/" element={<Protected><HomePage /></Protected>} />
            <Route path="/mi-cuenta" element={<Protected><MyAccountPage /></Protected>} />
            <Route path="/configuracion" element={<Protected><ConfigHome /></Protected>} />
            <Route path="/configuracion/:tab" element={<Protected><ConfigRoute /></Protected>} />
            <Route path="/plataforma" element={<Protected><Navigate to="/plataforma/organizaciones" replace /></Protected>} />
            <Route path="/plataforma/:tab" element={<Protected><PlatformRoute /></Protected>} />
            <Route path="/componentes" element={<Protected><ComponentsPage /></Protected>} />
            <Route path="*" element={<Protected><PendingPage /></Protected>} />
          </Routes>
        </BrowserRouter>
      </AppearanceProvider>
    </SessionProvider>
  )
}
