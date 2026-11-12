import type { ReactNode } from 'react'
import { DefectsPage } from './pages/delivery/DefectsPage'
import { QualityCenterPage } from './pages/delivery/QualityCenterPage'
import { TestingPage } from './pages/delivery/TestingPages'
import { DeliveryRecordPage, OrgDeliveriesPage, ProjectDeliveriesPage } from './pages/delivery/DeliveryRecordPages'
import { BrowserRouter, Navigate, Route, Routes, useLocation, useParams } from 'react-router'
import { AppearanceProvider } from './components/AppearanceProvider'
import { SessionGuard } from './components/SessionGuard'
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
import { DeliveryPage } from './pages/delivery/DeliveryPage'
import { NoticesPage } from './pages/delivery/NoticesPages'
import { FiltersPage, SearchPage, TrashPage } from './pages/search/SearchPages'
import { ObjectivesPage, PortfoliosPage, RoadmapPage, TimePage, WorkloadPage } from './pages/planning/OrgPlanningPages'
import { DeliverySettingsPage, HomeDashboard, SemaphorePage } from './pages/delivery/OrgDeliveryPages'
import { NoAccessPage, PendingPage } from './pages/PendingPage'
import { GlobalAuditPage, IncidentsPage, ActivityPage as PlatformActivityPage } from './pages/platform/WatchPages'
import { DashboardsPage, ReportDetailPage, ReportsPage } from './pages/reports/ReportsPages'
import { ProjectReportsPage } from './pages/projects/ReportsPage'
import { OrganizationsPage, PendingPlatformTab, PlatformUsersPage } from './pages/platform/PlatformPages'
import { BackupsPage } from './pages/platform/OpsPages'
import { BusinessPage } from './pages/platform/BusinessPage'
import { PlatformMailPage } from './pages/platform/MailPage'
import { PaymentsPage } from './pages/platform/PaymentsPage'
import { IntegrationsConfigPage, RunnersPage } from './pages/platform/RunnersPages'
import { HelpPage } from './help/HelpPage'
import { PlanPage } from './pages/billing/PlanPage'
import { SignupConfirmPage, SignupPage } from './pages/billing/SignupPages'
import { SecurityRoute } from './pages/projects/SecurityPages'
import { ThreatModelPage } from './pages/projects/ThreatModelPage'
import { DocsPage, FilesPage, FormsPage, ImportPage } from './pages/collab/CollabPages'
import { PublicFormPage } from './pages/collab/PublicFormPage'
import { FindingDetailPage } from './pages/projects/FindingsPages'
import { BacklogPage } from './pages/projects/BacklogPage'
import { BoardPage } from './pages/projects/BoardPage'
import { CodeRoute } from './pages/projects/CodePages'
import { CycleRoute, LifecyclePortfolioPage } from './pages/projects/LifecyclePages'
import { IssuePage } from './pages/projects/IssuePage'
import { ListPage, TablePage } from './pages/projects/ListPages'
import { MyWorkPage, TypesPage } from './pages/projects/MyWorkPage'
import { ProjectConfigRoute } from './pages/projects/ProjectConfigPages'
import { EmailTemplatesPage, RemindersPage } from './pages/automation/AutomationPages'
import { ProjectRoute, ProjectShell } from './pages/projects/ProjectRoute'
import { ProjectsPage, SummaryPage, TemplatesPage } from './pages/projects/ProjectsPages'
import { ActivityPage, TeamPage } from './pages/projects/TeamPages'
import { DependenciesPage, GanttPage, ProjectCalendarPage, ProjectWorkloadPage, RisksPage } from './pages/projects/PlanningPages'
import { VersionsPage } from './pages/projects/VersionsPage'
import { EmptyState } from './components/ui'
import { findNav } from './layout/navigation'
import { PersonPage, TeamsPage } from './pages/people/PeoplePages'
import { AuditDetailPage, AuditsPage } from './pages/audits/AuditPages'
import { AssistantConfigPage } from './pages/ai/AssistantConfigPage'
import { VendorsPage } from './pages/ai/VendorsPage'
import { PortalDetailPage, PortalListPage } from './pages/audits/PortalPages'
import { VerifyPage } from './pages/audits/VerifyPage'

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
    tipos: <TypesPage />,
    integraciones: <IntegrationsConfigPage />,
    seguridad: <DeliverySettingsPage />,
    'plantillas-correo': <EmailTemplatesPage />,
    recordatorios: <RemindersPage />,
    'asistente-ia': <AssistantConfigPage />,
  }
  const meta = CONFIG_TABS.find((t) => t.slug === tab)
  if (meta?.perm && !can(meta.perm)) return <NoAccessPage />
  return <>{pages[tab] ?? <PendingConfigTab slug={tab} />}</>
}

