<?php

/*
 * Catálogo de permisos y roles de fábrica.
 * Los permisos de seguridad, entrega y auditoría vienen de database/seeds/roles_permissions.json del material de partida.
 * Los permisos de la base (proyectos, usuarios, ajustes) son un primer borrador: se cierran en S1.
 * Cada organización puede cambiar qué permisos tiene cada rol; el catálogo solo lo cambia el código.
 */

return [
    'permissions' => [
        // Base (borrador S0, se confirma en S1)
        'view' => ['Ver', 'Ver los proyectos en los que participa'],
        'comment' => ['Comentar', 'Comentar en incidencias y documentos'],
        'export' => ['Exportar', 'Descargar listas e informes en Excel o PDF'],
        'issue_edit' => ['Editar incidencias', 'Crear, editar y mover incidencias'],
        'project_manage' => ['Administrar proyectos', 'Crear proyectos, configurarlos y armar su equipo'],
        'users_manage' => ['Administrar usuarios', 'Invitar personas, cambiar roles y suspender cuentas'],
        'settings_manage' => ['Administrar la organización', 'Apariencia, etiquetas, módulos, correo y seguridad de acceso'],
        'audit_log_view' => ['Ver la bitácora', 'Consultar el registro de todo lo que se hizo'],
        // Seguridad, entrega y auditoría (del material de partida)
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
    ],

    // clave => [nombre, descripción, permisos] ("*" = todos)
    'roles' => [
        'admin' => ['Administrador', 'Administra la organización: usuarios, roles, apariencia y ajustes', '*'],
        'lider' => ['Líder de proyecto', 'Dirige sus proyectos de punta a punta', '*'],
        'gerente' => ['Gerente', 'Ve y decide sobre todos los proyectos', '*'],
        'lider_equipo' => ['Líder de equipo', 'Coordina a su equipo dentro de los proyectos', ['view', 'comment', 'export', 'issue_edit', 'sec_view', 'sec_scan', 'sec_triage', 'delivery_check']],
        'dev' => ['Desarrollador', 'Trabaja sus incidencias y corrige hallazgos', ['view', 'comment', 'issue_edit', 'sec_view', 'sec_scan', 'sec_triage']],
        'analista' => ['Analista', 'Redacta requisitos y revisa el avance', ['view', 'comment', 'export', 'issue_edit', 'sec_view']],
        'qa' => ['QA', 'Prueba las versiones y verifica la entrega', ['view', 'comment', 'export', 'issue_edit', 'sec_view', 'sec_scan', 'sec_triage', 'delivery_check']],
        'miembro' => ['Miembro', 'Participa en los proyectos donde lo agregan', ['view', 'comment', 'issue_edit', 'sec_view']],
        'cliente' => ['Cliente', 'Sigue el avance de su proyecto', ['view', 'comment']],
        'invitado' => ['Invitado', 'Acceso temporal a un proyecto', ['view', 'comment']],
        'visitante' => ['Visitante', 'Solo mira', ['view']],
        'revision' => ['Área de revisión', 'Verifica entregas y atiende hallazgos; no configura el proyecto', ['view', 'comment', 'export', 'sec_view', 'sec_scan', 'sec_triage', 'sec_accept', 'delivery_check']],
        'auditor' => ['Auditor', 'Ejecuta auditorías y evalúa controles', ['view', 'comment', 'export', 'sec_view', 'sec_scan', 'sec_triage', 'audit_perform']],
        'revisor_auditoria' => ['Revisor de auditoría', 'Revisa y emite los informes; no puede ser el mismo auditor de la auditoría', ['view', 'comment', 'export', 'sec_view', 'audit_perform', 'audit_issue']],
        'cliente_auditado' => ['Cliente auditado', 'Portal: ve sus activos, hallazgos abiertos e informes; comenta y descarga', ['view', 'comment', 'export', 'audit_portal']],
    ],
];
