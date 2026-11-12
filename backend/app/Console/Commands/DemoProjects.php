<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\Projects\DocController;
use App\Models\Activity;
use App\Models\AutomationRule;
use App\Models\CiRun;
use App\Models\CiToken;
use App\Models\DeliveryCheck;
use App\Models\DocPage;
use App\Models\DocPageVersion;
use App\Models\Environment;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\Form;
use App\Models\Issue;
use App\Models\IssueCodeLink;
use App\Models\IssueComment;
use App\Models\IssueType;
use App\Models\KeyResult;
use App\Models\LifecyclePhase;
use App\Models\Membership;
use App\Models\Objective;
use App\Models\Organization;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\RepoCommit;
use App\Models\RepoPullRequest;
use App\Models\RepoRelease;
use App\Models\Repository;
use App\Models\Risk;
use App\Models\Role;
use App\Models\SavedFilter;
use App\Models\ScanJob;
use App\Models\ScanProfile;
use App\Models\SecAsset;
use App\Models\Sprint;
use App\Models\Team;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Version;
use App\Models\VulnIntel;
use App\Models\Webhook;
use App\Models\WorkflowState;
use App\Support\Collab\Forms;
use App\Support\Delivery\DeploymentRegistry;
use App\Support\Delivery\Findings;
use App\Support\Delivery\Standard;
use App\Support\Files\FileStore;
use App\Support\Notify\IssueEvents;
use App\Support\Notify\Notifier;
use App\Support\Ops\Incidents;
use App\Support\Planning\Dependencies;
use App\Support\Projects\IssueService;
use App\Support\Projects\ProjectFactory;
use App\Support\Sbom\OsvWatch;
use App\Support\Security\ScanIngest;
use App\Support\Security\Scanning;
use App\Support\Tenancy\OrgContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Proyectos de demostración con los mismos nombres e incidencias del prototipo (solo local).
 * Si un proyecto ya existe, no se toca.
 */
class DemoProjects
{
    /** clave => [nombre, plantilla, cliente, ciclo de vida, fases ya aprobadas] (como «Ciclo de vida» del prototipo) */
    private const PROJECTS = [
        'PCL' => ['Portal de Pagos PCL', 'scrum', 'PCL', 'agil', 3],
        'CIT' => ['Citas - Saas', 'scrum', null, 'agil', 2],
        'CRM' => ['CRM - Saas', 'kanban', null, 'agil', 0],
        'ERP' => ['ERP SAAS - gestión de control', 'scrum', null, 'hibrido', 1],
        'NE' => ['Gestión y Seguimiento de Capacitación - NATIONAL EDUCA', 'scrum', 'NATIONAL EDUCA', 'agil', 0],
        'TEC' => ['Plataforma de Gestión de Capacitaciones de TECSUR', 'cascada', 'TECSUR', 'cascada', 1],
    ];

    /** Commits de la rama principal de PCL: [sha corto, mensaje, autor, login, hace días, hora] */
    private const COMMITS = [
        ['a1f9c2e', 'PCL-87 usa consulta preparada', 'Luis P.', 'luis-p', 0, '10:02'],
        ['77be031', 'PCL-85 límite de intentos de login', 'Marco R.', 'marco-r', 1, '17:20'],
        ['4d2e8b1', 'PCL-85 mensaje claro al bloquear la cuenta', 'Marco R.', 'marco-r', 2, '11:45'],
        ['9c41f07', 'PCL-80 validación de formularios en servidor', 'Luis P.', 'luis-p', 4, '16:10'],
        ['5c0d9aa', 'Actualiza dependencias', 'Ana G.', 'ana-g', 7, '09:30'],
        ['e83b2c4', 'Refactor de pagos', 'Juan S.', 'juan-s', 6, '18:05'],
        ['b7a0d93', 'Prepara la versión 2.3.1', 'Luis P.', 'luis-p', 7, '08:15'],
        ['3f6c1ae', 'Prepara la versión 2.3.0', 'Luis P.', 'luis-p', 21, '10:00'],
    ];

    /** Incidencias de PCL, como en el prototipo: [número, tipo, título, prioridad, puntos, estado, responsable, en sprint, etiqueta] */
    private const PCL = [
        [80, 'tarea', 'Validación de formularios en servidor', 'media', 3, 'Hecho', 'luis', true, 'seguridad'],
        [84, 'historia', 'Historial de pagos del cliente', 'media', 8, 'Por hacer', 'rocio', true, null],
        [85, 'tarea', 'Límite de intentos de login', 'media', 3, 'Revisión de código', 'luis', true, 'seguridad'],
        [87, 'bug', 'Parametrizar búsqueda de pagos', 'critica', 5, 'En progreso', 'luis', true, 'seguridad'],
        [88, 'tarea', 'Actualizar lodash a 4.17.21', 'alta', 2, 'En progreso', 'luis', true, 'seguridad'],
        [91, 'tarea', 'Cabecera CSP en el portal', 'media', 2, 'Por hacer', null, true, 'seguridad'],
        [92, 'bug', 'Token CSRF en login', 'alta', 3, 'Por hacer', null, true, 'seguridad'],
        [93, 'historia', 'Exportar pagos a Excel', 'media', 3, 'Por hacer', null, false, null],
        [94, 'historia', 'Notificación de pago por correo', 'media', 5, 'Por hacer', null, false, null],
    ];

    public function __construct(private readonly ProjectFactory $factory, private readonly IssueService $issues, private readonly OrgContext $context) {}

