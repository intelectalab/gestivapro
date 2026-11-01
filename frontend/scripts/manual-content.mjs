/**
 * Contenido del manual de uso por rol. Se actualiza en cada sprint: cada pantalla nueva
 * agrega su sección (con la ruta para la captura) al capítulo común o al del rol que la usa.
 */

export const VERSION = 'S0 · Cimientos'

/** Capturas que se toman en cada ejecución. `path` es la ruta de la aplicación. */
export const SCREENS = {
  inicio: { path: '/', title: 'Pantalla de inicio' },
  componentes: { path: '/componentes', title: 'Componentes y apariencia' },
  pendiente: { path: '/proyectos', title: 'Opción que todavía no existe' },
}

/** Capítulo que reciben todos los roles. */
export const COMMON = [
  {
    heading: 'Cómo está organizada la pantalla',
    paragraphs: [
      'A la izquierda está el menú con todas las opciones. Las marcadas «NUEVO» son las de seguridad, entrega, auditorías y venta del SaaS.',
      'Arriba se ve el nombre de la pantalla y el buscador. Debajo va el contenido.',
      'Los colores, el logo y el nombre del sistema pueden cambiar según tu organización.',
    ],
    screen: 'inicio',
  },
  {
    heading: 'Las piezas que vas a ver en todas las pantallas',
    paragraphs: [
      'Indicadores (números grandes con una franja de color), tablas, etiquetas de color para la prioridad (Crítica, Alta, Media, Baja) y botones.',
      'El botón amarillo es la acción principal de la pantalla; el azul guarda los cambios.',
    ],
    screen: 'componentes',
  },
  {
    heading: 'Si una opción todavía no está lista',
    paragraphs: ['El sistema se construye por etapas. Si entras a una opción que todavía no existe, verás en qué etapa (sprint) llega.'],
    screen: 'pendiente',
  },
]

/** Un manual por rol: qué hará esa persona en el sistema y cuándo estará disponible. */
export const ROLES = [
  {
    file: 'Manual-Superadministrador',
    name: 'Superadministrador',
    intro: 'Administra toda la instalación: crea organizaciones, revisa la actividad y los respaldos.',
    coming: [
      ['Crear organizaciones e invitar a su administrador', 'S1'],
      ['Ver usuarios y actividad de toda la plataforma', 'S1 y S9'],
      ['Registrar los ejecutores de escaneo (runners)', 'S4'],
      ['Copias de seguridad y aviso de caída', 'S5'],
    ],
  },
  {
    file: 'Manual-Administrador',
    name: 'Administrador de la organización',
    intro: 'Configura su organización: usuarios, roles, apariencia, correo y seguridad de acceso.',
    coming: [
      ['Invitar usuarios y asignar roles', 'S1'],
      ['Cambiar logo, colores, nombres del menú y módulos', 'S1'],
      ['Seguridad de acceso y segundo factor', 'S1'],
      ['Seguridad y entrega (plazos, qué bloquea Producción)', 'S5'],
    ],
  },
  {
    file: 'Manual-Lider-de-proyecto',
    name: 'Líder de proyecto',
    intro: 'Dirige sus proyectos: equipo, sprints, versiones y entregas.',
    coming: [
      ['Crear proyectos desde plantillas y trabajar incidencias', 'S2'],
      ['Conectar GitHub y ver despliegues por ambiente', 'S3'],
      ['Entrega con el Estándar mínimo y semáforo', 'S5'],
    ],
  },
  {
    file: 'Manual-Desarrollador',
    name: 'Desarrollador',
    intro: 'Trabaja sus incidencias y corrige los hallazgos de seguridad que le asignan.',
    coming: [
      ['Mi trabajo, tablero e incidencias', 'S2'],
      ['Commits, PR y CI del proyecto', 'S3'],
      ['Atender hallazgos con plazo', 'S5'],
    ],
  },
  {
    file: 'Manual-QA-y-Revision',
    name: 'QA y Área de revisión',
    intro: 'Prueba las versiones y verifica cada punto del Estándar mínimo antes de pasar a Producción.',
    coming: [
      ['Lanzar escaneos y revisar resultados', 'S4'],
      ['Verificar la entrega punto por punto y semáforo de entregas', 'S5'],
    ],
  },
  {
    file: 'Manual-Auditor',
    name: 'Auditor y Revisor de auditoría',
    intro: 'Ejecuta auditorías con normas, evalúa controles y emite el informe con QR.',
    coming: [['Auditorías, controles, informe con QR y portal del cliente', 'S11']],
  },
  {
    file: 'Manual-Cliente',
    name: 'Cliente y Cliente auditado',
    intro: 'Sigue el avance de su proyecto y, si contrató auditoría, ve sus informes en el portal.',
    coming: [
      ['Ver el avance de su proyecto', 'S2'],
      ['Portal del cliente con informes y hallazgos abiertos', 'S11'],
    ],
  },
]