function PlatformRoute() {
  const { tab = 'organizaciones' } = useParams()
  const { me } = useSession()
  if (!me?.user.is_platform_admin) return <NoAccessPage />
  if (tab === 'organizaciones') return <OrganizationsPage />
  if (tab === 'usuarios') return <PlatformUsersPage />
  if (tab === 'runners') return <RunnersPage />
  if (tab === 'copias') return <BackupsPage />
  if (tab === 'actividad') return <PlatformActivityPage />
  if (tab === 'incidentes') return <IncidentsPage />
  if (tab === 'auditoria') return <GlobalAuditPage />
  if (tab === 'negocio') return <BusinessPage />
  if (tab === 'cobros') return <PaymentsPage />
  if (tab === 'correo') return <PlatformMailPage />
  return <PendingPlatformTab slug={tab} />
}

/** La primera pestaña de Configuración que la persona puede ver. */
function ConfigHome() {
  const { can } = useSession()
  const first = CONFIG_TABS.find((t) => t.perm && can(t.perm))
  return <Navigate to={`/configuracion/${first?.slug ?? 'general'}`} replace />
}

/** Opción del menú del proyecto que todavía no existe. */
function ProjectPending() {
  const { pathname } = useLocation()
  const item = findNav(pathname)
  return (
    <ProjectShell title={item?.label ?? 'Proyecto'}>
      <EmptyState title="Esta pantalla todavía no existe">
        <p className="muted">{item ? `Llega en el sprint ${item.sprint}.` : 'Revisa la dirección.'} Puedes ver cómo será en el prototipo.</p>
      </EmptyState>
    </ProjectShell>
  )
}

