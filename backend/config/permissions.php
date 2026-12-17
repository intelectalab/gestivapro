<?php

/*
 * Catálogo de permisos y roles de fábrica, en dos niveles (como «Roles y permisos» del prototipo):
 *  - org:     lo que una persona puede hacer en toda la organización;
 *  - project: lo que puede hacer dentro de un proyecto donde participa (se asigna desde S2).
 * Los permisos de seguridad, entrega y auditoría vienen de database/seeds/roles_permissions.json.
 * Cada organización puede cambiar qué permisos tiene cada rol y crear roles propios;
 * el catálogo de permisos solo lo cambia el código.
 */

return [
    'permissions' => [
        'org' => [
            'users_manage' => ['Administrar usuarios', 'Invitar personas, cambiar su rol y suspender cuentas'],
            'roles_manage' => ['Administrar roles', 'Crear roles y cambiar sus permisos'],
            'settings_manage' => ['Administrar la organización', 'Datos, apariencia, etiquetas, módulos, correo y seguridad de acceso'],
            'audit_log_view' => ['Ver la bitácora', 'Consultar el registro de todo lo que se hizo'],
            'projects_create' => ['Crear proyectos', 'Crear proyectos nuevos en la organización'],
            'projects_all' => ['Ver todos los proyectos', 'Ver todos los proyectos aunque no sea miembro'],
            'risk_accept_all' => ['Aceptar riesgos en todos los proyectos', 'Marcar falso positivo o riesgo aceptado en cualquier proyecto que ve'],
            'delivery_force_all' => ['Forzar entregas en todos los proyectos', 'Liberar una versión con puntos pendientes en cualquier proyecto, con motivo y segundo factor'],
            // S28 (kit 1.8, D-16): el Director técnico dirige las entregas de todos los proyectos que ve.
            'delivery_lead_all' => ['Dirigir entregas en todos los proyectos', 'Política de entregas, aprobar expedientes y dar excepciones (también críticas) en cualquier proyecto que ve'],
        ],
        'project' => [
            'view' => ['Ver', 'Ver el proyecto y sus incidencias'],
            'create' => ['Crear', 'Crear incidencias'],
            'edit_all' => ['Editar todas', 'Editar cualquier incidencia del proyecto'],
            'approve' => ['Aprobar', 'Aprobar entregas y cambios de fase'],
            'time_log' => ['Registrar tiempo', 'Registrar horas trabajadas'],
            'manage' => ['Administrar', 'Configurar el proyecto y armar su equipo'],
            'comment' => ['Comentar', 'Comentar en incidencias y documentos'],
            'export' => ['Exportar', 'Descargar listas e informes en Excel o PDF'],
            'code_view' => ['Ver código y ciclo de vida', 'Commits, pull requests, CI, releases, fases, puertas y trazabilidad'],
            'deploy' => ['Registrar despliegues', 'Anotar qué versión se instaló en Desarrollo, Staging u otros entornos'],
            'deploy_prod' => ['Desplegar a Producción', 'Registrar un despliegue a Producción (pide el código del segundo factor)'],
            'sec_view' => ['Ver seguridad', 'Ver activos, escaneos, hallazgos y SBOM del proyecto'],
            'sec_scan' => ['Lanzar escaneos', 'Ejecutar escaneos manuales y subir resultados'],
            'sec_triage' => ['Atender hallazgos', 'Cambiar estado, asignar y crear incidencias desde hallazgos'],
            'sec_accept' => ['Aceptar riesgos', 'Marcar falso positivo o riesgo aceptado'],
            'sec_manage' => ['Administrar seguridad', 'Activos, perfiles, autorizaciones de DAST y políticas del proyecto'],
            'delivery_check' => ['Verificar entrega', 'Marcar puntos manuales del Estándar mínimo con evidencia'],
            'delivery_force' => ['Forzar entrega', 'Liberar una versión con puntos pendientes, indicando el motivo'],
            'audit_perform' => ['Auditar', 'Crear y ejecutar auditorías, evaluar controles y cargar pentest'],
            'audit_issue' => ['Emitir informes', 'Revisar, emitir y revocar informes de auditoría'],
            'audit_portal' => ['Portal del cliente', 'Ver las auditorías publicadas, sus hallazgos abiertos sin fragmentos y descargar informes'],
            // S28–S31 · Control de entregas, pruebas, supervisor IA y preparación para pentest (kit 1.8).
            'delivery_policy' => ['Política de entregas', 'Encender la compuerta de entrega, elegir el nivel de riesgo y marcar un control como «no aplica» con motivo'],
            'delivery_approve' => ['Aprobar expedientes', 'Aprobar o rechazar el expediente de un pull request (nunca el propio; pide el segundo factor)'],
            'delivery_exception' => ['Dar excepciones', 'Dejar pasar un control de una entrega por un plazo de 30 a 90 días, con motivo y responsable'],
            'delivery_exception_critical' => ['Dar excepciones críticas', 'Excepciones de controles que fallan por un hallazgo crítico o de expedientes de nivel crítico'],
            'test_manage' => ['Gestionar pruebas', 'Casos de prueba, ejecuciones manuales con evidencia y clasificación de fallos'],
            'ai_supervisor' => ['Supervisor IA', 'Pedir la revisión del supervisor IA y confirmar o descartar sus observaciones'],
            'pentest_prep' => ['Preparar pentest', 'Matriz de controles, validación de seguridad, política de pruebas activas e informe de preparación'],
            // S32–S33 · Cronograma profesional (kit 1.8).
            'calendar_manage' => ['Calendario del proyecto', 'Días hábiles y feriados propios del proyecto para el Gantt'],
            'plan_baseline' => ['Líneas base', 'Guardar líneas base del cronograma para comparar el avance'],
            'ai_appsec' => ['Probar apps con IA', 'Perfil IA de los sitios y API, conjuntos de casos y pruebas adversariales'],
            'defect_manage' => ['Errores recurrentes', 'Biblioteca de defectos, reglas propias y cifras de reincidencia por programador'],
            // S50 (COR-01, RN-234) · Corrección asistida.
            'ai_fix_request' => ['Proponer corrección con IA', 'Pedir a la IA un pull request que corrige un hallazgo o una observación confirmada (lo aprueba otra persona)'],
        ],
    ],

    // nivel => clave => [nombre, descripción, permisos] ("*" = todos los del nivel)
    'roles' => [
        'org' => [
            'admin' => ['Administrador', 'Toda la organización: usuarios, roles, apariencia y ajustes', '*'],
            'revision' => ['Área de revisión', 'Ve todos los proyectos para verificar entregas; no configura la organización', ['projects_all', 'audit_log_view', 'risk_accept_all', 'delivery_force_all']],
            'lider_proyectos' => ['Líder de proyectos', 'Crea proyectos y queda como líder de los que crea', ['projects_create']],
            'usuario' => ['Usuario', 'Solo sus proyectos', []],
            'director_tecnico' => ['Director técnico', 'Ve todos los proyectos y dirige sus entregas: política, aprobación y excepciones (también críticas)', ['projects_all', 'audit_log_view', 'risk_accept_all', 'delivery_force_all', 'delivery_lead_all']],
        ],
        'project' => [
            'lider' => ['Líder de proyecto', 'Dirige el proyecto de punta a punta', ['view', 'create', 'edit_all', 'approve', 'time_log', 'manage', 'comment', 'export', 'code_view', 'deploy', 'deploy_prod', 'sec_view', 'sec_scan', 'sec_triage', 'sec_accept', 'sec_manage', 'delivery_check', 'delivery_policy', 'delivery_approve', 'delivery_exception', 'test_manage', 'pentest_prep', 'calendar_manage', 'plan_baseline', 'ai_appsec', 'defect_manage', 'ai_fix_request']],
            'dev' => ['Desarrollador', 'Trabaja sus incidencias y corrige hallazgos', ['view', 'create', 'edit_all', 'time_log', 'comment', 'code_view', 'deploy', 'sec_view', 'sec_scan', 'sec_triage']],
            'analista' => ['Analista / Diseñador', 'Redacta requisitos y diseña', ['view', 'create', 'edit_all', 'time_log', 'comment', 'export', 'code_view', 'sec_view']],
            'qa' => ['QA / Tester', 'Prueba las versiones y verifica la entrega', ['view', 'create', 'approve', 'time_log', 'comment', 'export', 'code_view', 'sec_view', 'sec_scan', 'sec_triage', 'delivery_check', 'test_manage', 'ai_supervisor']],
            'seguridad' => ['Seguridad', 'Valida la seguridad de cada entrega, prepara el pentest y aprueba expedientes', ['view', 'comment', 'export', 'code_view', 'sec_view', 'sec_scan', 'sec_triage', 'sec_accept', 'sec_manage', 'delivery_check', 'delivery_approve', 'ai_supervisor', 'pentest_prep', 'ai_appsec', 'defect_manage']],
            'cliente' => ['Cliente / Observador', 'Sigue el avance del proyecto', ['view', 'comment']],
            'auditor' => ['Auditor', 'Ejecuta auditorías y evalúa controles', ['view', 'comment', 'export', 'code_view', 'sec_view', 'sec_scan', 'sec_triage', 'audit_perform', 'ai_appsec']],
            'revisor_auditoria' => ['Revisor de auditoría', 'Revisa y emite los informes; no puede ser el mismo auditor de la auditoría', ['view', 'comment', 'export', 'code_view', 'sec_view', 'audit_perform', 'audit_issue']],
            'cliente_auditado' => ['Cliente auditado', 'Portal: ve sus activos, hallazgos abiertos e informes; comenta y descarga', ['view', 'comment', 'export', 'audit_portal']],
        ],
    ],

    // Nota del material de partida: delivery_force y sec_accept no se dan por defecto a roles de desarrollo.
];