    public function create(Organization $org): int
    {
        return $this->context->runForOrg($org->id, function (): int {
            $carla = User::where('email', 'carla@gsc.test')->firstOrFail();
            $people = User::whereIn('email', ['luis@gsc.test', 'rocio@gsc.test', 'carla@gsc.test'])->get()->keyBy(fn ($u) => strtok($u->email, '@'));
            $roles = Role::where('scope', 'project')->pluck('id', 'key');
            $created = 0;

            foreach (self::PROJECTS as $key => [$name, $template, $client, $lifecycle, $approved]) {
                if (Project::withTrashed()->where('key', $key)->exists()) {
                    continue;
                }
                $created++;
                $project = $this->factory->create(['key' => $key, 'name' => $name, 'lifecycle' => $lifecycle, 'visibility' => 'privado', 'category' => $client ? 'cliente' : 'sin_cliente', 'client_name' => $client], config("projects.templates.$template"), $carla);
                ProjectMember::create(['project_id' => $project->id, 'user_id' => $people['luis']->id, 'role_id' => $roles['dev'], 'added_by' => $carla->id]);
                ProjectMember::create(['project_id' => $project->id, 'user_id' => $people['rocio']->id, 'role_id' => $roles['qa'], 'added_by' => $carla->id]);

                $this->approvePhases($project, $approved, $carla, $people['rocio']);
                if ($key === 'PCL') {
                    $this->fillPcl($project, $carla, $people);
                    $this->fillPclDelivery($project, $carla, $people);
                    $this->fillPclSecurity($project, $carla, $people);
                    $this->fillPclFindings($project, $carla, $people);
                } else {
                    foreach (['Configurar el ambiente de pruebas', 'Revisar requisitos con el cliente', 'Primera versión del módulo principal'] as $i => $title) {
                        $this->issues->create($project, ['type_id' => IssueType::where('key', $i === 2 ? 'historia' : 'tarea')->value('id'), 'title' => $title, 'priority' => 'media', 'points' => [2, 3, 8][$i]], $carla, false);
                    }
                }
            }

            if ($created > 0) {
                $this->fillOtherDeliveries($carla);
                $this->fillPlanning($carla, $people);
                $this->fillCollaboration($carla, $people);
                $this->fillAutomation($carla, $people);
                $this->fillPlatformDemo();
            }

            return $created;
        });
    }

    /**
     * S5: hallazgos de PCL atendidos de distintas formas (como el prototipo) y evidencias de la entrega 2.4.
     * La 2.4 queda en rojo: hay hallazgos críticos abiertos y puntos sin evidencia.
     */
    private function fillPclFindings(Project $project, User $carla, $people): void
    {
        $findings = app(Findings::class);
        $issues = Issue::where('project_id', $project->id)->get()->keyBy('number');
        $byRule = Finding::where('project_id', $project->id)->orderBy('id')->get();
        $pick = fn (string $rule) => $byRule->first(fn (Finding $f) => $f->rule_id === $rule && $f->isOpen());
        $seen = function (?Finding $f, int $daysAgo): void {
            if ($f) {
                $f->forceFill(['first_seen_at' => now()->subDays($daysAgo)])->save();
                $f->forceFill(['due_on' => Findings::dueOn($f->org_id, $f->priority, $f->first_seen_at)])->save();
                FindingEvent::where('finding_id', $f->id)->update(['created_at' => $f->first_seen_at]);
            }
        };

        if ($sql = $pick('php.lang.security.injection.tainted-sql-string')) {
            $seen($sql, 5);
            $findings->assign($sql, $people['luis'], $carla);
            $sql->forceFill(['issue_id' => $issues[87]->id])->save();
            Findings::log($sql, $carla, 'Vinculó la incidencia PCL-87');
        }
        if ($stripe = $pick('stripe-secret-token')) {
            $seen($stripe, 9);
            $findings->assign($stripe, $people['luis'], $carla);
        }
        if ($lodash = $pick('CVE-2021-23337')) {
            $seen($lodash, 12);
            $findings->assign($lodash, $people['luis'], $carla);
            $lodash->forceFill(['issue_id' => $issues[88]->id])->save();
        }
        if ($csp = $pick('10038')) {
            $csp->forceFill(['issue_id' => $issues[91]->id])->save();
        }
        if ($md5 = $pick('php.lang.security.weak-crypto.md5')) {
            $findings->assign($md5, $people['luis'], $carla);
            $findings->setStatus($md5, 'corregido', $people['luis']);
        }
        if ($aws = $pick('aws-access-token')) {
            $findings->decide($aws, 'falso_positivo', 'Es la clave de ejemplo de la documentación de AWS (AKIA…EXAMPLE) que usan las pruebas, no una clave real.', null, $carla);
        }
        $csp2 = $byRule->filter(fn (Finding $f) => $f->rule_id === '10038' && $f->isOpen())->skip(1)->first();
        if ($csp2) {
            $findings->decide($csp2, 'riesgo_aceptado', 'Solo accesible en red interna hasta la versión 2.5, cuando se publica con la CSP nueva.', today()->addDays(60)->toDateString(), $carla);
        }

        // Evidencias de la versión 2.4 (las demás quedan pendientes).
        $version = Version::where('project_id', $project->id)->where('name', '2.4')->first();
        foreach ([
            ['S7', 'Pruebas de acceso con dos usuarios: ninguno ve pagos del otro (ver prueba IdorTest).', 'https://github.com/pcl/portal-pagos/actions/runs/9014', 'rocio'],
            ['S8', 'Bloqueo de 15 minutos tras 5 intentos, probado en QA (PCL-85).', 'https://github.com/pcl/portal-pagos/pull/209', 'rocio'],
            ['S9', 'Contraseñas con bcrypt (Hash::make); sin usuarios por defecto en la base de producción.', 'https://github.com/pcl/portal-pagos/blob/main/app/Models/User.php', 'luis'],
            ['S10', 'Comprobantes: solo PDF/JPG de 5 MB, guardados en storage/app fuera de public.', 'https://github.com/pcl/portal-pagos/pull/198', 'luis'],
            ['F2', 'Prueba con k6: 200 usuarios simultáneos, tiempo medio 380 ms.', 'https://github.com/pcl/portal-pagos/wiki/Carga-2.4', 'rocio'],
            ['F5', 'Form Requests en todos los formularios de pago y registro.', 'https://github.com/pcl/portal-pagos/pull/196', 'luis'],
        ] as [$code, $evidence, $link, $who]) {
            DeliveryCheck::create(['project_id' => $project->id, 'version_id' => $version->id, 'code' => $code, 'result' => 'cumple', 'evidence' => $evidence, 'link' => $link, 'checked_by' => $people[$who]->id, 'checked_at' => now()->subDays(2)]);
        }
    }