export default function App() {
  return (
    <SessionProvider>
      <AppearanceProvider>
        <SessionGuard />
        <BrowserRouter>
          <Routes>
            <Route path="/ingresar" element={<GuestOnly><LoginPage /></GuestOnly>} />
            <Route path="/recuperar" element={<GuestOnly><RecoverPage /></GuestOnly>} />
            <Route path="/restablecer" element={<ResetPage />} />
            <Route path="/invitacion/:token" element={<InvitationPage />} />
            <Route path="/f/:token" element={<PublicFormPage />} />
            <Route path="/registro" element={<GuestOnly><SignupPage /></GuestOnly>} />
            <Route path="/registro/confirmar" element={<SignupConfirmPage />} />
            <Route path="/verificar/:token" element={<VerifyPage />} />
            <Route path="/cambiar-contrasena" element={<Protected allowIncomplete><ForcedPasswordPage /></Protected>} />
            <Route path="/elegir-organizacion" element={<Protected allowIncomplete><ChooseOrgPage /></Protected>} />
            <Route path="/mi-cuenta/segundo-factor" element={<Protected allowIncomplete><MfaPage /></Protected>} />

            <Route path="/" element={<Protected><HomeDashboard /></Protected>} />
            <Route path="/entregas" element={<Protected><OrgDeliveriesPage /></Protected>} />
            <Route path="/estandar-entrega" element={<Protected><SemaphorePage /></Protected>} />
            <Route path="/calidad" element={<Protected><QualityCenterPage /></Protected>} />
            <Route path="/errores-recurrentes" element={<Protected><DefectsPage /></Protected>} />
            <Route path="/proveedores" element={<Protected><VendorsPage /></Protected>} />
            <Route path="/auditorias" element={<Protected><AuditsPage /></Protected>} />
            <Route path="/auditorias/:id" element={<Protected><AuditDetailPage /></Protected>} />
            <Route path="/auditorias/:id/:tab" element={<Protected><AuditDetailPage /></Protected>} />
            <Route path="/portal" element={<Protected><PortalListPage /></Protected>} />
            <Route path="/portal/:id" element={<Protected><PortalDetailPage /></Protected>} />
            <Route path="/plan-y-pagos" element={<Protected><PlanPage /></Protected>} />
            <Route path="/notificaciones" element={<Protected><NoticesPage /></Protected>} />
            <Route path="/buscar" element={<Protected><SearchPage /></Protected>} />
            <Route path="/filtros" element={<Protected><FiltersPage /></Protected>} />
            <Route path="/papelera" element={<Protected><TrashPage /></Protected>} />
            <Route path="/reportes" element={<Protected><ReportsPage /></Protected>} />
            <Route path="/reportes/:key" element={<Protected><ReportDetailPage /></Protected>} />
            <Route path="/dashboards" element={<Protected><DashboardsPage /></Protected>} />
            <Route path="/hoja-de-ruta" element={<Protected><RoadmapPage /></Protected>} />
            <Route path="/objetivos" element={<Protected><ObjectivesPage /></Protected>} />
            <Route path="/portafolios" element={<Protected><PortfoliosPage /></Protected>} />
            <Route path="/tiempo" element={<Protected><TimePage /></Protected>} />
            <Route path="/carga-de-trabajo" element={<Protected><WorkloadPage /></Protected>} />
            <Route path="/equipos" element={<Protected><TeamsPage /></Protected>} />
            <Route path="/personas/:id" element={<Protected><PersonPage /></Protected>} />
            <Route path="/mi-cuenta" element={<Protected><MyAccountPage /></Protected>} />
            <Route path="/configuracion" element={<Protected><ConfigHome /></Protected>} />
            <Route path="/configuracion/:tab" element={<Protected><ConfigRoute /></Protected>} />
            <Route path="/plataforma" element={<Protected><Navigate to="/plataforma/organizaciones" replace /></Protected>} />
            <Route path="/plataforma/:tab" element={<Protected><PlatformRoute /></Protected>} />
            <Route path="/componentes" element={<Protected><ComponentsPage /></Protected>} />
            <Route path="/ayuda" element={<Protected><HelpPage /></Protected>} />
            <Route path="/ayuda/:slug" element={<Protected><HelpPage /></Protected>} />
            <Route path="/mi-trabajo" element={<Protected><MyWorkPage /></Protected>} />
            <Route path="/proyectos" element={<Protected><ProjectsPage /></Protected>} />
            <Route path="/proyectos/plantillas" element={<Protected><TemplatesPage /></Protected>} />
            <Route path="/ciclo-de-vida" element={<Protected><LifecyclePortfolioPage /></Protected>} />
            <Route path="/proyectos/:key" element={<Protected><ProjectRoute /></Protected>}>
              <Route index element={<Navigate to="resumen" replace />} />
              <Route path="resumen" element={<SummaryPage />} />
              <Route path="backlog" element={<BacklogPage />} />
              <Route path="tablero" element={<BoardPage />} />
              <Route path="lista" element={<ListPage />} />
              <Route path="tabla" element={<TablePage />} />
              <Route path="incidencias/:number" element={<IssuePage />} />
              <Route path="equipo" element={<TeamPage />} />
              <Route path="actividad" element={<ActivityPage />} />
              <Route path="versiones" element={<VersionsPage />} />
              <Route path="gantt" element={<GanttPage />} />
              <Route path="calendario" element={<ProjectCalendarPage />} />
              <Route path="dependencias" element={<DependenciesPage />} />
              <Route path="carga" element={<ProjectWorkloadPage />} />
              <Route path="riesgos" element={<RisksPage />} />
              <Route path="informes" element={<ProjectReportsPage />} />
              <Route path="archivos" element={<FilesPage />} />
              <Route path="documentacion" element={<DocsPage />} />
              <Route path="documentacion/:id" element={<DocsPage />} />
              <Route path="formularios" element={<FormsPage />} />
              <Route path="importar" element={<ImportPage />} />
              <Route path="seguridad" element={<SecurityRoute />} />
              <Route path="seguridad/:tab" element={<SecurityRoute />} />
              <Route path="entrega" element={<DeliveryPage />} />
              <Route path="entregas" element={<ProjectDeliveriesPage />} />
              <Route path="entregas/:id" element={<DeliveryRecordPage />} />
              <Route path="pruebas" element={<TestingPage />} />
              <Route path="riesgo-ia" element={<Navigate to="../seguridad/riesgo-ia" replace />} />
              <Route path="modelo-amenazas" element={<ThreatModelPage />} />
              <Route path="amenazas" element={<Navigate to="../modelo-amenazas" replace />} />
              <Route path="seguridad/hallazgos/:id" element={<FindingDetailPage />} />
              <Route path="codigo" element={<CodeRoute />} />
              <Route path="codigo/:tab" element={<CodeRoute />} />
              <Route path="ciclo" element={<CycleRoute />} />
              <Route path="ciclo/:tab" element={<CycleRoute />} />
              <Route path="configuracion" element={<Navigate to="general" replace />} />
              <Route path="configuracion/:tab" element={<ProjectConfigRoute />} />
              <Route path="*" element={<ProjectPending />} />
            </Route>
            <Route path="*" element={<Protected><PendingPage /></Protected>} />
          </Routes>
        </BrowserRouter>
      </AppearanceProvider>
    </SessionProvider>
  )
}
