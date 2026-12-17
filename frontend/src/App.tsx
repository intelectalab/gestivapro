import { Suspense, type ReactNode } from 'react'
import { BrowserRouter, Navigate, Route, Routes, useLocation, useParams } from 'react-router'
import { AppearanceProvider } from './components/AppearanceProvider'
import { SessionGuard } from './components/SessionGuard'
import { SessionProvider } from './components/SessionProvider'
import { useSession } from './lib/session'
import { useAppearance } from './lib/useAppearance'
import { MfaPage, MyAccountPage } from './pages/account/AccountPages'
import { ChooseOrgPage, ForcedPasswordPage } from './pages/auth/AccountSetupPages'
import { InvitationPage } from './pages/auth/InvitationPage'
import { LoginPage } from './pages/auth/LoginPage'
import { RecoverPage, ResetPage } from './pages/auth/RecoveryPages'
import { PendingConfigTab } from './pages/config/ConfigLayout'
import { CONFIG_TABS } from './pages/config/configTabs'
import { FiltersPage, SearchPage, TrashPage } from './pages/search/SearchPages'
import { NoAccessPage, PendingPage } from './pages/PendingPage'
import { HelpPage } from './help/HelpPage'
import { QueriesPage, QueryPage } from './help/QueriesPages'
import { BacklogPage } from './pages/projects/BacklogPage'
import { BoardPage } from './pages/projects/BoardPage'
import { IssuePage } from './pages/projects/IssuePage'
import { ListPage, TablePage } from './pages/projects/ListPages'
import { MyWorkPage, TypesPage } from './pages/projects/MyWorkPage'
import { ProjectRoute, ProjectShell } from './pages/projects/ProjectRoute'
import { ProjectsPage, SummaryPage, TemplatesPage } from './pages/projects/ProjectsPages'
import { ActivityPage, TeamPage } from './pages/projects/TeamPages'
import { VersionsPage } from './pages/projects/VersionsPage'
import { EmptyState } from './components/ui'
import { findNav } from './layout/navigation'
import { lazyPage } from './lib/lazyPage'
import { PageErrorBoundary } from './components/PageErrorBoundary'

