/**
 * Contenido del manual de uso por rol. Se actualiza en cada sprint: cada pantalla nueva
 * agrega su sección (con la ruta para la captura) al capítulo común o al del rol que la usa.
 */

export const VERSION = 'S1 · Acceso, organizaciones, usuarios y roles'

/**
 * Capturas que se toman en cada ejecución. `as` es la persona de demostración con la que se
 * ingresa (sin `as` = sin sesión). `prepare` deja la pantalla lista antes de la foto.
 */
export const SCREENS = {
  ingresar: { path: '/ingresar', title: 'Ingresar' },
  segundoFactorIngreso: { path: '/ingresar', title: 'Segundo factor al ingresar', prepare: 'mfaStep' },
  recuperar: { path: '/recuperar', title: 'Recuperar contraseña' },
  inicio: { path: '/', title: 'Inicio', as: 'usuario' },
  menuCuenta: { path: '/', title: 'Menú de la cuenta', as: 'usuario', prepare: 'userMenu' },
  miCuenta: { path: '/mi-cuenta', title: 'Mi cuenta', as: 'usuario' },
  segundoFactor: { path: '/mi-cuenta/segundo-factor', title: 'Segundo factor', as: 'usuario' },
  usuarios: { path: '/configuracion/usuarios', title: 'Configuración · Usuarios', as: 'superadmin' },
  invitar: { path: '/configuracion/usuarios', title: 'Invitar usuario', as: 'superadmin', prepare: 'inviteModal' },
  roles: { path: '/configuracion/roles', title: 'Roles y permisos', as: 'superadmin' },
  general: { path: '/configuracion/general', title: 'Configuración · General', as: 'superadmin' },
  apariencia: { path: '/configuracion/organizacion', title: 'Organización y apariencia', as: 'superadmin' },
  acceso: { path: '/configuracion/acceso', title: 'Seguridad de acceso', as: 'superadmin' },
  correo: { path: '/configuracion/correo', title: 'Correo (SMTP)', as: 'superadmin' },
  bitacora: { path: '/configuracion/auditoria', title: 'Auditoría (bitácora)', as: 'superadmin' },
  plataformaOrgs: { path: '/plataforma/organizaciones', title: 'Plataforma · Organizaciones', as: 'superadmin' },
  plataformaUsuarios: { path: '/plataforma/usuarios', title: 'Plataforma · Usuarios', as: 'superadmin' },
  marcaAndina: { path: '/', title: 'Otra organización con su propia marca', as: 'adminAndina' },
}

const P = (heading, paragraphs, screen) => ({ heading, paragraphs, screen })

/** Capítulo que reciben todos los roles. */
export const COMMON = [
  P('Ingresar', [
    'Entra con tu correo y tu contraseña. Si tu organización lo pide, después te pedirá un código.',
    'Si te equivocas varias veces seguidas, el ingreso con ese correo se bloquea unos minutos. El mensaje nunca dice si el correo tiene cuenta: así nadie puede averiguar quién usa el sistema.',
  ], 'ingresar'),
  P('El código de tu celular (segundo factor)', [
    'Si activaste el segundo factor, después de la contraseña escribe el código de 6 dígitos que muestra tu app autenticadora (Google Authenticator, Microsoft Authenticator u otra).',
    'Si perdiste el celular, usa uno de tus códigos de recuperación. Cada uno sirve una sola vez.',
    'A veces, si antes falló un ingreso, el sistema envía un código a tu correo en lugar de pedir el de la app.',
  ], 'segundoFactorIngreso'),
  P('Olvidé mi contraseña', [
    'En «¿Olvidaste tu contraseña?» escribe tu correo. Si tiene cuenta, te llega un enlace que vale 60 minutos para crear una contraseña nueva.',
    'La contraseña debe tener al menos 12 caracteres. Una frase de varias palabras es fácil de recordar y difícil de adivinar. No se aceptan contraseñas comunes ni las que contienen tu nombre o tu correo.',
  ], 'recuperar'),
  P('Aceptar una invitación', [
    'Cuando te invitan, te llega un correo con el botón «Aceptar invitación». El enlace vale 72 horas y sirve una sola vez.',
    'Si no tienes cuenta, escribe tu nombre y elige tu contraseña. Si ya tienes cuenta en otra organización, solo confirma tu contraseña: no se crea otra cuenta.',
  ]),
  P('Cómo está organizada la pantalla', [
    'A la izquierda está el menú. Las opciones marcadas «NUEVO» son las de seguridad, entrega, auditorías y venta del SaaS. Solo ves las opciones que tu rol puede usar.',
    'Arriba están el buscador, la ayuda, las notificaciones y tu cuenta. En el celular, el menú se abre con el botón ☰.',
    'Los colores, el logo y el nombre del sistema dependen de tu organización. Si una opción todavía no existe, la pantalla dice en qué etapa (sprint) llega.',
  ], 'inicio'),
  P('Tu cuenta', [
    'Con el botón de tus iniciales (arriba a la derecha) entras a Mi cuenta, al segundo factor, a cambiar de organización (si estás en varias) o sales del sistema.',
  ], 'menuCuenta'),
  P('Mi cuenta: nombre, tema y contraseña', [
    'Cambia tu nombre y el tema (claro, oscuro o automático). Para cambiar tu contraseña escribe la actual y la nueva dos veces. Al cambiarla se cierran tus otras sesiones abiertas.',
  ], 'miCuenta'),
  P('Activar el segundo factor', [
    'En Mi cuenta · Segundo factor pulsa «Activar segundo factor», escanea el código QR con tu app y escribe el código que te muestra.',
    'Guarda los 8 códigos de recuperación en un lugar seguro (puedes descargarlos). No se vuelven a mostrar.',
    'Si tu rol lo exige (por ejemplo, administradores), el sistema te pedirá activarlo antes de dejarte continuar.',
  ], 'segundoFactor'),
]

