<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Role;
use App\Models\Sprint;
use App\Models\User;
use App\Models\WorkflowState;
use App\Support\Projects\IssueService;
use App\Support\Projects\ProjectFactory;
use App\Support\Tenancy\OrgContext;
use Illuminate\Support\Facades\DB;

/**
 * Proyectos de demostración con los mismos nombres e incidencias del prototipo (solo local).
 * Si un proyecto ya existe, no se toca.
 */
class DemoProjects
{
    /** clave => [nombre, plantilla, cliente] */
    private const PROJECTS = [
        'PCL' => ['Portal de Pagos PCL', 'scrum', 'PCL'],
        'CIT' => ['Citas - Saas', 'scrum', null],
        'CRM' => ['CRM - Saas', 'kanban', null],
        'ERP' => ['ERP SAAS - gestión de control', 'scrum', null],
        'NE' => ['Gestión y Seguimiento de Capacitación - NATIONAL EDUCA', 'scrum', 'NATIONAL EDUCA'],
        'TEC' => ['Plataforma de Gestión de Capacitaciones de TECSUR', 'cascada', 'TECSUR'],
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

            foreach (self::PROJECTS as $key => [$name, $template, $client]) {
                if (Project::withTrashed()->where('key', $key)->exists()) {
                    continue;
                }
                $created++;
                $project = $this->factory->create(['key' => $key, 'name' => $name, 'lifecycle' => $template === 'cascada' ? 'cascada' : 'agil', 'visibility' => 'privado', 'category' => $client ? 'cliente' : 'sin_cliente', 'client_name' => $client], config("projects.templates.$template"), $carla);
                ProjectMember::create(['project_id' => $project->id, 'user_id' => $people['luis']->id, 'role_id' => $roles['dev'], 'added_by' => $carla->id]);
                ProjectMember::create(['project_id' => $project->id, 'user_id' => $people['rocio']->id, 'role_id' => $roles['qa'], 'added_by' => $carla->id]);

                if ($key === 'PCL') {
                    $this->fillPcl($project, $carla, $people);
                } else {
                    foreach (['Configurar el ambiente de pruebas', 'Revisar requisitos con el cliente', 'Primera versión del módulo principal'] as $i => $title) {
                        $this->issues->create($project, ['type_id' => IssueType::where('key', $i === 2 ? 'historia' : 'tarea')->value('id'), 'title' => $title, 'priority' => 'media', 'points' => [2, 3, 8][$i]], $carla, false);
                    }
                }
            }

            return $created;
        });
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
}