// S36 · D-36-5: secciones que se cargan recién al abrirlas (cada una en su propio archivo).
const VerificationPage = lazyPage(() => import('./pages/delivery/VerificationPage'), (m) => m.VerificationPage)
const SecurityRoute = lazyPage(() => import('./pages/projects/SecurityPages'), (m) => m.SecurityRoute)
const CodeRoute = lazyPage(() => import('./pages/projects/CodePages'), (m) => m.CodeRoute)
const CycleRoute = lazyPage(() => import('./pages/projects/LifecyclePages'), (m) => m.CycleRoute)
const LifecyclePortfolioPage = lazyPage(() => import('./pages/projects/LifecyclePages'), (m) => m.LifecyclePortfolioPage)
const ProjectConfigRoute = lazyPage(() => import('./pages/projects/ProjectConfigPages'), (m) => m.ProjectConfigRoute)
const EmailTemplatesPage = lazyPage(() => import('./pages/automation/AutomationPages'), (m) => m.EmailTemplatesPage)
const RemindersPage = lazyPage(() => import('./pages/automation/AutomationPages'), (m) => m.RemindersPage)
const AuditLogPage = lazyPage(() => import('./pages/config/PeoplePages'), (m) => m.AuditLogPage)
const RolesPage = lazyPage(() => import('./pages/config/PeoplePages'), (m) => m.RolesPage)
const UsersPage = lazyPage(() => import('./pages/config/PeoplePages'), (m) => m.UsersPage)
const AccessPage = lazyPage(() => import('./pages/config/SettingsPages'), (m) => m.AccessPage)
const AppearancePage = lazyPage(() => import('./pages/config/SettingsPages'), (m) => m.AppearancePage)
const GeneralPage = lazyPage(() => import('./pages/config/SettingsPages'), (m) => m.GeneralPage)
const MailPage = lazyPage(() => import('./pages/config/SettingsPages'), (m) => m.MailPage)
const PersonPage = lazyPage(() => import('./pages/people/PeoplePages'), (m) => m.PersonPage)
const TeamsPage = lazyPage(() => import('./pages/people/PeoplePages'), (m) => m.TeamsPage)
const FindingDetailPage = lazyPage(() => import('./pages/projects/FindingsPages'), (m) => m.FindingDetailPage)
const DeliverySettingsPage = lazyPage(() => import('./pages/delivery/OrgDeliveryPages'), (m) => m.DeliverySettingsPage)
const HomeDashboard = lazyPage(() => import('./pages/delivery/OrgDeliveryPages'), (m) => m.HomeDashboard)
const SemaphorePage = lazyPage(() => import('./pages/delivery/OrgDeliveryPages'), (m) => m.SemaphorePage)
const DeliveryPage = lazyPage(() => import('./pages/delivery/DeliveryPage'), (m) => m.DeliveryPage)
const NoticesPage = lazyPage(() => import('./pages/delivery/NoticesPages'), (m) => m.NoticesPage)
const DefectsPage = lazyPage(() => import('./pages/delivery/DefectsPage'), (m) => m.DefectsPage)
const QualityCenterPage = lazyPage(() => import('./pages/delivery/QualityCenterPage'), (m) => m.QualityCenterPage)
const TestingPage = lazyPage(() => import('./pages/delivery/TestingPages'), (m) => m.TestingPage)
const DeliveryRecordPage = lazyPage(() => import('./pages/delivery/DeliveryRecordPages'), (m) => m.DeliveryRecordPage)
const OrgDeliveriesPage = lazyPage(() => import('./pages/delivery/DeliveryRecordPages'), (m) => m.OrgDeliveriesPage)
const PortfolioBoardPage = lazyPage(() => import('./pages/delivery/PortfolioBoardPage'), (m) => m.PortfolioBoardPage)
const OperationPage = lazyPage(() => import('./pages/platform/OperationPage'), (m) => m.OperationPage)
const EvalProfilesPage = lazyPage(() => import('./pages/ai/EvalProfilesPage'), (m) => m.EvalProfilesPage)
const ProjectDeliveriesPage = lazyPage(() => import('./pages/delivery/DeliveryRecordPages'), (m) => m.ProjectDeliveriesPage)
const ObjectivesPage = lazyPage(() => import('./pages/planning/OrgPlanningPages'), (m) => m.ObjectivesPage)
const PortfoliosPage = lazyPage(() => import('./pages/planning/OrgPlanningPages'), (m) => m.PortfoliosPage)
const RoadmapPage = lazyPage(() => import('./pages/planning/OrgPlanningPages'), (m) => m.RoadmapPage)
const TimePage = lazyPage(() => import('./pages/planning/OrgPlanningPages'), (m) => m.TimePage)
const WorkloadPage = lazyPage(() => import('./pages/planning/OrgPlanningPages'), (m) => m.WorkloadPage)
const GlobalAuditPage = lazyPage(() => import('./pages/platform/WatchPages'), (m) => m.GlobalAuditPage)
const IncidentsPage = lazyPage(() => import('./pages/platform/WatchPages'), (m) => m.IncidentsPage)
const PlatformActivityPage = lazyPage(() => import('./pages/platform/WatchPages'), (m) => m.ActivityPage)
const DashboardsPage = lazyPage(() => import('./pages/reports/ReportsPages'), (m) => m.DashboardsPage)
const ReportDetailPage = lazyPage(() => import('./pages/reports/ReportsPages'), (m) => m.ReportDetailPage)
const ReportsPage = lazyPage(() => import('./pages/reports/ReportsPages'), (m) => m.ReportsPage)
const ProjectReportsPage = lazyPage(() => import('./pages/projects/ReportsPage'), (m) => m.ProjectReportsPage)
const OrganizationsPage = lazyPage(() => import('./pages/platform/PlatformPages'), (m) => m.OrganizationsPage)
const PendingPlatformTab = lazyPage(() => import('./pages/platform/PlatformPages'), (m) => m.PendingPlatformTab)
const PlatformUsersPage = lazyPage(() => import('./pages/platform/PlatformPages'), (m) => m.PlatformUsersPage)
const BackupsPage = lazyPage(() => import('./pages/platform/OpsPages'), (m) => m.BackupsPage)
const BusinessPage = lazyPage(() => import('./pages/platform/BusinessPage'), (m) => m.BusinessPage)
const PlatformMailPage = lazyPage(() => import('./pages/platform/MailPage'), (m) => m.PlatformMailPage)
const PlatformGeneralPage = lazyPage(() => import('./pages/platform/GeneralPage'), (m) => m.PlatformGeneralPage)
const PaymentsPage = lazyPage(() => import('./pages/platform/PaymentsPage'), (m) => m.PaymentsPage)
const IntegrationsConfigPage = lazyPage(() => import('./pages/platform/RunnersPages'), (m) => m.IntegrationsConfigPage)
const RunnersPage = lazyPage(() => import('./pages/platform/RunnersPages'), (m) => m.RunnersPage)
const PlanPage = lazyPage(() => import('./pages/billing/PlanPage'), (m) => m.PlanPage)
const SignupConfirmPage = lazyPage(() => import('./pages/billing/SignupPages'), (m) => m.SignupConfirmPage)
const SignupPage = lazyPage(() => import('./pages/billing/SignupPages'), (m) => m.SignupPage)
const ThreatModelPage = lazyPage(() => import('./pages/projects/ThreatModelPage'), (m) => m.ThreatModelPage)
const DocsPage = lazyPage(() => import('./pages/collab/CollabPages'), (m) => m.DocsPage)
const FilesPage = lazyPage(() => import('./pages/collab/CollabPages'), (m) => m.FilesPage)
const FormsPage = lazyPage(() => import('./pages/collab/CollabPages'), (m) => m.FormsPage)
const ImportPage = lazyPage(() => import('./pages/collab/CollabPages'), (m) => m.ImportPage)
const KitImportPage = lazyPage(() => import('./pages/projects/KitImportPage'), (m) => m.KitImportPage)
const PublicFormPage = lazyPage(() => import('./pages/collab/PublicFormPage'), (m) => m.PublicFormPage)
const DependenciesPage = lazyPage(() => import('./pages/projects/PlanningPages'), (m) => m.DependenciesPage)
const GanttPage = lazyPage(() => import('./pages/projects/PlanningPages'), (m) => m.GanttPage)
const ProjectCalendarPage = lazyPage(() => import('./pages/projects/PlanningPages'), (m) => m.ProjectCalendarPage)
const ProjectWorkloadPage = lazyPage(() => import('./pages/projects/PlanningPages'), (m) => m.ProjectWorkloadPage)
const RisksPage = lazyPage(() => import('./pages/projects/PlanningPages'), (m) => m.RisksPage)
const AuditDetailPage = lazyPage(() => import('./pages/audits/AuditPages'), (m) => m.AuditDetailPage)
const AuditsPage = lazyPage(() => import('./pages/audits/AuditPages'), (m) => m.AuditsPage)
const AssistantConfigPage = lazyPage(() => import('./pages/ai/AssistantConfigPage'), (m) => m.AssistantConfigPage)
const VendorsPage = lazyPage(() => import('./pages/ai/VendorsPage'), (m) => m.VendorsPage)
const PortalDetailPage = lazyPage(() => import('./pages/audits/PortalPages'), (m) => m.PortalDetailPage)
const PortalListPage = lazyPage(() => import('./pages/audits/PortalPages'), (m) => m.PortalListPage)
const VerifyPage = lazyPage(() => import('./pages/audits/VerifyPage'), (m) => m.VerifyPage)
const ComponentsPage = lazyPage(() => import('./pages/ComponentsPage'), (m) => m.ComponentsPage)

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
  const internal = useAppearance().platform_mode === 'interna'
  if (!me?.user.is_platform_admin) return <NoAccessPage />
  if (tab === 'general') return <PlatformGeneralPage />
  // S46 (OPI-01): en uso interno lo comercial no existe.
  if (internal && (tab === 'negocio' || tab === 'cobros')) return <Navigate to="/plataforma/general" replace />
  if (tab === 'organizaciones') return <OrganizationsPage />
  if (tab === 'usuarios') return <PlatformUsersPage />
  if (tab === 'runners') return <RunnersPage />
  if (tab === 'operacion') return <OperationPage />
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
          <PageErrorBoundary>
          <Suspense fallback={<Splash />}>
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
            <Route path="/cartera" element={<Protected><PortfolioBoardPage /></Protected>} />
            <Route path="/perfiles-ia" element={<Protected><EvalProfilesPage /></Protected>} />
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
            <Route path="/consultas" element={<Protected><QueriesPage /></Protected>} />
            <Route path="/consultas/:id" element={<Protected><QueryPage /></Protected>} />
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
              <Route path="importar-kit" element={<KitImportPage />} />
              <Route path="seguridad" element={<SecurityRoute />} />
              <Route path="seguridad/:tab" element={<SecurityRoute />} />
              <Route path="entrega" element={<DeliveryPage />} />
              <Route path="entregas" element={<ProjectDeliveriesPage />} />
              <Route path="entregas/:id" element={<DeliveryRecordPage />} />
              <Route path="pruebas" element={<TestingPage />} />
              <Route path="riesgo-ia" element={<Navigate to="../seguridad/riesgo-ia" replace />} />
              <Route path="modelo-amenazas" element={<ThreatModelPage />} />
              <Route path="verificacion-ia" element={<VerificationPage />} />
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
          </Suspense>
          </PageErrorBoundary>
        </BrowserRouter>
      </AppearanceProvider>
    </SessionProvider>
  )
}