const ADMIN = [
  P('Usuarios e invitaciones', [
    'En Configuración · Usuarios ves a las personas de tu organización, su rol, si usan segundo factor, si están bloqueadas y su último ingreso.',
    'Para cambiar el rol de alguien elígelo en la lista. Con «Suspender» la persona deja de entrar a tu organización sin borrar nada. No puedes cambiar tu propio rol, y siempre debe quedar al menos un Administrador.',
  ], 'usuarios'),
  P('Invitar a una persona', [
    'Pulsa «+ Invitar usuario», escribe su correo y elige su rol en la organización: Administrador, Área de revisión o Usuario. El rol dentro de cada proyecto se asigna en el proyecto.',
    'Las invitaciones pendientes se pueden reenviar (sale un enlace nuevo) o anular.',
  ], 'invitar'),
  P('Roles y permisos', [
    'Hay dos niveles. Los roles de la organización dicen qué puede hacer alguien en toda la organización. Los roles de proyecto dicen qué puede hacer dentro de cada proyecto donde participa.',
    'Marca o desmarca los permisos de cada rol; el cambio se guarda al momento y queda en la bitácora. El rol Administrador siempre tiene todos los permisos. Con «Nuevo rol» creas roles propios.',
  ], 'roles'),
  P('Datos de la organización', ['En Configuración · General están el nombre, el RUC, la URL pública y la zona horaria.'], 'general'),
  P('Apariencia, etiquetas y módulos', [
    'Elige el nombre visible, los colores, el tema, el texto de la pantalla de ingreso, el pie de página, el logo y el favicon. Si el color principal no deja leer bien el texto blanco, el sistema lo oscurece un poco.',
    'En Etiquetas puedes cambiar cómo se llaman los menús (por ejemplo, «Expedientes» en lugar de «Proyectos»). En Módulos apagas lo que tu organización no usa; los datos se conservan.',
  ], 'apariencia'),
  P('Seguridad de acceso', [
    'Define el largo mínimo de contraseña (al menos 12), si vence, cuántos intentos se permiten antes de bloquear y por cuántos minutos, cuándo se envía un código por correo y para quién es obligatorio el segundo factor.',
  ], 'acceso'),
  P('Correo', [
    'Por defecto los avisos salen del correo de la plataforma. Si quieres que salgan de tu propio correo, elige «Servidor SMTP propio» y prueba con «Enviar correo de prueba». La contraseña del correo se guarda cifrada y no se vuelve a mostrar.',
  ], 'correo'),
  P('Bitácora', ['En Configuración · Auditoría queda registrado quién hizo qué, cuándo y con qué valores antes y después. Nadie puede modificarla ni borrarla.'], 'bitacora'),
]

