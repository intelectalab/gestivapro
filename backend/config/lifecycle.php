<?php

/*
 * Ciclo de vida de los proyectos (S3): fases de cada modelo y sus puertas de fábrica.
 * Cada proyecto copia las fases de su modelo al crearse y el líder puede ajustarlas en Orquestación.
 *
 * Tipos de puerta:
 *  - manual:    la aprueba una persona con «Aprobar» (Líder, QA o el Área de revisión);
 *  - auto:      la revisa el sistema con la comprobación indicada en «check»;
 *  - security:  puertas de seguridad del Estándar mínimo; se muestran, pero llegan en el sprint indicado
 *               y todavía no bloquean.
 */

return [
    'models' => [
        'agil' => 'Ágil',
        'cascada' => 'Cascada',
        'devops' => 'DevOps',
        'hibrido' => 'Híbrido',
    ],

    // Comprobaciones automáticas disponibles.
    'checks' => [
        'ci_green' => 'CI en verde en la rama principal',
        'staging_ok' => 'Despliegue en Staging cumple',
        'version_done' => 'Incidencias de la versión en curso terminadas',
        'production_ok' => 'Despliegue en Producción cumple',
    ],

    // Puertas de seguridad (llegan en sprints posteriores).
    'security' => [
        'no_critical' => ['Sin hallazgos críticos abiertos', 'S5'],
        'standard_complete' => ['Estándar mínimo completo', 'S5'],
        'threat_model' => ['Modelo de amenazas aprobado', 'S13'],
    ],

    'phases' => [
        'agil' => [
            ['name' => 'Descubrimiento y requisitos', 'gates' => [['kind' => 'manual', 'name' => 'Requisitos revisados con el cliente']]],
            ['name' => 'Construcción', 'gates' => [['kind' => 'auto', 'check' => 'ci_green'], ['kind' => 'security', 'check' => 'threat_model']]],
            ['name' => 'Pruebas y QA', 'gates' => [['kind' => 'auto', 'check' => 'version_done'], ['kind' => 'manual', 'name' => 'Pruebas de QA aprobadas']]],
            ['name' => 'Liberación y despliegue', 'gates' => [['kind' => 'security', 'check' => 'no_critical'], ['kind' => 'security', 'check' => 'standard_complete'], ['kind' => 'auto', 'check' => 'staging_ok']]],
            ['name' => 'Operación', 'gates' => []],
        ],
        'cascada' => [
            ['name' => 'Requisitos', 'gates' => [['kind' => 'manual', 'name' => 'Requisitos aprobados por el cliente']]],
            ['name' => 'Diseño', 'gates' => [['kind' => 'manual', 'name' => 'Diseño revisado'], ['kind' => 'security', 'check' => 'threat_model']]],
            ['name' => 'Construcción', 'gates' => [['kind' => 'auto', 'check' => 'ci_green']]],
            ['name' => 'Pruebas', 'gates' => [['kind' => 'auto', 'check' => 'version_done'], ['kind' => 'manual', 'name' => 'Pruebas de QA aprobadas']]],
            ['name' => 'Despliegue', 'gates' => [['kind' => 'security', 'check' => 'no_critical'], ['kind' => 'security', 'check' => 'standard_complete'], ['kind' => 'auto', 'check' => 'staging_ok']]],
            ['name' => 'Mantenimiento', 'gates' => []],
        ],
        'devops' => [
            ['name' => 'Planificar', 'gates' => []],
            ['name' => 'Construir', 'gates' => [['kind' => 'auto', 'check' => 'ci_green']]],
            ['name' => 'Probar', 'gates' => [['kind' => 'auto', 'check' => 'version_done'], ['kind' => 'security', 'check' => 'threat_model']]],
            ['name' => 'Liberar', 'gates' => [['kind' => 'security', 'check' => 'no_critical'], ['kind' => 'security', 'check' => 'standard_complete']]],
            ['name' => 'Desplegar', 'gates' => [['kind' => 'auto', 'check' => 'staging_ok']]],
            ['name' => 'Operar', 'gates' => [['kind' => 'auto', 'check' => 'production_ok']]],
        ],
        'hibrido' => [
            ['name' => 'Requisitos y diseño', 'gates' => [['kind' => 'manual', 'name' => 'Requisitos y diseño aprobados']]],
            ['name' => 'Construcción en sprints', 'gates' => [['kind' => 'auto', 'check' => 'ci_green'], ['kind' => 'auto', 'check' => 'version_done'], ['kind' => 'security', 'check' => 'threat_model'], ['kind' => 'manual', 'name' => 'Demo del sprint aceptada']]],
            ['name' => 'Pruebas y QA', 'gates' => [['kind' => 'manual', 'name' => 'Pruebas de QA aprobadas']]],
            ['name' => 'Liberación', 'gates' => [['kind' => 'security', 'check' => 'no_critical'], ['kind' => 'security', 'check' => 'standard_complete'], ['kind' => 'auto', 'check' => 'staging_ok']]],
            ['name' => 'Operación', 'gates' => []],
        ],
    ],

    // Entornos que se crean con cada proyecto.
    'environments' => [
        ['name' => 'Desarrollo', 'kind' => 'desarrollo'],
        ['name' => 'Staging', 'kind' => 'staging'],
        ['name' => 'Producción', 'kind' => 'produccion'],
    ],
];
