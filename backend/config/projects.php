<?php

/*
 * Tipos de incidencia de fábrica y plantillas del sistema (Scrum, Kanban y Cascada).
 * Las plantillas propias de cada organización se guardan en project_templates con la misma forma.
 */

$devStates = [
    ['name' => 'Por hacer', 'category' => 'pendiente'],
    ['name' => 'En progreso', 'category' => 'en_curso', 'wip_limit' => 5],
    ['name' => 'Revisión de código', 'category' => 'en_curso', 'wip_limit' => 3, 'allowed_role_keys' => ['dev', 'lider']],
    ['name' => 'Hecho', 'category' => 'terminado', 'allowed_role_keys' => ['lider', 'qa']],
];

$labels = [
    ['name' => 'frontend', 'color' => '#2F80D1'],
    ['name' => 'backend', 'color' => '#4B3BA8'],
    ['name' => 'seguridad', 'color' => '#B42318'],
    ['name' => 'deuda técnica', 'color' => '#9A4A00'],
];

return [
    'issue_types' => [
        'historia' => ['Historia', '#17663A'],
        'tarea' => ['Tarea', '#2F80D1'],
        'bug' => ['Bug', '#B42318'],
        'mejora' => ['Mejora', '#4B3BA8'],
        'epica' => ['Épica', '#6B5000'],
        'subtarea' => ['Subtarea', '#4A5568'],
        'incidencia' => ['Incidencia', '#9A4A00'],
        'solicitud' => ['Solicitud', '#11509A'],
        'requisito' => ['Requisito', '#0E7490'],
    ],

    'templates' => [
        'scrum' => [
            'name' => 'Scrum',
            'description' => 'Sprints de dos semanas, backlog priorizado y tablero.',
            'methodology' => 'scrum',
            'sprint_days' => 14,
            'states' => $devStates,
            'transitions' => [['from' => 'Revisión de código', 'to' => 'Hecho', 'rule' => 'approval'], ['from' => null, 'to' => 'Hecho', 'rule' => 'criteria']],
            'labels' => $labels,
        ],
        'kanban' => [
            'name' => 'Kanban',
            'description' => 'Flujo continuo sin sprints, con límite de tarjetas por columna.',
            'methodology' => 'kanban',
            'sprint_days' => 14,
            'states' => $devStates,
            'transitions' => [['from' => null, 'to' => 'Hecho', 'rule' => 'criteria']],
            'labels' => $labels,
        ],
        'cascada' => [
            'name' => 'Cascada',
            'description' => 'Etapas en orden: análisis, desarrollo, pruebas y cierre.',
            'methodology' => 'cascada',
            'sprint_days' => 14,
            'states' => [
                ['name' => 'Pendiente', 'category' => 'pendiente'],
                ['name' => 'Análisis', 'category' => 'en_curso'],
                ['name' => 'Desarrollo', 'category' => 'en_curso'],
                ['name' => 'Pruebas', 'category' => 'en_curso', 'allowed_role_keys' => ['qa', 'lider']],
                ['name' => 'Terminado', 'category' => 'terminado', 'allowed_role_keys' => ['lider', 'qa']],
            ],
            'transitions' => [['from' => 'Pruebas', 'to' => 'Terminado', 'rule' => 'approval']],
            'labels' => $labels,
        ],
    ],
];