/** Un manual por rol: el capítulo común, lo propio del rol y lo que llega en los próximos sprints. */
export const ROLES = [
  {
    file: 'Manual-Superadministrador',
    name: 'Superadministrador',
    intro: 'Administra toda la instalación: crea organizaciones, invita a su primer administrador y revisa a las personas de todas las organizaciones. Siempre usa segundo factor.',
    sections: [
      P('Organizaciones', [
        'En Plataforma · Organizaciones ves la organización interna, los clientes SaaS y las instalaciones dedicadas.',
        'Con «+ Nueva organización» escribe el nombre, el tipo y el correo de su administrador: le llega la invitación. «Suspender» corta el ingreso de toda la organización sin borrar sus datos.',
      ], 'plataformaOrgs'),
      P('Usuarios de la plataforma', ['Busca a cualquier persona por nombre o correo. Puedes desbloquear una cuenta bloqueada por intentos, suspenderla o reactivarla.'], 'plataformaUsuarios'),
      P('Cada organización con su marca', ['Cada organización ve su propio nombre, logo y colores. Esta es Comercial Andina con los suyos.'], 'marcaAndina'),
      P('El primer superadministrador', ['Lo crea el equipo técnico con un comando del servidor. Le llega un correo para crear su contraseña; nadie más la conoce.']),
      ...ADMIN,
    ],
    coming: [['Ver la actividad, los incidentes y la bitácora de toda la plataforma', 'S9'], ['Registrar los ejecutores de escaneo (runners)', 'S4'], ['Copias de seguridad y aviso de caída', 'S5']],
  },
  {
    file: 'Manual-Administrador',
    name: 'Administrador de la organización',
    intro: 'Configura su organización: usuarios, roles, apariencia, correo y seguridad de acceso. Por defecto debe usar segundo factor.',
    sections: ADMIN,
    coming: [['Tipos de incidencia y plantillas de proyecto', 'S2'], ['Seguridad y entrega (plazos, qué bloquea Producción)', 'S5']],
  },
  {
    file: 'Manual-Lider-de-proyecto',
    name: 'Líder de proyecto',
    intro: 'Dirige sus proyectos: equipo, sprints, versiones y entregas. En la organización suele tener el rol Usuario; en sus proyectos, el rol Líder de proyecto.',
    sections: [],
    coming: [['Crear proyectos desde plantillas y trabajar incidencias', 'S2'], ['Conectar GitHub y ver despliegues por ambiente', 'S3'], ['Entrega con el Estándar mínimo y semáforo', 'S5']],
  },
  {
    file: 'Manual-Desarrollador',
    name: 'Desarrollador',
    intro: 'Trabaja sus incidencias y corrige los hallazgos de seguridad que le asignan.',
    sections: [],
    coming: [['Mi trabajo, tablero e incidencias', 'S2'], ['Commits, PR y CI del proyecto', 'S3'], ['Atender hallazgos con plazo', 'S5']],
  },
  {
    file: 'Manual-QA-y-Revision',
    name: 'QA y Área de revisión',
    intro: 'Prueba las versiones y verifica cada punto del Estándar mínimo antes de pasar a Producción. El Área de revisión ve todos los proyectos de la organización y la bitácora.',
    sections: [P('Bitácora', ['El Área de revisión puede consultar la bitácora de la organización en Configuración · Auditoría.'], 'bitacora')],
    coming: [['Lanzar escaneos y revisar resultados', 'S4'], ['Verificar la entrega punto por punto y semáforo de entregas', 'S5']],
  },
  {
    file: 'Manual-Auditor',
    name: 'Auditor y Revisor de auditoría',
    intro: 'Ejecuta auditorías con normas, evalúa controles y emite el informe con QR. Son roles de proyecto: se asignan en cada proyecto auditado.',
    sections: [],
    coming: [['Auditorías, controles, informe con QR y portal del cliente', 'S11']],
  },
  {
    file: 'Manual-Cliente',
    name: 'Cliente y Cliente auditado',
    intro: 'Sigue el avance de su proyecto y, si contrató auditoría, ve sus informes en el portal.',
    sections: [],
    coming: [['Ver el avance de su proyecto', 'S2'], ['Portal del cliente con informes y hallazgos abiertos', 'S11']],
  },
]