    /**
     * S6: fechas y estimaciones de PCL (como el Gantt del prototipo), dependencias, horas de la semana,
     * capacidad, objetivos del trimestre, portafolios y riesgos de PCL.
     */
    private function fillPlanning(User $carla, $people): void
    {
        $pcl = Project::where('key', 'PCL')->first();
        $issues = Issue::where('project_id', $pcl->id)->get()->keyBy('number');
        $monday = today()->startOfWeek();
        foreach ([
            80 => [-12, -5, 6], 84 => [1, 8, 16], 85 => [-6, 0, 8], 87 => [-3, 2, 10], 88 => [-2, 3, 4],
            91 => [2, 4, 4], 92 => [3, 6, 8], 94 => [7, 12, 10],
        ] as $number => [$start, $due, $hours]) {
            $issues[$number]?->forceFill(['start_on' => $monday->copy()->addDays($start), 'due_on' => $monday->copy()->addDays($due), 'estimate_hours' => $hours])->saveQuietly();
        }
        $deps = app(Dependencies::class);
        foreach ([[92, 94], [85, 92], [87, 84]] as [$a, $b]) {
            if (isset($issues[$a], $issues[$b])) {
                $deps->add($pcl, $issues[$a]->setRelation('project', $pcl), $issues[$b]->setRelation('project', $pcl), $carla);
            }
        }

        // Horas de la semana (lunes a hoy) de Luis y Rocío.
        foreach ([['luis', 87, 0, 3.5, 'Consulta preparada'], ['luis', 88, 0, 2, 'Actualizar lodash'], ['luis', 87, 1, 4, 'Pruebas de la consulta'], ['rocio', 85, 1, 3, 'Probar el bloqueo de cuenta'], ['luis', 92, 2, 2.5, 'Token CSRF en login']] as [$who, $number, $day, $hours, $note]) {
            $date = $monday->copy()->addDays($day);
            if ($date->gt(today())) {
                continue;
            }
            TimeEntry::create(['project_id' => $pcl->id, 'issue_id' => $issues[$number]->id, 'user_id' => $people[$who]->id, 'worked_on' => $date, 'minutes' => (int) ($hours * 60), 'note' => $note, 'source' => 'manual']);
        }
        Membership::where('user_id', $people['rocio']->id)->update(['capacity_hours' => 30]);
        ProjectMember::where('project_id', $pcl->id)->update(['capacity_points' => 13]);

        $period = today()->year.'-T'.today()->quarter;
        $objectives = [
            ['Entregar sin observaciones de seguridad', [['Versiones con el Estándar mínimo en verde', 'auto', 'deliveries_green', 100], ['Hallazgos críticos corregidos dentro del plazo', 'auto', 'critical_in_sla', 100]], Project::pluck('id')->all()],
            ['Lanzar GestivaPro a clientes', [['Piloto con 3 clientes', 'manual', null, 3, 1, 'clientes'], ['Primer informe con QR emitido', 'manual', null, 1, 0, 'informes']], [$pcl->id]],
        ];
        foreach ($objectives as [$title, $krs, $projectIds]) {
            $o = Objective::create(['title' => $title, 'period' => $period, 'owner_id' => $carla->id, 'created_by' => $carla->id]);
            foreach ($krs as $i => $kr) {
                KeyResult::create(['objective_id' => $o->id, 'title' => $kr[0], 'kind' => $kr[1], 'metric' => $kr[2], 'target' => $kr[3], 'current' => $kr[4] ?? 0, 'unit' => $kr[5] ?? '%', 'position' => $i]);
            }
            foreach ($projectIds as $pid) {
                DB::table('objective_projects')->insert(['org_id' => $o->org_id, 'objective_id' => $o->id, 'project_id' => $pid]);
            }
        }
        foreach ([['SaaS propios', 'Productos propios de GSC', ['CIT', 'CRM', 'ERP']], ['Clientes de capacitación', 'Proyectos para clientes de capacitación', ['NE', 'TEC']], ['Seguridad y auditoría', 'Proyectos con auditoría o pagos', ['PCL']]] as [$name, $desc, $keys]) {
            $pf = Portfolio::create(['name' => $name, 'description' => $desc, 'created_by' => $carla->id]);
            foreach (Project::whereIn('key', $keys)->pluck('id') as $pid) {
                DB::table('portfolio_projects')->insert(['org_id' => $pf->org_id, 'portfolio_id' => $pf->id, 'project_id' => $pid]);
            }
        }

        foreach ([
            ['Proveedor de pagos cambia su API', 4, 5, 'mitigando', 'Adaptador propio para el proveedor y pruebas de contrato semanales.', 'carla'],
            ['Falta de QA en el sprint 3', 3, 3, 'abierto', 'Pedir apoyo de QA de otro proyecto las dos últimas semanas.', 'rocio'],
        ] as [$title, $prob, $impact, $status, $mitigation, $who]) {
            Risk::create(['project_id' => $pcl->id, 'title' => $title, 'probability' => $prob, 'impact' => $impact, 'status' => $status, 'mitigation' => $mitigation, 'owner_id' => $people[$who]->id, 'created_by' => $carla->id]);
        }
    }

    /**
     * S7a: archivos de PCL (pasan por el antivirus si está encendido), páginas de documentación desde las
     * plantillas, dos formularios como el prototipo, equipos y el usuario de GitHub de Luis.
     */
    private function fillCollaboration(User $carla, $people): void
    {
        $pcl = Project::where('key', 'PCL')->first();
        $store = app(FileStore::class);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $issues = Issue::where('project_id', $pcl->id)->pluck('id', 'number');
        foreach ([
            ['pagos-flujo.pdf', '%PDF-1.4
% Flujo de pagos (demostración)
%%EOF
', 'diseno', $issues[84] ?? null],
            ['captura-idor.png', $png, 'evidencia', null],
            ['acta-sprint-2.txt', 'Acta del sprint 2

Acuerdos:
- Priorizar PCL-87 y PCL-92
', 'actas', null],
            ['carta-autorizacion-pentest.pdf', '%PDF-1.4
% Carta de autorización (demostración)
%%EOF
', 'auditoria', null],
        ] as [$name, $content, $category, $issueId]) {
            try {
                $store->store($pcl, UploadedFile::fake()->createWithContent($name, $content), ['category' => $category, 'issue_id' => $issueId], $carla);
            } catch (\RuntimeException) {
                // Sin espacio o tipo no aceptado: la demostración sigue sin ese archivo.
            }
        }
        foreach (['arquitectura', 'despliegue', 'pruebas'] as $template) {
            [$title, $body] = DocController::TEMPLATES[$template];
            $page = DocPage::create(['project_id' => $pcl->id, 'title' => $title, 'body' => $body, 'template' => $template, 'version' => 1, 'updated_by' => $carla->id]);
            DocPageVersion::create(['page_id' => $page->id, 'version' => 1, 'title' => $title, 'body' => $body, 'user_id' => $carla->id]);
        }
        $types = IssueType::pluck('id', 'key');
        Form::create(['project_id' => $pcl->id, 'name' => 'Reporte de errores del portal', 'intro' => 'Cuéntanos qué pasó y te avisamos cuando esté resuelto.', 'access' => 'publico', 'type_id' => $types['bug'], 'token' => Forms::newToken(), 'created_by' => $carla->id, 'fields' => [
            ['key' => 'que_paso', 'label' => 'Qué pasó', 'type' => 'texto_largo', 'required' => true, 'options' => null],
            ['key' => 'pantalla', 'label' => 'Pantalla', 'type' => 'lista', 'required' => true, 'options' => ['Pagos', 'Ingreso', 'Historial']],
            ['key' => 'captura', 'label' => 'Captura', 'type' => 'archivo', 'required' => false, 'options' => null],
            ['key' => 'correo_de_contacto', 'label' => 'Correo de contacto', 'type' => 'correo', 'required' => true, 'options' => null],
        ]]);
        Form::create(['project_id' => $pcl->id, 'name' => 'Solicitud de cambio del cliente', 'access' => 'interno', 'type_id' => $types['tarea'], 'token' => Forms::newToken(), 'created_by' => $carla->id, 'fields' => [
            ['key' => 'pedido', 'label' => 'Qué se necesita', 'type' => 'texto_largo', 'required' => true, 'options' => null],
            ['key' => 'para_cuando', 'label' => 'Para cuándo', 'type' => 'fecha', 'required' => false, 'options' => null],
        ]]);
        foreach ([['Desarrollo SaaS', 'Productos propios', ['luis', 'carla']], ['Revisión y QA', 'Área de revisión y pruebas', ['rocio']]] as [$name, $desc, $who]) {
            $team = Team::create(['name' => $name, 'description' => $desc, 'created_by' => $carla->id]);
            foreach ($who as $w) {
                DB::table('team_members')->insert(['org_id' => $team->org_id, 'team_id' => $team->id, 'user_id' => $people[$w]->id]);
            }
        }
        Membership::where('user_id', $people['luis']->id)->update(['github_login' => 'luis-p']);
    }

    /**
     * S7b: reglas de automatización como el prototipo, una mención, seguidores, un filtro guardado
     * compartido y una incidencia en la papelera.
     */
    private function fillAutomation(User $carla, $people): void
    {
        $pcl = Project::where('key', 'PCL')->first();
        $types = IssueType::pluck('id', 'key');
        AutomationRule::create(['project_id' => $pcl->id, 'name' => 'Asignar bugs críticos', 'trigger' => 'issue_created', 'conditions' => ['type_id' => $types['bug'], 'priority' => 'critica'], 'actions' => [['type' => 'assign_lead'], ['type' => 'notify', 'to' => 'lead']], 'created_by' => $carla->id]);
        AutomationRule::create(['project_id' => $pcl->id, 'name' => 'Hallazgo crítico', 'trigger' => 'finding_critical', 'conditions' => [], 'actions' => [['type' => 'create_issue']], 'active' => false, 'created_by' => $carla->id]);
        AutomationRule::create(['project_id' => $pcl->id, 'name' => 'Cerrar subtareas', 'trigger' => 'issue_status', 'conditions' => ['status_id' => WorkflowState::where('project_id', $pcl->id)->where('category', 'terminado')->value('id')], 'actions' => [['type' => 'close_subtasks']], 'created_by' => $carla->id]);

        $issue = Issue::where('project_id', $pcl->id)->where('number', 87)->first();
        foreach (['carla', 'luis'] as $w) {
            IssueEvents::follow($issue, $people[$w]->id);
        }
        IssueComment::create(['issue_id' => $issue->id, 'user_id' => $people['luis']->id, 'body' => 'La búsqueda de pagos ya usa consulta preparada. @[Rocío Quispe](user:'.$people['rocio']->id.') ¿lo pruebas en QA?']);
        app(Notifier::class)->send([$people['rocio']->id], 'mention', 'Luis Paredes te mencionó en PCL-87', '/proyectos/PCL/incidencias/87', $pcl, false, 'demo:mention');

        SavedFilter::create(['user_id' => $carla->id, 'name' => 'Mis críticas', 'shared' => false, 'query' => ['priority' => 'critica', 'state' => 'abiertas', 'assignee' => 'yo']]);
        SavedFilter::create(['user_id' => $carla->id, 'name' => 'Vencen esta semana', 'shared' => true, 'query' => ['due' => 'semana', 'state' => 'abiertas']]);

        $old = $this->issues->create($pcl, ['type_id' => $types['tarea'], 'title' => 'Pruebas de carga v0', 'priority' => 'baja'], $carla, false);
        $old->forceFill(['deleted_by' => $people['luis']->id, 'deleted_at' => now()->subDays(2)])->saveQuietly();
    }

    /**
     * S10 y S9: una vulnerabilidad «publicada» para axios 1.6.0 (cargada como lo haría la vigilancia con
     * OSV, sin internet) e incidentes de ejemplo para Plataforma.
     */
    private function fillPlatformDemo(): void
    {
        app(OsvWatch::class)->load([[
            'id' => 'GHSA-wf5p-g6vw-rhxx', 'aliases' => ['CVE-2023-45857'], 'summary' => 'Axios expone el token XSRF a otros sitios',
            'details' => 'Axios 1.5.1 a 1.6.0 envía la cabecera X-XSRF-TOKEN a cualquier sitio, lo que permite robar el token.',
            'database_specific' => ['severity' => 'MODERATE'],
            'affected' => [['package' => ['ecosystem' => 'npm', 'name' => 'axios'], 'versions' => ['1.5.1', '1.6.0'], 'ranges' => [['type' => 'SEMVER', 'events' => [['introduced' => '1.5.1'], ['fixed' => '1.6.1']]]]]],
        ]]);
        Incidents::record('ip_bloqueada', 'alerta', 'Más de 30 intentos de ingreso en un minuto desde esta IP', '190.234.10.77');
        Incidents::record('correo_fallido', 'alerta', 'Un correo de aviso no salió después de 3 intentos: SMTP sin respuesta', null, null, 'demo-correo');
    }

    /**
     * S5: una versión próxima en los demás proyectos, para que el semáforo tenga de todo:
     * CRM en verde (escaneos limpios, CI correcto y evidencias), CIT y ERP en ámbar (sin escaneos),
     * TEC en rojo (un punto marcado como no cumple) y NE sin el Estándar mínimo.
     */
    private function fillOtherDeliveries(User $carla): void
    {
        foreach (['CIT' => ['1.3', 6], 'CRM' => ['3.1', 12], 'ERP' => ['0.9', 2], 'TEC' => ['2.0', 20], 'NE' => ['1.0', 30]] as $key => [$name, $days]) {
            $project = Project::where('key', $key)->first();
            if (! $project || Version::where('project_id', $project->id)->exists()) {
                continue;
            }
            $version = Version::create(['project_id' => $project->id, 'name' => $name, 'release_on' => today()->addDays($days), 'status' => 'en_curso']);
            if ($key === 'NE') {
                $project->forceFill(['apply_delivery_standard' => false])->save();
            }
            if ($key === 'TEC') {
                DeliveryCheck::create(['project_id' => $project->id, 'version_id' => $version->id, 'code' => 'S14', 'result' => 'falla', 'evidence' => 'La prueba de aislamiento mostró cursos de otra empresa en el reporte general.', 'checked_by' => $carla->id, 'checked_at' => now()->subDay()]);
            }
            if ($key !== 'CRM') {
                continue;
            }
            $repo = Repository::create(['project_id' => $project->id, 'owner' => 'gsc', 'name' => 'crm-saas', 'default_branch' => 'main', 'hook_token' => Str::random(48), 'sync_enabled' => false, 'last_synced_at' => now(), 'connected_by' => $carla->id]);
            CiRun::create(['repository_id' => $repo->id, 'external_id' => 7100, 'number' => 412, 'name' => 'CI', 'branch' => 'main', 'head_sha' => $this->commitSha('c0ffee1'), 'result' => 'correcto', 'summary' => '128 pruebas correctas', 'steps' => ['Pruebas', 'Seguridad'], 'duration_seconds' => 420, 'started_at' => $this->at(0, '08:10')]);
            foreach ([['repo', 'gsc/crm-saas', 'https://github.com/gsc/crm-saas', ['opengrep', 'gitleaks', 'trivy']], ['url', 'https://qa.crm.gsc.pe', 'https://qa.crm.gsc.pe', ['zap']]] as [$kind, $assetName, $ref, $engines]) {
                $asset = SecAsset::create(['project_id' => $project->id, 'kind' => $kind, 'name' => $assetName, 'ref' => $ref, 'criticality' => 'media', 'environment' => $kind === 'url' ? 'qa' : null, 'created_by' => $carla->id]);
                // S13-1: CRM está en verde porque su ZAP es activo (los puntos S1, S4, S5 y S13 no aceptan solo el pasivo).
                $mode = $kind === 'url' ? 'activo' : 'pasivo';
                ScanProfile::create(['asset_id' => $asset->id, 'engines' => $engines, 'schedule' => 'semanal', 'timeout_min' => 30, 'zap_mode' => $mode]);
                ScanJob::create(['project_id' => $project->id, 'asset_id' => $asset->id, 'source' => 'diario', 'status' => 'terminado', 'engines' => $engines, 'zap_mode' => $kind === 'url' ? $mode : null, 'summary' => ['nuevos' => 0, 'repetidos' => 0, 'cerrados' => 0, 'componentes' => 0, 'motores' => $engines], 'queued_at' => $this->at(1, '02:00'), 'started_at' => $this->at(1, '02:00'), 'finished_at' => $this->at(1, '02:20')]);
            }
            foreach (Standard::items() as $item) {
                if ($item['kind'] !== 'auto') {
                    DeliveryCheck::create(['project_id' => $project->id, 'version_id' => $version->id, 'code' => $item['code'], 'result' => 'cumple', 'evidence' => 'Revisado en la preparación de la versión 3.1.', 'link' => 'https://github.com/gsc/crm-saas/wiki/Entrega-3.1', 'checked_by' => $carla->id, 'checked_at' => now()->subDay()]);
                }
            }
        }
    }

    private function fillPcl(Project $project, User $carla, $people): void
    {
        $sprint = Sprint::where('project_id', $project->id)->firstOrFail();
        $sprint->update(['name' => 'PCL Sprint 2', 'goal' => 'Consulta de pedidos y pagos en línea', 'status' => 'activo', 'starts_on' => today()->subDays(14), 'ends_on' => today()->addDays(6)]);
        $states = WorkflowState::where('project_id', $project->id)->pluck('id', 'name');
        $label = $project->labels()->where('name', 'seguridad')->value('id');
        $types = IssueType::pluck('id', 'key');

        foreach (self::PCL as [$number, $type, $title, $priority, $points, $state, $who, $inSprint, $tag]) {
            // Los números siguen los del prototipo (PCL-80, PCL-87…).
            DB::update('UPDATE projects SET issue_seq = ? WHERE id = ?', [$number - 1, $project->id]);
            $issue = $this->issues->create($project, [
                'type_id' => $types[$type],
                'title' => $title,
                'priority' => $priority,
                'points' => $points,
                'assignee_id' => $who ? $people[$who]->id : null,
                'sprint_id' => $inSprint ? $sprint->id : null,
                'label_ids' => $tag ? [$label] : [],
                'due_on' => $number === 87 ? today()->addDays(2)->toDateString() : null,
                'description' => $number === 87 ? "Cambiar la búsqueda de pagos para usar **consultas preparadas**.\n\nOrigen: hallazgo *Inyección SQL en búsqueda de pagos* (llega en S5)." : null,
                'acceptance_criteria' => $number === 87 ? [['text' => 'La búsqueda usa parámetros, no texto concatenado', 'done' => true], ['text' => 'El escaneo SAST ya no reporta el hallazgo', 'done' => false]] : null,
            ], $carla, false);
            Issue::whereKey($issue->id)->update(['status_id' => $states[$state], 'resolved_at' => $state === 'Hecho' ? now() : null]);
        }
    }

    /** Aprueba las primeras fases del ciclo de vida (con sus puertas manuales) y deja en curso la siguiente. */
    private function approvePhases(Project $project, int $approved, User $carla, User $rocio): void
    {
        $phases = LifecyclePhase::with('gates')->where('project_id', $project->id)->orderBy('position')->get();
        foreach ($phases as $i => $phase) {
            if ($i < $approved) {
                $by = str_contains($phase->name, 'Pruebas') ? $rocio : $carla;
                $at = now()->subDays(10 * ($approved - $i))->setTime(16, 0);
                $phase->forceFill(['status' => 'aprobada', 'started_at' => $at->copy()->subDays(10), 'approved_by' => $by->id, 'approved_at' => $at])->save();
                $phase->gates->where('kind', 'manual')->each(fn ($g) => $g->forceFill(['approved_by' => $by->id, 'approved_at' => $at])->save());
                $this->activity($project, $by, 'lifecycle.advance', "Fase «{$phase->name}» aprobada; empieza «".($phases[$i + 1]->name ?? '').'»', $at);
            } else {
                $phase->forceFill(['status' => $i === $approved ? 'en_curso' : 'pendiente', 'started_at' => $i === $approved ? now()->subDays(5) : null])->save();
            }
        }
    }

    /** PCL: versiones, requisitos, repositorio (datos del prototipo, sin GitHub real), CI, releases y despliegues. */
    private function fillPclDelivery(Project $project, User $carla, $people): void
    {
        $types = IssueType::pluck('id', 'key');
        $versions = [];
        foreach ([['2.2', -50, 'liberada'], ['2.3', -20, 'liberada'], ['2.4', 4, 'en_curso']] as [$name, $days, $status]) {
            $versions[$name] = Version::create(['project_id' => $project->id, 'name' => $name, 'release_on' => today()->addDays($days), 'status' => $status, 'released_at' => $status === 'liberada' ? now()->addDays($days) : null, 'released_by' => $status === 'liberada' ? $carla->id : null]);
        }
        Issue::where('project_id', $project->id)->whereIn('number', [80, 84, 85, 87, 88, 91, 92])->update(['version_id' => $versions['2.4']->id]);
        Issue::where('project_id', $project->id)->where('number', 85)->update(['acceptance_criteria' => json_encode([['text' => 'Bloquea 15 minutos tras 5 intentos', 'done' => true], ['text' => 'Avisa por correo al dueño de la cuenta', 'done' => true]])]);
        Issue::where('project_id', $project->id)->where('number', 84)->update(['acceptance_criteria' => json_encode([['text' => 'Muestra los pagos de los últimos 12 meses', 'done' => true], ['text' => 'Permite filtrar por estado', 'done' => true]])]);

        // Requisitos (RQ-04 y RQ-05 del prototipo) y las incidencias que los cubren.
        foreach ([['Requisito: Consulta de pagos', [84, 87]], ['Requisito: Ingreso seguro', [85, 92]]] as [$title, $covered]) {
            $req = $this->issues->create($project, ['type_id' => $types['requisito'], 'title' => $title, 'priority' => 'alta'], $carla, false);
            foreach (Issue::where('project_id', $project->id)->whereIn('number', $covered)->pluck('id') as $id) {
                DB::table('issue_requirements')->insert(['org_id' => $project->org_id, 'issue_id' => $id, 'requirement_id' => $req->id]);
            }
        }

        $states = WorkflowState::where('project_id', $project->id)->pluck('id', 'name');
        $repo = Repository::create(['project_id' => $project->id, 'owner' => 'pcl', 'name' => 'portal-pagos', 'default_branch' => 'main', 'hook_token' => Str::random(48), 'sync_enabled' => false, 'last_synced_at' => now(), 'connected_by' => $carla->id,
            'options' => ['branch_state_id' => null, 'pr_open_state_id' => $states['Revisión de código'] ?? null, 'pr_merged_state_id' => null]]);

        $commits = [];
        foreach (self::COMMITS as [$short, $message, $author, $login, $days, $time]) {
            $commits[$short] = RepoCommit::create(['repository_id' => $repo->id, 'sha' => $short.substr(sha1($short), 0, 33), 'message' => $message, 'author_name' => $author, 'author_login' => $login, 'committed_at' => $this->at($days, $time)]);
        }
        $prs = [];
        foreach ([[212, 'PCL-87 consulta preparada', 'luis-p', 'abierto', 'pcl-87-consulta-preparada', 36, 12, 'pendiente', 0, []],
            [209, 'PCL-85 límite de intentos', 'marco-r', 'abierto', 'pcl-85-limite-intentos', 96, 24, 'aprobada', 2, [['login' => 'luis-p', 'state' => 'APPROVED', 'at' => $this->at(1, '18:00')->toIso8601String()]]],
            [207, 'Refactor de pagos', 'juan-s', 'fusionado', 'refactor-pagos', 450, 162, 'sin_revision', 6, []]] as [$n, $title, $login, $state, $branch, $add, $del, $review, $days, $reviews]) {
            $prs[$n] = RepoPullRequest::create(['repository_id' => $repo->id, 'number' => $n, 'title' => $title, 'author_login' => $login, 'author_name' => ['luis-p' => 'Luis P.', 'marco-r' => 'Marco R.', 'juan-s' => 'Juan S.'][$login], 'state' => $state, 'head_branch' => $branch, 'head_sha' => sha1("pr{$n}"), 'additions' => $add, 'deletions' => $del, 'review_state' => $review, 'reviews' => $reviews, 'opened_at' => $this->at($days + 1, '09:00'), 'merged_at' => $state === 'fusionado' ? $this->at($days, '18:10') : null]);
        }
        foreach ([[481, 'main', 'falla', 'Falla en «Seguridad»', null, 6, 0], [480, 'pcl-87-consulta-preparada', 'correcto', null, 212, 5, 0], [479, 'pcl-85-limite-intentos', 'correcto', null, 209, 5, 1], [478, 'refactor-pagos', 'correcto', null, 207, 7, 6]] as [$n, $branch, $result, $summary, $pr, $min, $days]) {
            CiRun::create(['repository_id' => $repo->id, 'external_id' => 9000 + $n, 'number' => $n, 'name' => 'CI', 'branch' => $branch, 'head_sha' => $pr ? $prs[$pr]->head_sha : $commits['a1f9c2e']->sha, 'result' => $result, 'summary' => $summary, 'steps' => ['Pruebas', 'Seguridad'], 'duration_seconds' => $min * 60, 'started_at' => $this->at($days, '10:05')]);
        }
        $issueIds = Issue::where('project_id', $project->id)->pluck('id', 'number');
        foreach (['a1f9c2e' => 87, '77be031' => 85, '4d2e8b1' => 85, '9c41f07' => 80] as $short => $number) {
            IssueCodeLink::create(['issue_id' => $issueIds[$number], 'commit_id' => $commits[$short]->id]);
        }
        foreach ([212 => 87, 209 => 85] as $n => $number) {
            IssueCodeLink::create(['issue_id' => $issueIds[$number], 'pull_request_id' => $prs[$n]->id]);
        }
        RepoRelease::create(['repository_id' => $repo->id, 'tag' => 'v2.3.0', 'name' => 'v2.3.0', 'published_at' => $this->at(20, '12:00'), 'version_id' => $versions['2.3']->id]);
        RepoRelease::create(['repository_id' => $repo->id, 'tag' => 'v2.2.0', 'name' => 'v2.2.0', 'published_at' => $this->at(50, '12:00'), 'version_id' => $versions['2.2']->id]);

        $env = Environment::where('project_id', $project->id)->get()->keyBy('kind');
        $registry = app(DeploymentRegistry::class);
        $deploys = [
            ['produccion', '2.2.0', '2.2', null, 50, '13:00', $carla, 'correcto'],
            ['produccion', '2.3.0', '2.3', '3f6c1ae', 20, '13:00', $carla, 'correcto'],
            ['produccion', '2.3.1', '2.3', 'b7a0d93', 6, '19:00', $carla, 'revertido'],
            ['staging', '2.4-rc1', '2.4', 'a1f9c2e', 8, '15:30', $carla, 'correcto'],
            ['desarrollo', '2.4-dev', '2.4', 'a1f9c2e', 0, '10:30', null, 'correcto'],
        ];
        foreach ($deploys as [$kind, $label, $version, $short, $days, $time, $who, $status]) {
            $d = $registry->record($project, $env[$kind], ['version_label' => $label, 'version_id' => $versions[$version]->id, 'commit_sha' => $short ? $commits[$short]->sha : null, 'source' => $who ? 'manual' : 'ci', 'deployed_by_name' => $who ? null : 'CI', 'deployed_at' => $this->at($days, $time)], $who, $kind === 'produccion');
            if ($status !== 'correcto') {
                $d->forceFill(['status' => $status, 'status_changed_by' => $carla->id, 'status_changed_at' => $this->at($days, '21:00')])->save();
            }
        }
        $this->activity($project, $carla, 'deploy.status', 'Marcó el despliegue de 2.3.1 en Producción como revertido', $this->at(6, '21:00'));

        Webhook::create(['project_id' => $project->id, 'name' => 'Slack del equipo', 'url' => 'https://hooks.slack.com/services/T000/B000/demo', 'format' => 'slack', 'secret_encrypted' => Str::random(40), 'events' => ['deployment.created', 'lifecycle.phase', 'release.published'], 'active' => false, 'created_by' => $carla->id]);
    }

    /**
     * PCL · Seguridad, como el prototipo: repositorio, sitio de QA con carta vigente, sitio de Producción
     * con la carta vencida e imagen de contenedor; escaneos con resultados de ejemplo (sin motores reales).
     */
    private function fillPclSecurity(Project $project, User $carla, $people): void
    {
        $ingest = app(ScanIngest::class);
        $assets = [];
        foreach ([
            ['repo', 'pcl/portal-pagos', 'https://github.com/pcl/portal-pagos', 'alta', null, 'main'],
            ['url', 'https://qa.pagos-pcl.pe', 'https://qa.pagos-pcl.pe', 'alta', 'qa', null],
            ['url', 'https://pagos-pcl.pe', 'https://pagos-pcl.pe', 'critica', 'produccion', null],
            ['image', 'pcl/api-pagos:2.4.0', 'pcl/api-pagos:2.4.0', 'media', 'qa', null],
        ] as [$kind, $name, $ref, $crit, $env, $branch]) {
            $asset = SecAsset::create(['project_id' => $project->id, 'kind' => $kind, 'name' => $name, 'ref' => $ref, 'branch' => $branch, 'criticality' => $crit, 'environment' => $env, 'created_by' => $carla->id]);
            ScanProfile::create(['asset_id' => $asset->id, 'engines' => Scanning::defaultEngines($kind), 'schedule' => $kind === 'repo' ? 'diario' : 'manual', 'run_hour' => 2, 'timeout_min' => $kind === 'url' ? 60 : 30, 'zap_mode' => $kind === 'url' ? 'activo' : 'pasivo']);
            $assets[] = $asset;
        }
        [$repo, $qa, $prod, $image] = $assets;

        // Cartas de autorización de demostración: QA vigente hasta fin de año, Producción vencida.
        foreach ([[$qa, now()->endOfYear()], [$prod, today()->subMonth()->endOfMonth()]] as [$asset, $until]) {
            $pdf = "%PDF-1.4\n% Carta de autorización de demostración para {$asset->ref}\n%%EOF\n";
            $sha = hash('sha256', $pdf);
            $path = "sec/{$project->org_id}/cartas/{$asset->id}-{$sha}.pdf";
            Storage::disk('local')->put($path, $pdf);
            $asset->forceFill(['auth_path' => $path, 'auth_sha256' => $sha, 'auth_expires_on' => $until->toDateString(), 'auth_uploaded_by' => $carla->id, 'auth_uploaded_at' => now()->subMonths(2)])->save();
        }

        // S26: dominio de QA verificado por DNS; el de Producción, todavía sin verificar.
        $qa->forceFill(['domain_token' => 'gestivapro-verificacion='.Str::lower(Str::random(32)), 'domain_method' => 'dns', 'domain_verified_at' => now()->subDays(12), 'domain_checked_at' => now()->subDays(12)])->save();
        $prod->forceFill(['domain_token' => 'gestivapro-verificacion='.Str::lower(Str::random(32))])->save();

        // EPSS y KEV de ejemplo para los CVE de la demostración (en producción se descargan cada día).
        VulnIntel::upsert([
            ['cve' => 'CVE-2021-23337', 'epss' => 0.3412, 'percentile' => 0.97, 'epss_date' => today()->toDateString(), 'kev' => false, 'kev_date' => null, 'updated_at' => now()],
            ['cve' => 'CVE-2024-4577', 'epss' => 0.944, 'percentile' => 0.999, 'epss_date' => today()->toDateString(), 'kev' => true, 'kev_date' => '2024-06-12', 'updated_at' => now()],
        ], ['cve'], ['epss', 'percentile', 'epss_date', 'kev', 'kev_date', 'updated_at']);

        $demo = fn (string $file) => ['name' => $file, 'content' => (string) file_get_contents(resource_path("security/demo/{$file}"))];
        $scan = function (SecAsset $asset, string $source, array $files, Carbon $at, int $seconds, ?string $commit = null) use ($ingest, $carla): void {
            $job = ScanJob::create(['project_id' => $asset->project_id, 'asset_id' => $asset->id, 'source' => $source, 'status' => 'procesando', 'requested_by' => $source === 'subido' ? $carla->id : null, 'commit_sha' => $commit, 'branch' => $asset->branch, 'queued_at' => $at, 'started_at' => $at]);
            $ingest->store($job, $files);
            $ingest->process($job->fresh());
            $job->refresh()->forceFill(['finished_at' => $at->copy()->addSeconds($seconds)])->save();
        };
        $scan($image, 'subido', [$demo('trivy.json')], $this->at(8, '11:00'), 95);
        $scan($qa, 'ci', [$demo('zap.json')], $this->at(1, '22:10'), 41 * 60);
        $scan($repo, 'ci', [$demo('opengrep.sarif'), $demo('gitleaks.sarif'), $demo('trivy.json'), $demo('sbom.cdx.json')], $this->at(0, '09:36'), 372, $this->commitSha('a1f9c2e'));

        // S25: un pull request que corrige un hallazgo y agrega otro. Se compara con main sin tocar sus hallazgos.
        $sarif = json_decode($demo('opengrep.sarif')['content'], true);
        $added = $sarif['runs'][0]['results'][0];
        unset($sarif['runs'][0]['results'][1]);
        $added['ruleId'] = 'php.lang.security.eval-use';
        $added['message']['text'] = 'Uso de eval() con datos que llegan del usuario';
        $added['locations'][0]['physicalLocation']['artifactLocation']['uri'] = 'app/Pagos/Reglas.php';
        $sarif['runs'][0]['results'] = array_values([...$sarif['runs'][0]['results'], $added]);
        $prAt = $this->at(0, '10:12');
        $pr = ScanJob::create(['project_id' => $project->id, 'asset_id' => $repo->id, 'source' => 'ci', 'status' => 'procesando', 'commit_sha' => $this->commitSha('7c41d90'), 'branch' => 'main', 'scope' => 'rama', 'pr_number' => 87, 'source_branch' => 'feature/reglas-de-pago', 'queued_at' => $prAt, 'started_at' => $prAt]);
        $pr->appendLog('Recibido del CI con el token tfc_demo… · 1 archivo(s) · pull request #87: no cambia los hallazgos de la rama principal');
        $pr->save();
        $ingest->store($pr, [['name' => 'opengrep.sarif', 'content' => (string) json_encode($sarif)]]);
        $ingest->process($pr->fresh());
        $pr->refresh()->forceFill(['finished_at' => $prAt->copy()->addSeconds(140)])->save();

        // Un diario que se pasó de tiempo y uno manual esperando runner.
        $failed = ScanJob::create(['project_id' => $project->id, 'asset_id' => $repo->id, 'source' => 'diario', 'status' => 'fallo', 'engines' => Scanning::defaultEngines('repo'), 'error' => 'Tiempo máximo excedido.', 'queued_at' => $this->at(8, '02:00'), 'started_at' => $this->at(8, '02:00'), 'finished_at' => $this->at(8, '02:35')]);
        $failed->appendLog('Trabajo tomado por runner-codigo-1');
        $failed->appendLog('trivy: tiempo máximo excedido');
        $failed->save();
        app(Scanning::class)->queue($repo, 'manual', $carla);

        // Token de CI de demostración (su valor no se guarda: solo se ve que existe).
        $plain = 'tfc_'.Str::random(40);
        CiToken::create(['project_id' => $project->id, 'name' => 'GitHub Actions', 'prefix' => substr($plain, 0, 8), 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addYear(), 'last_used_at' => $this->at(0, '09:36'), 'created_by' => $carla->id]);
    }

    private function commitSha(string $short): string
    {
        return $short.substr(sha1($short), 0, 33);
    }

    private function at(int $daysAgo, string $time): Carbon
    {
        [$h, $m] = explode(':', $time);

        $at = now()->subDays($daysAgo)->setTime((int) $h, (int) $m);

        return $at->isFuture() ? now()->subMinutes(5) : $at;
    }

    private function activity(Project $project, User $user, string $action, string $summary, Carbon $at): void
    {
        $a = Activity::create(['project_id' => $project->id, 'user_id' => $user->id, 'action' => $action, 'summary' => $summary]);
        $a->forceFill(['created_at' => $at])->save();
    }
}
