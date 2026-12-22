/**
 * Contenido del manual de uso por rol. Se actualiza en cada sprint: cada pantalla nueva
 * agrega su sección (con la ruta para la captura) al capítulo común o al del rol que la usa.
 */

export const VERSION = 'S51 · Uso interno, con la revisión de servidores por SSH, la carta de autorización opcional y la revisión con IA de proyectos grandes (18/12/2026)'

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
  proyectos: { path: '/proyectos', title: 'Proyectos', as: 'lider', wait: 'Portal de Pagos PCL' },
  nuevoProyecto: { path: '/proyectos', title: 'Nuevo proyecto', as: 'lider', prepare: 'newProject' },
  plantillas: { path: '/proyectos/plantillas', title: 'Plantillas propias', as: 'lider' },
  resumen: { path: '/proyectos/PCL/resumen', title: 'Resumen del proyecto', as: 'lider', wait: 'PCL Sprint 2' },
  backlog: { path: '/proyectos/PCL/backlog', title: 'Backlog y sprints', as: 'lider', wait: 'PCL-87' },
  tablero: { path: '/proyectos/PCL/tablero', title: 'Tablero', as: 'dev', wait: 'PCL-87' },
  lista: { path: '/proyectos/PCL/lista', title: 'Lista', as: 'dev', wait: 'PCL-87' },
  tabla: { path: '/proyectos/PCL/tabla', title: 'Tabla', as: 'lider', wait: 'PCL-87' },
  incidencia: { path: '/proyectos/PCL/incidencias/87', title: 'Ficha de la incidencia', as: 'dev', wait: 'Criterios de aceptación' },
  nuevaIncidencia: { path: '/proyectos/PCL/lista', title: 'Nueva incidencia', as: 'dev', prepare: 'newIssue' },
  equipo: { path: '/proyectos/PCL/equipo', title: 'Equipo del proyecto', as: 'lider', wait: 'Luis Paredes' },
  flujo: { path: '/proyectos/PCL/configuracion/flujo', title: 'Flujo de trabajo', as: 'lider', wait: 'Transiciones' },
  campos: { path: '/proyectos/PCL/configuracion/campos', title: 'Campos personalizados', as: 'lider' },
  miTrabajo: { path: '/mi-trabajo', title: 'Mi trabajo', as: 'dev', wait: 'PCL-87' },
  listaQa: { path: '/proyectos/PCL/lista', title: 'Lista para QA', as: 'qa', wait: 'PCL-85' },
  tipos: { path: '/configuracion/tipos', title: 'Tipos de incidencia', as: 'superadmin', wait: 'Tipos disponibles' },
  versiones: { path: '/proyectos/PCL/versiones', title: 'Versiones', as: 'lider', wait: 'Liberada' },
  codigo: { path: '/proyectos/PCL/codigo', title: 'Código (GitHub) · Evaluación', as: 'lider', wait: 'Pull requests recientes' },
  codigoPr: { path: '/proyectos/PCL/codigo/pr', title: 'Pull requests', as: 'dev', wait: '#212' },
  codigoCi: { path: '/proyectos/PCL/codigo/ci', title: 'CI / Builds', as: 'dev', wait: '#481' },
  conexion: { path: '/proyectos/PCL/codigo/conexion', title: 'Conexión con GitHub', as: 'lider', wait: 'Automatismos' },
  ciclo: { path: '/proyectos/PCL/ciclo', title: 'Ciclo de vida del proyecto', as: 'lider', wait: 'Liberación y despliegue' },
  cicloQa: { path: '/proyectos/PCL/ciclo', title: 'Puertas del ciclo de vida', as: 'qa', wait: 'Liberación y despliegue' },
  entornos: { path: '/proyectos/PCL/ciclo/entornos', title: 'Entornos y despliegues', as: 'lider', wait: 'Historial de despliegues' },
  trazabilidad: { path: '/proyectos/PCL/ciclo/trazabilidad', title: 'Trazabilidad', as: 'lider', wait: 'Consulta de pagos' },
  orquestacion: { path: '/proyectos/PCL/ciclo/orquestacion', title: 'Orquestación', as: 'lider', wait: 'Fases y puertas' },
  integraciones: { path: '/proyectos/PCL/configuracion/integraciones', title: 'Integraciones', as: 'lider', wait: 'Runner de escaneo' },
  cicloGeneral: { path: '/ciclo-de-vida', title: 'Ciclo de vida de todos los proyectos', as: 'revision', wait: 'Portal de Pagos PCL' },
  seguridad: { path: '/proyectos/PCL/seguridad', title: 'Seguridad del proyecto', as: 'lider', wait: 'Hallazgos abiertos por prioridad' },
  activos: { path: '/proyectos/PCL/seguridad/activos', title: 'Activos', as: 'lider', wait: 'pcl/portal-pagos' },
  escaneos: { path: '/proyectos/PCL/seguridad/escaneos', title: 'Perfiles y escaneos', as: 'lider', wait: 'Historial de escaneos' },
  escaneosDev: { path: '/proyectos/PCL/seguridad/escaneos', title: 'Escaneos del proyecto', as: 'dev', wait: 'Historial de escaneos' },
  conectarCi: { path: '/proyectos/PCL/seguridad/ci', title: 'Conectar CI', as: 'lider', wait: 'Copia la plantilla' },
  seguridadQa: { path: '/proyectos/PCL/seguridad', title: 'Seguridad para QA', as: 'qa', wait: 'Hallazgos abiertos por prioridad' },
  runners: { path: '/plataforma/runners', title: 'Plataforma · Runners', as: 'superadmin', wait: 'Runners' },
  integracionesExternas: { path: '/configuracion/integraciones', title: 'Integraciones externas', as: 'superadmin', wait: 'Modo sin internet' },
  inicioLider: { path: '/', title: 'Dashboard con tendencia y «Requiere atención»', as: 'lider', wait: 'Tendencia del periodo' },
  notificaciones: { path: '/notificaciones', title: 'Notificaciones', as: 'lider', wait: 'Notificaciones' },
  ayuda: { path: '/ayuda', title: 'Centro de ayuda', as: 'usuario', wait: 'Centro de ayuda' },
  hallazgos: { path: '/proyectos/PCL/seguridad/hallazgos', title: 'Hallazgos', as: 'lider', wait: 'Consulta SQL armada' },
  hallazgo: { path: '/proyectos/PCL/seguridad/hallazgos/6', title: 'Ficha del hallazgo', as: 'lider', wait: 'Inyección SQL' },
  hallazgosDev: { path: '/proyectos/PCL/seguridad/hallazgos?sla=vencidos', title: 'Hallazgos con plazo vencido', as: 'dev', wait: 'Stripe' },
  entrega: { path: '/proyectos/PCL/entrega', title: 'Entrega · Estándar mínimo', as: 'lider', wait: 'Funcionamiento' },
  entregaQa: { path: '/proyectos/PCL/entrega', title: 'Verificar la entrega', as: 'qa', wait: 'Funcionamiento' },
  semaforo: { path: '/estandar-entrega', title: 'Estándar de entrega', as: 'revision', wait: 'CRM - Saas' },
  configSeguridad: { path: '/configuracion/seguridad', title: 'Seguridad y entrega', as: 'superadmin', wait: 'Plazos de corrección' },
  gantt: { path: '/proyectos/PCL/gantt', title: 'Cronograma (Gantt)', as: 'lider', wait: 'Fin planificado' },
  dependencias: { path: '/proyectos/PCL/dependencias', title: 'Dependencias', as: 'lider', wait: 'PCL-94' },
  riesgos: { path: '/proyectos/PCL/riesgos', title: 'Riesgos', as: 'lider', wait: 'Proveedor de pagos' },
  cargaProyecto: { path: '/proyectos/PCL/carga', title: 'Carga del sprint', as: 'lider', wait: 'Luis' },
  calendario: { path: '/proyectos/PCL/calendario', title: 'Calendario del proyecto', as: 'dev', wait: 'Agenda' },
  hojaDeRuta: { path: '/hoja-de-ruta', title: 'Hoja de ruta', as: 'lider', wait: 'Portal de Pagos PCL' },
  objetivos: { path: '/objetivos', title: 'Objetivos', as: 'lider', wait: 'Entregar sin observaciones' },
  portafolios: { path: '/portafolios', title: 'Portafolios', as: 'lider', wait: 'SaaS propios' },
  tiempo: { path: '/tiempo', title: 'Tiempo', as: 'dev', wait: 'Registrar' },
  cargaTrabajo: { path: '/carga-de-trabajo', title: 'Carga de trabajo', as: 'lider', wait: 'Luis' },
  archivos: { path: '/proyectos/PCL/archivos', title: 'Archivos', as: 'lider', wait: 'pagos-flujo.pdf' },
  documentacion: { path: '/proyectos/PCL/documentacion', title: 'Documentación', as: 'lider', wait: 'Manual de despliegue' },
  formularios: { path: '/proyectos/PCL/formularios', title: 'Formularios', as: 'lider', wait: 'Reporte de errores del portal' },
  importar: { path: '/proyectos/PCL/importar', title: 'Importar incidencias', as: 'lider', wait: 'plantilla' },
  cartera: { path: '/cartera', title: 'Cartera', as: 'lider', wait: 'Avance del kit' },
  correccionesIa: { path: '/proyectos/CRM/seguridad/correcciones', title: 'Correcciones con IA', as: 'lider', wait: 'Límites: 5 archivos' },
  operacion: { path: '/plataforma/operacion', title: 'Operación', as: 'superadmin', wait: 'Tareas de IA a la vez' },
  perfilesIa: { path: '/perfiles-ia', title: 'Perfiles de evaluación', as: 'lider', wait: 'Auditoría' },
  programacionIa: { path: '/proyectos/CRM/verificacion-ia?tab=perfiles', title: 'Perfiles y programación', as: 'lider', wait: 'Perfiles y programación' },
  consultas: { path: '/', title: 'Consultas', as: 'dev', wait: 'Mis incidencias abiertas', prepare: 'helpDrawer' },
  consumoIa: { path: '/configuracion/asistente-ia', title: 'Consumo de IA por proyecto', as: 'superadmin', wait: 'Consumo por proyecto', prepare: 'usageCard' },
  avanceKit: { path: '/proyectos/CRM/verificacion-ia?tab=kit', title: 'Avance del kit con IA', as: 'lider', wait: 'Calcular costo', prepare: 'kitResult' },
  importarKit: { path: '/proyectos/PCL/importar-kit', title: 'Importar kit', as: 'lider', wait: 'Subir el CSV del kit', prepare: 'kitPreview' },
  equipos: { path: '/equipos', title: 'Equipos', as: 'lider', wait: 'Desarrollo SaaS' },
  archivosDev: { path: '/proyectos/PCL/archivos', title: 'Archivos del proyecto', as: 'dev', wait: 'pagos-flujo.pdf' },
  automatizacion: { path: '/proyectos/PCL/configuracion/automatizacion', title: 'Automatización', as: 'lider', wait: 'Asignar bugs críticos' },
  recordatorios: { path: '/configuracion/recordatorios', title: 'Recordatorios', as: 'superadmin', wait: 'Recordatorios' },
  plantillasCorreo: { path: '/configuracion/plantillas-correo', title: 'Plantillas de correo', as: 'superadmin', wait: 'Invitación' },
  filtros: { path: '/filtros', title: 'Filtros', as: 'lider', wait: 'PCL-87' },
  papelera: { path: '/papelera', title: 'Papelera', as: 'lider', wait: 'Pruebas de carga v0' },
  busqueda: { path: '/buscar?q=pagos', title: 'Búsqueda', as: 'lider', wait: 'PCL-87' },
  reportes: { path: '/reportes', title: 'Reportes', as: 'lider', wait: 'Avance de proyectos' },
  reporteDetalle: { path: '/reportes/avance', title: 'Detalle de un reporte', as: 'lider', wait: 'Portal de Pagos PCL' },
  dashboards: { path: '/dashboards', title: 'Mi dashboard', as: 'lider', wait: 'Mi dashboard' },
  informes: { path: '/proyectos/PCL/informes', title: 'Informes del proyecto', as: 'lider', wait: 'Velocidad' },
  componentes: { path: '/proyectos/PCL/seguridad/componentes', title: 'Componentes y licencias', as: 'lider', wait: 'axios' },
  actividadPlataforma: { path: '/plataforma/actividad', title: 'Plataforma · Actividad', as: 'superadmin', wait: 'Comercial Andina' },
  incidentes: { path: '/plataforma/incidentes', title: 'Plataforma · Incidentes', as: 'superadmin', wait: 'Bloquear' },
  auditoriaGlobal: { path: '/plataforma/auditoria', title: 'Plataforma · Auditoría global', as: 'superadmin', wait: 'Auditoría global' },
  auditorias: { path: '/auditorias', title: 'Auditorías', as: 'auditor', wait: 'AUD-2026-007' },
  normas: { path: '/auditorias?vista=normas', title: 'Catálogo de normas', as: 'auditor', wait: 'ASVS' },
  audAlcance: { path: '/auditorias/4/alcance', title: 'Alcance de la auditoría', as: 'auditor', wait: 'Seguridad Portal de Pagos 2.4' },
  audControles: { path: '/auditorias/4/controles', title: 'Evaluar controles', as: 'auditor', wait: 'Seguridad Portal de Pagos 2.4' },
  audPentest: { path: '/auditorias/4/pentest', title: 'Pentest manual', as: 'auditor', wait: 'IDOR' },
  audHallazgos: { path: '/auditorias/4/hallazgos', title: 'Hallazgos del informe', as: 'auditor', wait: 'IDOR' },
  audInforme: { path: '/auditorias/3/informe', title: 'Informe emitido', as: 'revisor', wait: 'SHA-256' },
  portal: { path: '/portal', title: 'Portal del cliente', as: 'clienteAuditado', wait: 'Intranet de RR. HH.' },
  riesgoIa: { path: '/proyectos/PCL/seguridad/riesgo-ia', title: 'Riesgo del código hecho con IA', as: 'lider', wait: 'Índice' },
  proveedores: { path: '/proveedores', title: 'Proveedores', as: 'revision', wait: 'DevSur SAC' },
  asistenteIa: { path: '/configuracion/asistente-ia', title: 'Inteligencia artificial', as: 'superadmin', wait: 'Qué se envía' },
  accesoSsh: { path: '/proyectos/PCL/seguridad/activos', title: 'Acceso SSH de un servidor', as: 'lider', wait: 'pcl/portal-pagos', prepare: 'sshAccess' },
  otrasIa: { path: '/configuracion/asistente-ia', title: 'Agregar otras IA', as: 'superadmin', wait: 'Qué se envía', prepare: 'addReviewer' },
  cobertura: { path: '/proyectos/PCL/seguridad/cobertura', title: 'Cobertura ampliada', as: 'lider', wait: 'OWASP API Security Top 10' },
  modeloAmenazas: { path: '/proyectos/PCL/modelo-amenazas', title: 'Modelo de amenazas', as: 'lider', wait: 'Suplantar a un cliente' },
  copias: { path: '/plataforma/copias', title: 'Plataforma · Copias de seguridad', as: 'superadmin', wait: 'Copias' },
  // S14 · Venta del SaaS (el registro público se captura sin sesión; de fábrica está cerrado).
  registro: { path: '/registro', title: 'Registro y prueba gratuita' },
  planPagos: { path: '/plan-y-pagos', title: 'Plan, pagos y cuenta', as: 'adminAndina', wait: 'Profesional' },
  negocio: { path: '/plataforma/negocio', title: 'Plataforma · Negocio y planes', as: 'superadmin', wait: 'Moda Lima SAC' },
  cobros: { path: '/plataforma/cobros', title: 'Plataforma · Cobros y facturación', as: 'superadmin', wait: 'Activar facturación electrónica' },
  correoPlataforma: { path: '/plataforma/correo', title: 'Plataforma · Correo', as: 'superadmin', wait: 'Llenar con Elastic Email' },
  plataformaGeneral: { path: '/plataforma/general', title: 'Plataforma · General (modo de la instalación)', as: 'superadmin', wait: 'Modo actual' },
  // S26 a S35 · Control de entregas, cronograma, apps con IA y errores recurrentes.
  entregasOrg: { path: '/entregas', title: 'Entregas (expedientes de todos los proyectos)', as: 'lider', wait: 'Expedientes' },
  entregasProyecto: { path: '/proyectos/PCL/entregas', title: 'Expedientes de entrega del proyecto', as: 'lider', wait: 'Política de entregas' },
  pruebas: { path: '/proyectos/PCL/pruebas', title: 'Pruebas del proyecto', as: 'lider', wait: 'Pruebas' },
  // S37 · Verificación con IA (la demo trae una corrida de ejemplo ya terminada y la abre).
  verificacionIa: { path: '/proyectos/PCL/verificacion-ia?tab=avance', title: 'Verificación con IA', as: 'lider', wait: 'Verificar avance', prepare: 'openVerification' },
  proyectoGrande: { path: '/proyectos/PCL/verificacion-ia', title: 'Revisar con IA un proyecto grande', as: 'lider', wait: 'Cómo revisar', prepare: 'bigProject' },
  calidad: { path: '/calidad', title: 'Centro de calidad', as: 'lider', wait: 'Lo mío' },
  matriz: { path: '/proyectos/PCL/seguridad/matriz', title: 'Matriz de controles para pentest', as: 'lider', wait: 'Matriz de controles' },
  appsIa: { path: '/proyectos/PCL/seguridad/ia', title: 'Seguridad de apps con IA', as: 'lider', wait: 'Casos base de GestivaPro' },
  errores: { path: '/errores-recurrentes', title: 'Errores recurrentes', as: 'lider', wait: 'Biblioteca' },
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
    'A la izquierda está el menú. Solo ves las opciones que tu rol puede usar.',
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
  P('Notificaciones', [
    'La campana de arriba muestra cuántos avisos tienes sin leer: hallazgos críticos, plazos de corrección por vencer, entregas en rojo, entregas forzadas y avisos de tu cuenta.',
    'Lo urgente (un hallazgo crítico nuevo, tu cuenta bloqueada, un ingreso desde un equipo nuevo) también llega por correo al momento; lo demás llega en un resumen a las 8:00. En Notificaciones eliges qué tipos no quieres por correo; los avisos de tu cuenta no se pueden apagar.',
  ], 'notificaciones'),
  P('Consultas', [
    'El botón «Consultas» de la barra superior resuelve dudas en tres niveles. Escribe tu duda y pulsa «Buscar en la ayuda»: salen los 3 artículos del Centro de ayuda que más se parecen, aunque la IA esté apagada.',
    'Si la organización activó la IA del asistente, «Preguntar a la ayuda» responde solo con esos artículos, en pasos, y dice de qué artículo sale; si no está en la ayuda, lo dice. Nunca hace acciones por ti.',
    'También puedes preguntar por tus proyectos: «¿cuánto avance tiene BoticaPro?», «¿qué le falta a ENT-04?» o «¿qué proyecto lleva más días sin commits?». Responde con los datos de la Cartera que tú ya ves y con el enlace a la pantalla de cada cifra. Si preguntas por un proyecto que no ves, te dice que no tienes acceso; si le pides aprobar o cambiar algo, te dice dónde hacerlo tú.',
    '«Preguntar a una persona» envía tu duda a los responsables de consultas (de fábrica, los administradores). Te avisan por la campana y por correo cuando responden, y en «Mis consultas» ves la respuesta y puedes repreguntar.',
  ], 'consultas'),
  P('Centro de ayuda', [
    'El botón «?» de cada pantalla abre el artículo que la explica. En el Centro de ayuda también puedes buscar: cada artículo dice qué hacer paso a paso y qué revisar si algo falla.',
  ], 'ayuda'),
]

const WORK = [
  P('Mi trabajo', ['En Mi trabajo ves tus incidencias abiertas de todos tus proyectos, de la que vence antes a la que vence después. Las vencidas se marcan en rojo.'], 'miTrabajo'),
  P('Proyectos', ['En Proyectos ves los proyectos en los que participas (y los visibles para toda la organización), con su avance. Un proyecto privado no aparece para quien no es parte de él.'], 'proyectos'),
  P('El tablero', [
    'Cada columna es un estado. Arrastra una tarjeta a otra columna para moverla (en el celular, mantén el dedo sobre la tarjeta; con el teclado, usa espacio y las flechas).',
    'Si el flujo no lo permite, aparece el motivo abajo y la tarjeta vuelve a su lugar. Por ejemplo: solo QA o el líder pasan a «Hecho», una columna llena no acepta más, o faltan marcar criterios de aceptación.',
  ], 'tablero'),
  P('Lista', ['La lista muestra todas las incidencias. La casilla «Hecha» la pasa al estado terminado (si el flujo lo permite).'], 'lista'),
  P('Crear una incidencia', [
    'Con «+ Nueva incidencia» eliges el tipo, el título, la prioridad, el responsable y, en Scrum, el sprint. Si el proyecto tiene campos obligatorios para ese tipo, aparecen en la misma ventana.',
    'Cada incidencia recibe una clave con la del proyecto y un número correlativo (por ejemplo PCL-87). El número no se repite aunque se borre una incidencia.',
  ], 'nuevaIncidencia'),
  P('La ficha de la incidencia', [
    'A la izquierda, la descripción y los criterios de aceptación; abajo, los comentarios, las subtareas y la actividad. A la derecha, los detalles: estado, tipo, prioridad, responsable, sprint, puntos, vencimiento, etiquetas y campos.',
    'La descripción y los comentarios aceptan formato sencillo: negrita con dos asteriscos, listas con guion y código entre comillas invertidas. El sistema no ejecuta HTML ni scripts escritos en el texto.',
    'Con «Clonar» se crea una copia; «Enviar a la papelera» la retira sin borrarla. El registro de horas llega en S6.',
  ], 'incidencia'),
]

const LEAD = [
  P('Crear un proyecto', [
    'Con «+ Nuevo proyecto» escribe el nombre y la clave (de 2 a 10 letras; no se cambia después), elige la plantilla (Scrum, Kanban, Cascada o una propia), el ciclo de vida y la visibilidad.',
    'Privado: solo los integrantes lo ven. Organización: todos los de tu organización lo ven, pero solo los integrantes lo cambian. Nadie fuera de tu organización lo ve nunca.',
  ], 'nuevoProyecto'),
  P('Resumen del proyecto', ['El resumen muestra el avance, lo que está en curso, lo abierto, lo atrasado y el sprint activo. Los hallazgos de seguridad y la próxima entrega se suman en S4 y S5.'], 'resumen'),
  P('Backlog y sprints', [
    'Ordena el backlog arrastrando con el asa de puntos. Con el selector «Sprint» de cada fila mueves una incidencia a un sprint o la devuelves al backlog.',
    'Crea sprints, inicia uno (solo puede haber uno activo; dura lo que diga la configuración) y ciérralo: lo que no terminó pasa al backlog o al siguiente sprint.',
  ], 'backlog'),
  P('Tabla', ['La tabla permite editar en la misma fila el título, el tipo, la prioridad, el responsable, los puntos, el vencimiento y el estado. Con «Columnas» eliges qué ver y con «Exportar» bajas un archivo para Excel.', 'Marca varias filas para cambiarlas en lote: asignar, mover de sprint, cambiar el estado o agregar una etiqueta. Antes de aplicar ves cuántas cambian; se aplican las mismas reglas de la ficha y las que no se pudieron cambiar se informan.'], 'tabla'),
  P('Equipo', [
    'Con «+ Invitar al proyecto» escribe el correo y el rol en el proyecto. Si la persona ya está en tu organización, entra al momento; si no, le llega una invitación y queda en el proyecto al aceptarla.',
    'Puedes cambiar el rol de cada integrante o quitarlo. El líder no se puede quitar: primero elige otro líder en Configuración.',
  ], 'equipo'),
  P('Flujo de trabajo', [
    'En Configuración · Flujo de trabajo defines los estados, su categoría (pendiente, en curso, terminado), el límite de tarjetas por columna y qué roles pueden mover a cada estado.',
    'En Transiciones agregas reglas: «Requiere aprobación» (solo quien tiene el permiso Aprobar) y «Criterios cumplidos» (no se cierra sin marcar los criterios de aceptación).',
  ], 'flujo'),
  P('Campos personalizados', ['Agrega campos de texto, número, fecha, lista o casilla, para todos los tipos o solo algunos, y márcalos como obligatorios si hace falta.'], 'campos'),
  P('Plantillas propias', ['Guarda un proyecto como plantilla (con o sin sus incidencias) y úsala para crear otros iguales.'], 'plantillas'),
]

/** S3: lo que ve quien trabaja el código (desarrollo y QA). */
const CODE_WORK = [
  P('Código (GitHub)', [
    'En Código ves los pull requests, los commits de la rama principal, las ejecuciones del CI y los releases del repositorio del proyecto. Del código solo se guardan datos (título, autor, fecha, tamaño, resultado), nunca los archivos.',
    'Para que un commit o un PR aparezca en una incidencia, escribe su clave (por ejemplo PCL-87) en el nombre de la rama, en el mensaje del commit o en el título del PR. En la ficha de la incidencia aparece en «Rama y PR».',
    'Los datos se leen de GitHub cada 5 minutos; con «Sincronizar ahora» se leen al momento.',
  ], 'codigoPr'),
  P('CI / Builds', ['Cada ejecución de GitHub Actions con su rama, sus pasos, el resultado y cuánto duró. El paso de seguridad llega en S4.'], 'codigoCi'),
  P('Versión y requisito de una incidencia', [
    'En los detalles de la incidencia eliges a qué versión pertenece y qué requisito cubre. Los requisitos son incidencias de tipo «Requisito».',
  ], 'incidencia'),
]

/** S3: lo que maneja el líder. */
const CODE_LEAD = [
  P('Conectar el repositorio', [
    'En Código · Conexión escribe el repositorio (dueño/nombre) y pega un token de GitHub «fine-grained» que solo vea ese repositorio. Antes de guardar, el sistema prueba el token. Se guarda cifrado: después solo se muestran sus últimos 4 caracteres.',
    'Automatismos (apagados de fábrica): crear la rama al mover una incidencia a «En progreso», moverla al abrir un PR y moverla al fusionarlo. Respetan las reglas del flujo: si un paso requiere aprobación o criterios, no se salta y queda anotado en la actividad.',
    'El aviso instantáneo de GitHub (webhook) necesita una dirección pública; se activa cuando haya dominio. Mientras tanto basta la lectura cada 5 minutos.',
  ], 'conexion'),
  P('Evaluación (métricas DORA)', [
    'Frecuencia de despliegue, tiempo de cambio (del commit a Producción), fallos de cambio (despliegues marcados como fallidos o revertidos) y PR grandes fusionados sin revisión. Se calculan con los últimos 30 días; si no hay datos, lo dice.',
  ], 'codigo'),
  P('Versiones', [
    'Crea versiones con su fecha de entrega y cámbiales el estado: Planificada, En curso, Liberada o Cancelada. Un release de GitHub (v2.3.0) se enlaza solo con la versión 2.3.',
    'En S5, para liberar se exigirá el Estándar mínimo completo.',
  ], 'versiones'),
  P('Entornos y despliegues', [
    'GestivaPro anota qué versión está en cada entorno; no instala nada. Con «Registrar despliegue» eliges entorno y versión, y puedes indicar el commit y la huella SHA-256 del paquete.',
    'Producción pide el permiso «Desplegar a Producción» y el código de tu segundo factor. Cada registro queda firmado: no se puede borrar ni cambiar; solo su estado (fallido o revertido).',
  ], 'entornos'),
  P('Fases y puertas', [
    'Cada proyecto tiene las fases de su modelo (Ágil, Cascada, DevOps o Híbrido). Una fase avanza cuando sus puertas cumplen: las manuales las aprueba alguien con «Aprobar»; las automáticas las revisa el sistema (CI en verde, despliegue en Staging, incidencias de la versión terminadas).',
    'Las puertas de seguridad se muestran desde ya, pero bloquean recién en S5.',
  ], 'ciclo'),
  P('Trazabilidad', ['Cada requisito con las incidencias que lo cubren, sus PR, cuántos criterios de aceptación están cumplidos y el entorno más avanzado donde está desplegado.'], 'trazabilidad'),
  P('Orquestación', ['Cambia el modelo (reinicia las fases), renombra, ordena, agrega o quita fases y puertas, y decide si una puerta que falla bloquea el avance.'], 'orquestacion'),
  P('Integraciones', [
    'En Configuración · Integraciones agregas webhooks de salida para avisar a otro sistema (formato genérico firmado o Slack) cuando se crea o mueve una incidencia, hay un despliegue, cambia una fase o se publica un release.',
    'Solo se aceptan direcciones https públicas, y con «Probar» envías un aviso de prueba.',
    'Cada aviso genérico lleva la hora (X-GestivaPro-Timestamp) y la firma (X-GestivaPro-Signature: HMAC-SHA256 de «hora.cuerpo» con el secreto). Quien lo recibe debe rechazar los avisos de más de 5 minutos. Si el destino falla, se intenta 3 veces en total. «Cambiar secreto» crea uno nuevo, se muestra una sola vez y el anterior deja de servir.',
  ], 'integraciones'),
]

/** S4: seguridad del proyecto. */
const SEC_LEAD = [
  P('Seguridad del proyecto', [
    'El resumen muestra los hallazgos abiertos por prioridad, cuántos están en el catálogo KEV (vulnerabilidades que ya se explotan), los plazos vencidos y el último escaneo de cada activo. Cada número lleva a la lista filtrada.',
    'La prioridad sube si la vulnerabilidad está en KEV, si su probabilidad de explotación (EPSS) es de 10 % o más, o si el activo es de criticidad Alta o Crítica. Cada hallazgo guarda el motivo.',
  ], 'seguridad'),
  P('Activos', [
    'Registra lo que se evalúa: el repositorio, las direcciones web, las imágenes de contenedor o un ZIP con el código de una entrega.',
    'La carta de autorización del dueño (PDF con su vigencia) se pide solo si tu organización la exige en Configuración › Seguridad y entrega. Si se exige, cuando vence, ZAP se deshabilita hasta que subas otra.',
    'Con carta o sin ella, ZAP pide verificar el dominio: con «Verificar dominio» ves un código para poner en un registro DNS TXT del mismo nombre o en el archivo /.well-known/gestivapro-verificacion.txt del sitio. Se vuelve a revisar cada 30 días y cada nombre se verifica aparte. Los sitios que ya estaban registrados tienen 30 días de plazo.',
    'Con «Sesión de ZAP» de un sitio, ZAP revisa también lo que está detrás del inicio de sesión: hasta 3 usuarios de prueba con roles distintos, cifrados. El runner prueba el inicio de sesión antes de usarlo y avisa si la sesión se perdió; en producción, con sesión solo se escanea en pasivo salvo que el líder autorice el activo por 24 horas.',
    'Solo se escanean sitios públicos: no se aceptan redes privadas, la propia máquina (localhost), CGNAT ni la metadata de la nube. Si un activo antiguo apunta a una dirección interna, aparece como «Dirección interna · No se escanea».',
  ], 'activos'),
  P('Revisar un servidor', [
    'Un servidor se registra con su nombre o su IP pública (sin https:// ni puerto). Desde fuera, el runner de servidores busca los puertos abiertos (naabu) y los servicios con vulnerabilidades conocidas (Nuclei): necesita «Verificar servidor» (y la carta del dueño si la organización la pide en Seguridad y entrega), y en el perfil eliges la intensidad, suave de fábrica o completa con la política de pruebas activas. Desde dentro, «Script del servidor» baja un script que se corre como root con el token del CI: Trivy revisa los paquetes del sistema y Lynis la configuración. De fábrica se revisa cada lunes a las 02:00.',
    'Lo más simple es revisarlo desde dentro por SSH: «Acceso SSH» guarda el usuario gestivapro (nunca root) con su llave o contraseña, cifrado; se confirma con tu código del segundo factor o, si no lo tienes, con tu contraseña de GestivaPro. «Probar conexión» abre la consola y muestra la huella del servidor para confirmarla; si después cambia, la revisión por SSH se detiene. En el servidor no se instala nada: Lynis se copia, corre sin privilegios y se borra.',
  ], 'accesoSsh'),
  P('Perfiles y escaneos', [
    'Por activo eliges los motores, la frecuencia (manual, diaria o semanal), el tiempo máximo y, en direcciones web, si ZAP es pasivo (solo observa) o activo (envía ataques de prueba).',
    '«Escanear ahora» deja el trabajo en cola: lo toma un runner libre. También puedes subir a mano archivos de resultados (SARIF, JSON de Trivy o de ZAP). En el historial ves lo nuevo, lo repetido y lo cerrado, y la bitácora de cada escaneo.',
    'Los escaneos de un pull request o de otra rama llevan una etiqueta (por ejemplo «PR #87 · feature/reglas-de-pago → main»). No cambian los hallazgos de la rama principal ni cuentan para plazos, Estándar o puertas: con «Comparación» ves qué trae de nuevo y qué ya no aparece.',
    'Al pulsar «Escanear ahora» se abre una consola en vivo, como una terminal, con cada comando que corre el runner y lo que responde (las claves salen como «••••»). Con «Consola» en cada fila del historial la vuelves a ver cuando quieras.',
    'Cada escaneo terminado tiene el botón «PDF» en su fila: baja el resultado para mandarlo al encargado aunque no tenga cuenta. Trae el activo, la rama, el commit, los motores, el conteo por prioridad y los hallazgos de mayor a menor prioridad con dónde están, su plazo, qué hacer y su estado al día de hoy. No lleva fragmentos de código. La huella del pie sirve para comprobar que nadie lo cambió, y cada descarga queda en la bitácora. Los análisis con IA, debajo del historial, también tienen su «PDF».',
  ], 'escaneos'),
  P('Conectar el CI', [
    'Crea un token del proyecto (solo sirve para enviar resultados, vence en un año y se puede revocar), guárdalo como secreto del repositorio y copia la plantilla de GitHub Actions o GitLab CI. El código no sale del CI: solo llegan los resultados.',
    'Las claves que encuentre Gitleaks nunca se guardan: GestivaPro solo anota el archivo y la línea.',
    'En un pull request la plantilla envía el commit real del PR, su número y la rama de origen. Para esperar el resultado, el CI puede consultar el escaneo con el mismo token. Si tu CI usa los nombres anteriores TASKFLOW_URL y TASKFLOW_TOKEN, sigue funcionando.',
  ], 'conectarCi'),
  P('Hallazgos', [
    'Cada hallazgo pasa por Nuevo → En corrección → Corregido (por verificar) → Cerrado. Solo el escaneo lo cierra: si el motor ya no lo encuentra, se cierra; si lo vuelve a ver, se reabre.',
    'Tiene un plazo de corrección desde la primera vez que se vio (de fábrica: crítica 7 días, alta 30, media 90, baja 180). Filtra por estado, prioridad, plazo vencido o punto del Estándar; selecciona varios para asignarlos, cambiar su estado o crear una incidencia por cada uno.',
  ], 'hallazgos'),
  P('Ficha del hallazgo', [
    'Explica en español qué tipo de debilidad es y cómo corregirla, por qué tiene esa prioridad, dónde está y su historial. Asigna un responsable o crea la incidencia: al terminarla, el hallazgo queda «Corregido (por verificar)».',
    'Si no es real, márcalo como falso positivo; si se convive con él un tiempo, acepta el riesgo hasta una fecha (máximo 365 días). Las dos cosas piden el permiso «Aceptar riesgos» y una justificación, y quedan en la bitácora.',
  ], 'hallazgo'),
  P('Entrega · Estándar mínimo', [
    'La versión en curso se compara con los 21 puntos del Estándar mínimo. Los automáticos salen de los escaneos y del CI; si no hay un escaneo de los últimos 30 días, quedan «Sin evidencia». Los manuales se marcan con un texto y un enlace o un archivo.',
    'Rojo: algo falla. Ámbar: falta evidencia. Verde: cumplen los 21. En rojo, o con hallazgos de prioridad alta o mayor abiertos, no se puede registrar el despliegue a Producción. Solo el Área de revisión o el Administrador pueden forzar la entrega, con motivo y su código del segundo factor.',
  ], 'entrega'),
]

const DELIVERY_LEAD = [
  P('Expedientes de entrega', [
    'Cada pull request tiene su expediente: se abre solo cuando el CI envía el escaneo o las pruebas del PR. Muestra los controles del commit vigente (secretos, código, dependencias, pruebas, cobertura de criterios, rama protegida, revisión de código, suites afectadas, supervisor IA, revisión de diseño, contrato de la API, QA, seguridad y aprobación).',
    'En «Política de entregas» enciendes la compuerta, eliges el nivel de riesgo del proyecto (decide qué controles son obligatorios) y anotas las rutas sensibles: un PR que las toque pide una revisión de diseño que aprueba otra persona.',
    'La aprobación independiente la hace alguien que no es autor del PR, con su segundo factor, y queda atada al commit: un commit nuevo la anula. Las excepciones tienen responsable y vencimiento; los secretos nunca admiten excepción.',
  ], 'entregasProyecto'),
  P('Entregas de todos los proyectos', ['En el menú Entregas ves los expedientes de los proyectos donde ves el código, con su estado y su compuerta.'], 'entregasOrg'),
  P('Verificación con IA', [
    'Está en el menú del proyecto, en Análisis con IA. En la pestaña Avance, «Verificar avance» responde si lo marcado como terminado está en el código: elige una versión o un sprint, pulsa «Calcular costo» y luego «Correr verificación». Cada incidencia queda «Cumple», «Cumple en parte», «No se ve en el código» o «Sin código vinculado», con cada criterio marcado ✓ o ✗ y el archivo que lo muestra. Las que no tienen código vinculado no gastan IA.',
    'Nada cambia solo: tú decides «Revisado, está bien» o «Reabrir». En la pestaña Código, la «Revisión del código» (solo el líder) revisa el repositorio por partes contra los requisitos y las reglas de seguridad; antes de correr ves cuánto costará.',
    'En Ciberseguridad, la IA dice si cada hallazgo abierto es real y cómo corregirlo. Revisa hasta 40 por corrida y la siguiente sigue con los que faltan; los que ya tienen opinión y no cambiaron no se vuelven a pagar. En Pantallas, las carpetas que tienen pantallas vienen marcadas y puedes cambiarlas.',
    'En Código, Pantallas, Ciberseguridad y Avance del kit, las otras IA vienen marcadas como las dejó el Administrador. Puedes marcar o desmarcar dentro del mínimo y el máximo que fijó; si pide al menos 2, el recuadro dice «Otras IA (al menos 2)» y avisa cuántas faltan.',
    'Cada análisis terminado tiene el botón «PDF» junto a «Ver resultado», para mandarlo al encargado. Trae qué IA revisó, las otras IA y su consenso, y cada observación con su evidencia. Si se detuvo por el tope o alguna parte no se pudo revisar, el PDF lo avisa.',
  ], 'verificacionIa'),
  P('Revisar con IA un proyecto grande', [
    'En Análisis con IA › Código elige el repositorio y pulsa «Calcular costo». Verás cuántas partes son y el costo aproximado. Si no eliges carpetas, se revisa todo el repositorio con «Revisar todo»: una sola corrida y un solo informe, hasta 600 partes. Puedes cerrar la pantalla mientras corre.',
    'En «Cómo revisar» eliges cómo gastar menos. «Solo código importante» deja fuera pruebas, traducciones, documentos, estilos y datos. «Solo lo que cambió desde la última revisión» no vuelve a pagar los archivos iguales; funciona con repositorios, no con ZIP. Las dos vienen marcadas.',
    '«Modo económico» cuesta la mitad: hace las mismas preguntas a la misma IA, pero sin prisa. Va de 10 en 10 partes: un análisis grande puede tardar 1 o 2 horas, y hasta 24. Solo funciona con Claude (Anthropic) de IA principal y sin otras IA. Anthropic guarda el código enviado mientras lo procesa y GestivaPro lo manda borrar al recibir la respuesta.',
    '«Partes grandes» hace menos consultas y cuesta menos, pero encuentra menos: en una prueba real salieron cerca de un 40 % menos de observaciones. Déjala apagada cuando necesites una revisión a fondo.',
    'Mientras corre, «Pausar» y «Detener» están en su fila. Al pausar se conserva lo revisado y «Reanudar» paga solo lo que falta. Detener es definitivo: antes dice cuánto va gastado y lo ya respondido queda en el resultado. Un análisis detenido o que falló se puede eliminar; el consumo y la bitácora se conservan.',
    'Al terminar, el PDF dice qué archivos se revisaron. Si una parte falló o llegó incompleta, la corrida lo avisa y sus archivos se vuelven a leer la próxima vez.',
  ], 'proyectoGrande'),
  P('Pruebas', ['Los resultados JUnit que envía el CI quedan por commit, con los criterios de aceptación que cubre cada prueba. QA registra los casos manuales con su evidencia; el mapa de suites dice qué pruebas corren según los archivos que toca un PR.'], 'pruebas'),
  P('Centro de calidad', ['Una bandeja por rol con lo que te toca revisar (dirección técnica, QA, seguridad y lo tuyo) e indicadores: defectos escapados a Producción, hallazgos reabiertos y fusionados sin aprobación.'], 'calidad'),
  P('Matriz de controles e informes para pentest', ['En Seguridad › Matriz de controles armas la lista permanente del proyecto (ASVS 5.0 en español) según el nivel y la tecnología. En Informes emites el informe de preparación para pentest y el de calidad por versión, con huella y QR; se publican en el portal del cliente solo a mano.'], 'matriz'),
]

const AI_LEAD = [
  P('Seguridad de apps con IA', [
    'Si el cliente tiene un chatbot, un RAG o un agente, registra su perfil IA en Seguridad › Apps con IA: modelos, RAG, herramientas, cómo se le habla y la credencial del usuario de prueba B. Siembra el canario que muestra la pantalla en la cuenta de prueba A.',
    'El runner de IA corre los casos (inyección, fugas, aislamiento entre empresas, acciones prohibidas, salida insegura) solo con el dominio verificado y la política vigente (y la carta, si tu organización la pide); en producción lo autoriza el líder con un motivo. Las fallas son hallazgos «Apps con IA» y una caída de más de 5 puntos es una regresión.',
  ], 'appsIa'),
  P('Errores recurrentes', [
    'En el menú Errores recurrentes registras defectos (desde un hallazgo, un defecto escapado o una observación confirmada del supervisor) con su causa raíz y su lección; quedan en borrador hasta que alguien los cura.',
    'Conviértelos en reglas propias de Opengrep con casos positivos y negativos: el runner las prueba y solo se activan si pasan; las activa otra persona, no quien las escribió. La reincidencia se ve por tecnología y equipo; por persona, solo con el permiso «Errores recurrentes».',
  ], 'errores'),
]

const PLAN_LEAD = [
  P('Cronograma (Gantt)', [
    'La tabla de tareas y la línea de tiempo se desplazan juntas. Las fechas son las mismas de la Lista y la ficha; los plazos se cuentan en días hábiles (sin fines de semana ni feriados de Perú, con Jueves y Viernes Santo de cada año). En «Calendario» se agregan feriados propios del proyecto.',
    'Una tarea con subtareas es un resumen (va del primer inicio al último fin de sus subtareas). Un hito dura 0 días y se ve como rombo. Las dependencias pueden ser FS, SS, FF o SF, con desfase en días hábiles; no se permiten ciclos.',
    'Arrastra una barra o usa Alt + flechas para moverla un día hábil (con Shift, una semana; con Ctrl, cambia la duración). Si mueve a otras tareas, se muestra la lista y eliges «Mover las siguientes» o «Solo esta». «Deshacer» o Ctrl + Z vuelve atrás. Si otra persona cambió la tarea, no se guarda nada y aparece «Cargar la versión nueva».',
    'La ruta crítica (barras naranjas) se calcula contra la entrega elegida o el fin de la última tarea; la holgura dice cuántos días puede atrasarse una tarea. Guarda líneas base para comparar (columna de desviación), vistas con tus filtros, exporta a CSV o Excel e imprime en A3.',
  ], 'gantt'),
  P('Dependencias', ['«PCL-92 bloquea a PCL-94». Arriba está la cadena de la entrega: qué incidencias corrigen hallazgos que hacen fallar un punto del Estándar. De fábrica las dependencias solo avisan; en Configuración del proyecto puedes impedir cerrar una incidencia mientras otra abierta la bloquee.'], 'dependencias'),
  P('Carga del sprint', ['Puntos asignados a cada persona en el sprint frente a su capacidad en puntos (la editas aquí). En rojo, quien está sobrecargado.'], 'cargaProyecto'),
  P('Riesgos', ['Registra cada riesgo con probabilidad e impacto de 1 a 5; la matriz de calor los ubica. Desde 15 puntos se marca «alto» y te llega un aviso. Si hay hallazgos críticos abiertos, el sistema sugiere un riesgo que puedes registrar con un clic.'], 'riesgos'),
  P('Hoja de ruta, objetivos y portafolios', ['La hoja de ruta muestra las versiones de todos los proyectos por mes. En Objetivos defines los del trimestre con resultados clave: manuales (escribes el avance) o automáticos (por ejemplo «entregas en verde», que se calcula solo). Los portafolios agrupan proyectos con su avance y cuántas entregas están en rojo.'], 'objetivos'),
  P('Carga de trabajo del equipo', ['Horas estimadas de lo que vence esta semana para cada persona frente a su capacidad (40 h de fábrica; la cambia el Administrador), con las horas que ya registró al lado.'], 'cargaTrabajo'),
]
const COLLAB_LEAD = [
  P('Archivos', ['Sube archivos del proyecto o adjúntalos a una incidencia (hasta 25 MB). Se acepta PDF, imágenes, Word, Excel, PowerPoint, texto, CSV y ZIP; el sistema revisa el contenido real, no solo el nombre. Cada archivo pasa por el antivirus: mientras tanto dice «En revisión» y no se puede abrir; si encuentra una amenaza, queda bloqueado. La categoría Auditoría solo la ven quienes ven la seguridad.'], 'archivos'),
  P('Documentación', ['Páginas del proyecto con formato sencillo (títulos, listas, tablas, código). Crea una en blanco o desde las plantillas Arquitectura, Manual de despliegue o Plan de pruebas. Cada guardado queda en el historial y puedes recuperar una versión anterior. Si alguien guardó mientras editabas, el sistema te avisa y no pierdes tu texto. El Manual de despliegue puede usarse como evidencia del punto F7 de la Entrega.'], 'documentacion'),
  P('Formularios', ['Arma un formulario con sus campos y elige si es público (cualquiera con el enlace, sin ingresar) o interno (gente de la organización). Cada envío crea una incidencia del tipo que elijas y te avisa. Puedes desactivarlo o cambiar el enlace; el anterior deja de funcionar. Contra el spam hay un límite de envíos por minuto y una trampa invisible para robots, sin CAPTCHA.'], 'formularios'),
  P('Importar incidencias', ['Descarga la plantilla CSV (se abre en Excel), complétala y súbela, o sube un Excel. La vista previa muestra qué se crea, qué se actualiza (si la columna «Código» trae una clave existente) y los errores de cada fila. Solo se importa si no hay errores, y entra todo o nada.'], 'importar'),
  P('Importar un kit', [
    'Cada kit de desarrollo trae su backlog en un CSV de Jira. En Importar kit escribes la versión del kit (por ejemplo 1.9), eliges el CSV y ves la vista previa: épicas, historias con su código (ENT-01), criterios, dependencias, versiones que se crearán y los errores de cada fila. Solo se importa si no hay errores, y entra todo o nada.',
    'Cuando llega una versión nueva del mismo kit, se vuelve a importar: cada historia se actualiza por su código (título, descripción, criterios, versión, prioridad, épica y dependencias) sin tocar su estado, responsable, sprint, horas ni comentarios. Las historias que ya no vienen quedan «Retirada del kit» (tachadas, nunca se borran) y las terminadas cuyos criterios cambiaron quedan «Por volver a verificar».',
    'Pide al programador que ponga el código de la historia en la rama, el commit y el título del pull request: así cada commit queda vinculado con su historia.',
  ], 'importarKit'),
  P('Avance del kit con IA', [
    'En Análisis con IA › Avance del kit eliges las versiones del kit y ves cuánto costará antes de correr. Un runner de código busca, sin IA, los archivos que citan el código de cada historia y los que tienen las palabras de sus criterios; sin runner se usan los commits y PR vinculados. Una historia sin evidencia no gasta IA, y si sus archivos no cambiaron se reusa el veredicto anterior.',
    'El resultado da el % hecho por versión y por épica, y cada historia queda «Hecho», «Parcial», «Pendiente» o «Sin evidencia», con cada criterio, qué falta y los archivos revisados. Tú marcas «De acuerdo» o «No de acuerdo» (con una nota): el estado de la incidencia no cambia solo.',
    'Descarga el informe en Excel o en PDF (con su huella SHA-256 y la comparación con el avance anterior) y usa «Copiar pendientes para el programador» para pasarle lo que falta.',
    'La IA con la que programa el equipo se marca en Entregas › Política de entregas: esa IA nunca revisa el código del proyecto. Si no queda ninguna IA independiente, el resultado dice «Revisión no independiente».',
  ], 'avanceKit'),
  P('Cartera', [
    'En «Cartera» ves todos tus proyectos en un tablero, con el de más riesgo arriba: Estándar mínimo en rojo, más hallazgos críticos y más días sin commits. Cada fila muestra el sello, el % del kit hecho, los hallazgos críticos y altos, las entregas por aprobar, la IA del mes y el último commit; cada cifra lleva a su pantalla.',
    'Filtra por portafolio o busca por nombre. El Dashboard muestra los 5 proyectos de más riesgo.',
    'Avisos de la cartera: llegan a la campana del Administrador y del líder cuando un proyecto activo lleva 7 días sin commits (el Administrador cambia los días), cuando baja el % del kit, cuando aparece un hallazgo crítico o cuando una entrega se fusionó sin aprobación. Cada hecho se avisa una vez. Un proyecto «Pausado» sale «En pausa» y no avisa. Los lunes a las 08:00 los administradores reciben el resumen de la semana por correo.',
  ], 'cartera'),
  P('Correcciones con IA', [
    'En un hallazgo abierto con archivo (código, sitio web o datos personales) o en una observación confirmada, «Proponer corrección» pide a la IA el cambio mínimo. Eliges la IA (de fábrica, el supervisor), ves cuánto costará y confirmas. GestivaPro revisa la respuesta antes de tocar GitHub: máximo 5 archivos y 200 líneas, nunca migraciones, .github/, dependencias ni .env. Si cumple, crea la rama gestiva/correccion-… y abre el pull request «[Corrección IA] …».',
    'Nada se fusiona solo: el PR pasa por su expediente, lo revisa el supervisor con otra IA y lo aprueba una persona distinta de quien lo pidió. En Seguridad › Correcciones IA el líder enciende «Permitir correcciones con IA» y sigue cada corrección: pedida, PR abierto, fusionada, cerrada sin fusionar o fallida (con el motivo). Al cerrar sin fusionar, «Aprender» deja un borrador en Errores recurrentes. Una clave expuesta no se corrige: se rota.',
  ], 'correccionesIa'),
  P('Perfiles de evaluación', [
    'Un perfil dice qué analizar (avance del kit, código, hallazgos o pantallas) y con qué IA: la principal, hasta 6 otras IA y si trabajan en revisión o en paralelo con votación. Vienen dos de fábrica que se pueden editar: «Rápida» (1 IA con el modelo económico más barato) y «Auditoría» (3 IA en paralelo). Los crean el Administrador y los líderes de proyectos.',
    'Cada perfil muestra su historial de corridas con el proyecto, el estado, los tokens y el costo aproximado.',
  ], 'perfilesIa'),
  P('Perfiles y programación', [
    'En Análisis con IA › Perfiles y programación eliges si cada perfil corre en el proyecto a mano, cada día o una vez por semana (de fábrica a las 02:00, hora de Lima), o pulsas «Correr ahora». Ahí ves qué IA se salta en el proyecto por ser la del programador.',
    'Antes de cada corrida programada se calcula el costo: si no cabe en el tope de IA del proyecto, no arranca, queda «No iniciada por tope» y se avisa al líder. Los proyectos en pausa no corren.',
  ], 'programacionIa'),
  P('Equipos', ['Agrupa a las personas en equipos para invitar a todo un equipo a un proyecto de una vez. Si un proyecto tiene visibilidad «Equipo», los equipos que elijas pueden verlo (solo ver). Desde cada nombre se abre la ficha de la persona: sus tareas, proyectos y actividad, solo de lo que tú puedes ver.'], 'equipos'),
]
const S7B_S10 = [
  P('Automatización', ['En Configuración del proyecto › Automatización armas reglas «cuando pasa esto → haz aquello»: por ejemplo, «se crea un bug crítico → asignar al líder y avisar». Respetan las reglas del flujo; si el flujo no deja hacer algo, la regla lo anota en «último error». Hasta 20 por proyecto.'], 'automatizacion'),
  P('Búsqueda, filtros y papelera', ['Ctrl+K abre el buscador desde cualquier pantalla: busca sin importar tildes en proyectos, incidencias, hallazgos, documentos, archivos, personas y comentarios, solo en lo que puedes ver. En Filtros armas búsquedas de incidencias y las guardas (para ti o compartidas). En la Papelera restauras lo que borraste durante 30 días.'], 'filtros'),
  P('Reportes y Mi dashboard', ['En Reportes eliges una plantilla (avance, horas, sprints, hallazgos, plazos, entregas y, si auditas, auditorías), ajustas los filtros y la descargas en PDF, Excel o CSV; también puedes programar que te llegue cada semana o cada mes. En Mi dashboard agregas, quitas y ordenas widgets, y puedes compartir el dashboard (cada persona lo ve con sus propios datos).'], 'reportes'),
  P('Informes del proyecto', ['Burndown del sprint, velocidad por sprint, incidencias por tipo y hallazgos por prioridad. El burndown es exacto desde que el sistema guarda la foto diaria del sprint; en sprints anteriores se marca como aproximado.'], 'informes'),
  P('Componentes y licencias', ['En Seguridad › Componentes ves todo lo que usa el proyecto (desde su SBOM), con su licencia y sus vulnerabilidades. Cada día el sistema revisa si se publicó una vulnerabilidad nueva para algún componente y crea el hallazgo sin volver a escanear. Una licencia prohibida por la política de la organización crea un hallazgo de prioridad alta. Puedes exportar el inventario en CycloneDX o SPDX.'], 'componentes'),
]
const AUDIT = [
  P('Auditorías', ['En el menú Auditorías ves las auditorías de los proyectos donde auditas o revisas: código, cliente y proveedor, normas, estado, puntaje, dictamen y vigencia. Con «+ Nueva auditoría» eliges el proyecto, el cliente, el auditor y el revisor (no puede ser la misma persona), las normas (ASVS con su nivel 1, 2 o 3) y escribes el alcance y las limitaciones.'], 'auditorias'),
  P('Catálogo de normas', ['En la pestaña Normas están las 9 normas de fábrica. ASVS 5.0 trae los 345 requisitos oficiales de OWASP (texto en inglés, licencia CC BY-SA 4.0). Quien administra la organización puede agregar normas propias desde un CSV con código;título;capítulo.'], 'normas'),
  P('Alcance', ['Eliges los activos del proyecto que entran, la versión evaluada y lo que queda fuera. Con «Iniciar» la auditoría pasa a En ejecución.'], 'audAlcance'),
  P('Evaluar controles', ['Si un hallazgo abierto del informe apunta a un control de OWASP Top 10 o API Top 10, verás «Sugerido: No cumple» con el motivo; con «Usar sugerencia» se abre la evidencia ya escrita y tú confirmas. Marca cada control como Cumple, Parcial, No cumple o No aplica. Si no cumple o cumple en parte, la evidencia es obligatoria (texto o un archivo). Puedes marcar varios a la vez. Ves el puntaje por dimensión y el dictamen: Aprobado desde 80, Con observaciones desde 60. Con un hallazgo crítico abierto incluido no sale Aprobado.'], 'audControles'),
  P('Pentest manual', ['Agrega hallazgos desde la biblioteca (IDOR, sesión que no expira, falta de límite de peticiones…) con su evidencia. Quedan como hallazgos del proyecto, con plazo e incidencia. El re-test «Corregido» lo cierra; «No corregido» lo devuelve a corrección.'], 'audPentest'),
  P('Hallazgos del informe', ['Aquí están los hallazgos de los activos del alcance y los de pentest. Con la casilla «Incluir» decides cuáles entran al informe.'], 'audHallazgos'),
  P('Revisar, emitir y revocar', ['Cuando no quedan controles pendientes ni sin evidencia y está el resumen ejecutivo, el auditor envía a revisión. Solo el revisor asignado devuelve con observaciones, emite, reabre para corregir o revoca. Emitir y revocar piden el código de tu segundo factor (es tu firma).', 'El informe PDF lleva un QR a la página pública de verificación y queda guardado con su huella SHA-256: ya no se cambia ni se borra. Una corrección sale como versión 2 y la anterior queda «reemplazada». Revocar pide el motivo; la página del QR mostrará «Revocado». La casilla «Visible para el cliente» lo publica en el portal del cliente.'], 'audInforme'),
]
const RIESGO_IA = P('Riesgo del código hecho con IA', ['En Seguridad › Riesgo IA ves un índice de 0 a 100 por repositorio, en 30 o 90 días. Junta cuatro señales: PR grandes fusionados sin revisión de otra persona, dependencias sospechosas, commits firmados con una herramienta de IA como coautor y hallazgos nuevos por cada 1 000 líneas. Desde 60 es alto y te llega un aviso. Abajo ves la tendencia por mes y una sugerencia de qué mejorar primero.', 'Cada día el sistema revisa si alguna dependencia no existe, se publicó hace menos de 30 días o tiene un nombre casi igual a uno famoso (por ejemplo «lodahs» en vez de «lodash»). Si encuentra una, crea un hallazgo de prioridad alta.'], 'riesgoIa')
const PROVEEDORES = P('Proveedores', ['En Proveedores comparas a las empresas que desarrollan software para tu organización con los resultados de sus auditorías: puntaje medio, días que tardan en corregir, porcentaje de plazos cumplidos y si mejoran o empeoran. Toca un proveedor para ver su historial de auditorías. Quien administra la organización anota su RUC, su contacto y notas.'], 'proveedores')
const ASISTENTE_HALLAZGO = P('Asistente con IA en el hallazgo', ['Si tu organización activó el asistente, en la ficha del hallazgo pulsa «Pedir sugerencia»: explica el riesgo y propone la corrección. Revísala antes de usarla. Con «Copiar a la incidencia» queda como comentario. Al proveedor de IA solo se envía el fragmento del hallazgo (hasta 40 líneas) y su descripción, nunca claves ni el repositorio. La sugerencia no cambia el estado del hallazgo.'])
const COBERTURA = P('Cobertura ampliada', [
  'En Seguridad › Cobertura ampliada ves cinco áreas. API: sube la definición OpenAPI y ZAP prueba cada ruta (pide verificar el dominio y, si tu organización la exige, la carta de autorización, como los sitios web); puedes guardar la sesión de un usuario de prueba para las rutas con sesión. App móvil: sube el APK o IPA; se analiza con MobSF y el archivo se borra al terminar. App con IA: el Top 10 para LLM se evalúa en una auditoría. Nube: guarda credenciales de solo lectura de AWS, Azure o Google Cloud; en AWS el sistema comprueba que no puedan escribir. Datos personales: tarjetas, DNI, RUC, correos y celulares encontrados en el código, los datos de prueba y los registros, siempre enmascarados.',
  'Cada punto dice cuántos hallazgos tiene, «Sin hallazgos» (se probó) o «Sin probar». Los activos de API, app móvil y nube se registran en Seguridad › Activos.',
], 'cobertura')
const MODELO_AMENAZAS = P('Modelo de amenazas', [
  'En Modelo de amenazas anotas, por categoría STRIDE (suplantación, manipulación, repudio, divulgación, denegación de servicio, elevación de privilegios), qué podría pasar, con qué control se evita y qué riesgo queda. Puedes enlazar el diagrama de una página de Documentación.',
  'El líder lo aprueba cuando cada amenaza tiene su control: la puerta «Modelo de amenazas aprobado» del ciclo de vida queda en verde. Si después alguien cambia algo, vuelve a «por aprobar». Si la organización lo exige, no se pasa a Construcción sin el modelo aprobado.',
], 'modeloAmenazas')
const PLAN_WORK = [
  P('Registrar tus horas', ['En la ficha de la incidencia, pestaña Tiempo, inicia y detén el temporizador o anota las horas a mano. En el menú Tiempo ves tu semana y puedes corregir lo de los últimos 7 días; después solo lo corrige el líder.'], 'tiempo'),
  P('Calendario', ['Vencimientos, entregas, fin de sprint y plazos de hallazgos, por dos semanas, por mes o en agenda (en el celular abre en agenda). Filtra por tipo, por persona y «solo pendientes». Los feriados y días no hábiles se ven sombreados.', 'En el proyecto, arrastra una incidencia a otro día para moverla (o Alt + flechas): se usan las mismas reglas que el Gantt.'], 'calendario'),
]

const ADMIN = [
  P('Usuarios e invitaciones', [
    'En Configuración · Usuarios ves a las personas de tu organización, su rol, si usan segundo factor, si están bloqueadas y su último ingreso.',
    'Para cambiar el rol de alguien elígelo en la lista. Con «Desactivar» la persona deja de entrar a tu organización y se conserva todo su historial (nadie se borra). La lista muestra si tiene segundo factor, si está bloqueada por intentos y su último ingreso. No puedes cambiar tu propio rol, y siempre debe quedar al menos un Administrador.',
  ], 'usuarios'),
  P('Invitar a una persona', [
    'Pulsa «+ Invitar usuario», escribe su correo y elige su rol en la organización: Administrador, Área de revisión o Usuario. El rol dentro de cada proyecto se asigna en el proyecto.',
    'Las invitaciones pendientes se pueden reenviar (sale un enlace nuevo) o anular.',
  ], 'invitar'),
  P('Roles y permisos', [
    'Hay dos niveles. Los roles de la organización dicen qué puede hacer alguien en toda la organización. Los roles de proyecto dicen qué puede hacer dentro de cada proyecto donde participa.',
    'Marca o desmarca los permisos de cada rol; el cambio se guarda al momento y queda en la bitácora. El rol Administrador siempre tiene todos los permisos. Con «Nuevo rol» creas roles propios.',
    'Arriba hay un buscador de permisos y «Comparar»: eliges dos roles del mismo tipo y ves qué tiene solo cada uno y qué comparten. En toda la Configuración, el buscador de ajustes te lleva a la sección donde está cada uno (por ejemplo «contraseña» o «SLA»).',
  ], 'roles'),
  P('Datos de la organización', ['En Configuración · General están el nombre, el RUC, la URL pública y la zona horaria.'], 'general'),
  P('Apariencia, etiquetas y módulos', [
    'Elige el nombre visible, los colores, el tema, el texto de la pantalla de ingreso, el pie de página, el logo y el favicon. Si el color principal no deja leer bien el texto blanco, el sistema lo oscurece un poco.',
    'Al subir el logo aparece «Colores sugeridos a partir del logo»: 3 o 4 combinaciones de color principal y acento tomadas del logo, con una vista previa del menú y de la pantalla de ingreso. Elige una, pulsa «Usar estos colores» y luego «Guardar». El logo no sale de tu navegador para calcularlas. Si el logo es gris o negro, elige los colores a mano.',
    'En Etiquetas puedes cambiar cómo se llaman los menús (por ejemplo, «Expedientes» en lugar de «Proyectos»). En Módulos apagas lo que tu organización no usa; los datos se conservan.',
  ], 'apariencia'),
  P('Seguridad de acceso', [
    'Define el largo mínimo de contraseña (al menos 12), si vence, cuántos intentos se permiten antes de bloquear y por cuántos minutos, cuándo se envía un código por correo y para quién es obligatorio el segundo factor.',
  ], 'acceso'),
  P('Correo', [
    'Por defecto los avisos salen del correo de la plataforma. Si quieres que salgan de tu propio correo, elige «Servidor SMTP propio» y prueba con «Enviar correo de prueba». La contraseña del correo se guarda cifrada y no se vuelve a mostrar.',
  ], 'correo'),
  P('Bitácora', ['En Configuración · Auditoría queda registrado quién hizo qué, cuándo y con qué valores antes y después. Nadie puede modificarla ni borrarla. Cada registro guarda la huella del anterior: con «Verificar ahora» se revisa que nadie la haya alterado por fuera del sistema (también se revisa sola cada día).', 'Filtra por persona, módulo y fechas, y exporta a CSV para un auditor externo: cada fila lleva su huella y la del anterior para comprobar la cadena. Las acciones del soporte de la plataforma aparecen como «Superadministrador».'], 'bitacora'),
  P('Recordatorios y plantillas de correo', ['En Recordatorios eliges los avisos de fábrica de la organización (resumen de tareas, incidencias por vencer, entregas con pendientes, plazos de hallazgos); cada persona puede apagar los suyos. En Plantillas de correo cambias el asunto y el texto de los correos con variables como {nombre}; en los de seguridad, el código o el enlace los pone siempre el sistema.'], 'plantillasCorreo'),
  P('Seguridad y entrega', [
    'Define los plazos de corrección por prioridad, cuándo un CVSS o un EPSS suben la prioridad, desde qué prioridad un hallazgo abierto bloquea Producción y cuántos días antes de una entrega se avisa. Los plazos nuevos se aplican a los hallazgos que aparezcan desde ahora.',
    'También eliges si se exige el modelo de amenazas aprobado antes de pasar a Construcción (apagado de fábrica).',
    'En Escaneos y archivos fijas cuántos días se guarda el fragmento de código de los hallazgos cerrados (365 de fábrica, de 90 a 1825). Después se borra el fragmento, el hallazgo queda y su ficha dice «Fragmento borrado por retención».',
    'Al final está el dictamen de las auditorías (Aprobado desde 80, Con observaciones desde 60) y la vigencia del informe (12 meses); se aplica a los informes que se emitan desde ahora.',
  ], 'configSeguridad'),
  P('Inteligencia artificial', ['Viene apagada. Hay un proveedor por uso: asistente de hallazgos, supervisor de pull requests y propuestas de casos de prueba. Para cada uno elige el proveedor (Anthropic, OpenAI, Google u otro compatible), el modelo y pega la clave de API de tu organización: se guarda cifrada y nadie la vuelve a ver. Tu organización paga su propio consumo.', 'El supervisor y las propuestas envían código y criterios (sin claves ni datos personales): para activarlos un administrador acepta la política de datos. Conviene que el supervisor use una IA distinta de la que usa el equipo para programar.', 'El tope mensual de tokens vale para todas las IA juntas: al 80 % se avisa y al 100 % se detiene. Lo enviado y lo respondido se borra a los 90 días. La precisión del supervisor (confirmadas ÷ confirmadas + descartadas) ayuda a decidir si vale lo que cuesta.'], 'asistenteIa'),
  P('Otras IA', [
    'Las otras IA dan su opinión sobre lo que encontró la IA principal, o analizan en paralelo y se votan entre ellas. Conviene que sean de otros proveedores: si todas son del mismo que la IA principal, la pantalla lo avisa.',
    'En la tarjeta «Otras IA» pulsa «Agregar otra IA», elige el proveedor y el modelo, pega la clave, acepta la política de datos y pulsa «Guardar y agregar otra» para seguir con la siguiente, o «Guardar» para terminar. Puedes tener hasta 12.',
    'En «Cuántas otras IA se usan» eliges el mínimo y el máximo en cada análisis (de 0 a 6), cuáles vienen marcadas al abrir un análisis y hasta cuántas revisan cada pull request (de 1 a 6). Con un mínimo de 2, nadie lanza un análisis de código, pantallas, ciberseguridad o avance del kit con menos de 2. Los perfiles de evaluación tienen su propia lista.',
  ], 'otrasIa'),
  PROVEEDORES,
  P('Tipos de incidencia', ['En Configuración · Tipos de incidencia cambias el nombre y el color de cada tipo o lo desactivas. Un tipo desactivado no se ofrece al crear, pero las incidencias que ya lo usan no cambian.'], 'tipos'),
]

/** S14 · Plan y pagos de una organización SaaS (lo ve su Administrador). */
const PLAN_Y_PAGOS = [
  P('Registro y prueba gratuita', [
    'Una empresa crea su cuenta en la página de registro con su razón social, RUC, su nombre, correo y contraseña, y acepta los términos, la política de privacidad y el acuerdo de tratamiento de datos (Ley 29733). Recibe un enlace para confirmar el correo; al confirmarlo empieza una prueba de 14 días, sin tarjeta, con los límites del plan Profesional.',
    'El registro público está cerrado hasta que asesoría legal apruebe los textos; mientras tanto el superadministrador crea las organizaciones.',
  ], 'registro'),
  P('Plan, pagos y cuenta', [
    'En «Plan y pagos» ves tu plan, hasta cuándo está pagado y cuánto usas de cada límite (usuarios, proyectos, activos, minutos de escaneo y almacenamiento). Al 80 % te llega un aviso; al 100 % solo se bloquea crear lo nuevo, lo que ya existe sigue funcionando.',
    'Para pagar elige el plan, mensual o anual, y la forma: cobro automático (Mercado Pago cobra cada periodo con tarjeta, saldo o Yape), pago del periodo en Mercado Pago, o transferencia (la confirma el equipo de GestivaPro). GestivaPro nunca ve los datos de la tarjeta. Si al volver de Mercado Pago el plan no se activó, pulsa «Ya pagué, revisar».',
    'Subir de plan entra al momento; bajar entra en el próximo cobro. Si un cobro falla, Mercado Pago lo reintenta; a los 15 días sin pago la cuenta pasa a solo lectura (todo se ve, nada se crea) hasta que pagues.',
    'Cuando la plataforma activa la facturación electrónica, cada pago trae su comprobante SUNAT: factura si guardaste el RUC, boleta si no; lo recibes por correo y lo descargas en PDF y XML. Mientras no esté activa, el pago dice «Se emitirá cuando se active la facturación electrónica».',
    '«Exportar todo» descarga un ZIP con tus datos (JSON, Excel y adjuntos) y «Cerrar la cuenta» la deja en solo lectura 30 días y luego la borra; ambos piden el código del segundo factor. Puedes reactivarla antes de esa fecha.',
  ], 'planPagos'),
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
      P('Runners', [
        'Los runners ejecutan los escáneres en contenedores aparte: no tocan la base de datos y solo hablan con GestivaPro por la API. Registra uno, copia su token (se muestra una sola vez) en el servidor del runner y levántalo con Docker.',
        'El de código corre Opengrep, Gitleaks, Trivy y Syft; el DAST corre ZAP. Con «Revocar» su token deja de servir y lo que tenía tomado vuelve a la cola.',
      ], 'runners'),
      P('Operación', [
        'Muestra cómo van las colas de trabajo: IA (análisis, avance del kit y correcciones), General (correos y avisos) y Escaneos. De cada una ves lo que está en cola, en curso, atrasado más de 1 hora y fallido hoy; si hay atrasos te llega un aviso una vez por día.',
        '«Tareas de IA a la vez» va de 1 a 4 (de fábrica 2). Las corridas programadas de los perfiles respetan ese número: las que no tienen turno esperan 15 minutos hasta las 06:00. Si el proveedor de IA está saturado, la tarea espera 1 y luego 2 minutos antes de rendirse.',
      ], 'operacion'),
      P('Actividad, incidentes y auditoría global', [
        'Actividad muestra el uso de cada organización en los últimos 30 días (solo números: no ves el contenido de sus proyectos). Incidentes junta los ingresos bloqueados, correos que no salieron, runners caídos y fallas de salud; desde ahí bloqueas una IP o un rango por 24 horas, 7 días o hasta desbloquearla.',
        'La Auditoría global es la bitácora de todas las organizaciones. Cada vez que la consultas queda registrado. Estas pantallas leen con un usuario de base de solo lectura: no pueden cambiar nada.',
      ], 'incidentes'),
      P('Copias de seguridad y salud', [
        'Cada día a las 02:00 se hace una copia cifrada de la base (se guardan 14 diarias y 8 semanales) y cada domingo se prueba restaurarla en una base aparte. Puedes crear una copia antes de un cambio grande y descargarla con tu código del segundo factor; el archivo sigue cifrado.',
        'Restaurar de verdad se hace solo desde la consola del servidor. La tarjeta de salud muestra la base, la cola, el disco, la última copia y la última prueba; si algo falla te llega un correo. Abajo están los errores recientes, sin datos personales.',
      ], 'copias'),
      P('Integraciones externas y modo sin internet', ['EPSS y el catálogo KEV se descargan cada día. Con el modo sin internet no sale ninguna conexión y subes los archivos a mano; la prioridad de los hallazgos se recalcula al cargarlos.'], 'integracionesExternas'),
      P('Negocio y planes', [
        'Muestra cuántas organizaciones pagan, cuántas están en prueba, qué parte de las pruebas termina pagando, quién tiene el pago atrasado y el ingreso del mes, además del estado de Mercado Pago y de la facturación electrónica (Mifact).',
        'En «Planes y límites» cambias precios (con IGV), límites y módulos de cada plan; los precios son de prueba hasta que la empresa defina los reales. «Requieren atención» lista pagos atrasados, pruebas por vencer y cuentas en solo lectura; a una prueba le puedes dar días extra.',
        'Las transferencias informadas se confirman cuando llega el dinero: se activa el plan (y sale el comprobante si la facturación electrónica está activa). «Devolver…» devuelve un pago y, con la facturación activa, emite la nota de crédito. Aquí también abres o cierras el registro público y publicas versiones nuevas de los textos legales.',
      ], 'negocio'),
      P('Cobros y facturación', [
        'Aquí conectas la cuenta de Mercado Pago donde llegan los pagos de los planes. En Mercado Pago › Tus integraciones crea una aplicación «GestivaPro» y copia su Access Token (TEST- para probar, APP_USR- para cobrar de verdad), la clave pública y la clave secreta de los avisos. Al guardar se pide tu código del segundo factor y Mercado Pago confirma de quién es la cuenta. Las claves se guardan cifradas y nunca se vuelven a mostrar: solo sus últimos 4 caracteres.',
        'Copia en Mercado Pago la dirección para los avisos que aparece aquí, con los eventos «Pagos» y «Planes y suscripciones». Escribe también los datos para transferencia (banco, cuenta, CCI): el cliente los ve cuando elige pagar así.',
        'La facturación electrónica con Mifact viene apagada: mientras lo esté, los pagos no generan comprobante. Se activa al final, antes de cobrar a clientes reales, con el token de Mifact, los datos del emisor (RUC, razón social, dirección, ubigeo) y las series. Al guardar, Mifact comprueba el token y el RUC; desde ese momento cada pago lleva su factura o boleta.',
      ], 'cobros'),
      P('Correo de la plataforma', [
        'Es el correo general: lo usan los avisos del sistema y las organizaciones que no ponen el suyo. Con Elastic Email, crea un usuario SMTP en su panel, verifica el dominio del remitente con los registros SPF y DKIM que te indique, pulsa «Llenar con Elastic Email» y pega el usuario y la clave.',
        '«Probar y guardar» pide tu código del segundo factor y primero envía un correo de prueba a tu dirección con esos mismos datos: si no sale, no se guarda nada. La clave se guarda cifrada y no se vuelve a mostrar. Arriba ves si se usa este correo o el del archivo del servidor, el último envío correcto y el último error. «Quitar» vuelve al correo del archivo del servidor.',
        'Cada organización elige en Configuración › Correo: usar este correo (sus correos salen desde la dirección de la plataforma con el nombre de la organización), poner su propio servidor o solo registrar los correos sin enviarlos.',
      ], 'correoPlataforma'),
      P('Consumo de IA por proyecto', [
        'En Configuración › IA › Consumo por proyecto ves cuánta IA usó cada proyecto en el mes, en tokens y en dólares estimados, y por cada IA. Cada proyecto puede tener su propio tope, siempre dentro del de la organización.',
        'Al 80 % del tope se avisa al líder del proyecto; al 100 % se detienen solo los análisis de ese proyecto, que quedan «Detenida por tope» y se reanudan con «Reanudar» después de subir el tope.',
      ], 'consumoIa'),
      P('Modo de la instalación', [
        'En Plataforma › General eliges cómo se usa la instalación. En «Uso interno» la empresa supervisa sus propios proyectos: se ocultan el registro público, la prueba gratuita, Plan y pagos, Negocio y planes, Cobros y facturación y los textos legales del registro, y sus direcciones responden «no existe». Los cobros programados dejan de correr y ninguna cuenta queda en solo lectura, salvo las que su cliente cerró.',
        'El cambio pide tu código del segundo factor y queda en la bitácora. No se borra nada: al pasar de nuevo a SaaS los planes, pagos y comprobantes aparecen igual que antes.',
      ], 'plataformaGeneral'),
      P('Cada organización con su marca', ['Cada organización ve su propio nombre, logo y colores. Esta es Comercial Andina con los suyos.'], 'marcaAndina'),
      P('El primer superadministrador', ['Lo crea el equipo técnico con un comando del servidor. Le llega un correo para crear su contraseña; nadie más la conoce.']),
      P('Tus datos no se muestran', ['Aunque seas Administrador de una organización, no apareces en sus listas de usuarios, equipos, menciones ni como posible auditor o revisor. En las bitácoras tus acciones salen como «Superadministrador». Los demás superadministradores tampoco te ven en Plataforma › Usuarios; solo tú ves tu nombre.']),
      ...ADMIN,
    ],
    coming: [['Monitor externo y copia en otro servidor', 'Pendiente de la empresa']],
  },
  {
    file: 'Manual-Administrador',
    name: 'Administrador de la organización',
    intro: 'Configura su organización: usuarios, roles, apariencia, correo y seguridad de acceso. Por defecto debe usar segundo factor.',
    sections: [...ADMIN, ...PLAN_Y_PAGOS, ...LEAD.slice(0, 1)],
    coming: [],
  },
  {
    file: 'Manual-Lider-de-proyecto',
    name: 'Líder de proyecto',
    intro: 'Dirige sus proyectos: equipo, sprints, flujo y entregas. En la organización tiene el rol «Líder de proyectos» (puede crear proyectos); en sus proyectos, el rol «Líder de proyecto».',
    sections: [P('Dashboard', ['Al entrar ves tus incidencias abiertas, los hallazgos con plazo vencido, las entregas de los próximos 14 días, los proyectos en rojo y el avance de cada proyecto con su semáforo. Cada número lleva a su lista.', 'Elige el periodo (7, 30 o 90 días, o la versión actual): cada indicador se compara con el periodo anterior y dice cómo se calcula. «Requiere atención» junta lo vencido, lo bloqueado y los hallazgos críticos, cada uno con su acción. Con «Ordenar bloques» subes, bajas u ocultas cada bloque.'], 'inicioLider'), ...LEAD, ...CODE_LEAD, ...SEC_LEAD, ...DELIVERY_LEAD, ...PLAN_LEAD, ...COLLAB_LEAD, ...S7B_S10, ...WORK, ...PLAN_WORK, ...CODE_WORK, RIESGO_IA, ASISTENTE_HALLAZGO, COBERTURA, MODELO_AMENAZAS, ...AI_LEAD],
    coming: [],
  },
  {
    file: 'Manual-Desarrollador',
    name: 'Desarrollador',
    intro: 'Trabaja sus incidencias y corrige los hallazgos de seguridad que le asignan.',
    sections: [...WORK, ...CODE_WORK, P('Seguridad del proyecto', ['Ves el resumen de seguridad, los activos y los escaneos. Puedes lanzar un escaneo o subir resultados; los activos, las cartas y el token del CI los administra el líder.'], 'escaneosDev'), ...PLAN_WORK, P('Archivos y adjuntos', ['Adjunta archivos a tus incidencias desde su ficha o en Archivos. Pasan por el antivirus antes de poder abrirse.'], 'archivosDev'), P('Atender tus hallazgos', ['En Seguridad › Hallazgos filtra los que tienen el plazo vencido o por vencer. Asígnatelo, corrígelo y márcalo como corregido (o termina la incidencia vinculada): el próximo escaneo lo confirma y lo cierra. Si el escaneo lo vuelve a ver, se reabre. No puedes aceptar riesgos ni marcar falsos positivos: pídeselo al líder.'], 'hallazgosDev'), P('Registrar despliegues', ['Puedes registrar despliegues en Desarrollo y Staging. Producción la registra el líder con su segundo factor.'], 'entornos'), ASISTENTE_HALLAZGO],
    coming: [],
  },
  {
    file: 'Manual-QA-y-Revision',
    name: 'QA y Área de revisión',
    intro: 'Prueba las versiones y verifica cada punto del Estándar mínimo antes de pasar a Producción. El Área de revisión ve todos los proyectos de la organización y la bitácora.',
    sections: [
      P('Verificar en el flujo', ['QA puede mover incidencias a «Hecho» y marcar los criterios de aceptación aunque no pueda editar su contenido. Si una transición requiere aprobación, queda registrado quién aprobó.'], 'listaQa'),
      ...WORK,
      ...CODE_WORK,
      P('Seguridad', ['QA ve la seguridad de sus proyectos y puede lanzar escaneos o subir resultados. El Área de revisión ve la seguridad de todos los proyectos.'], 'seguridadQa'),
      P('Aprobar puertas del ciclo de vida', ['QA y el Área de revisión aprueban las puertas manuales (por ejemplo «Pruebas de QA aprobadas») y avanzan la fase cuando todo cumple.'], 'cicloQa'),
      P('Ciclo de vida de todos los proyectos', ['En el menú Ciclo de vida ves la fase de cada proyecto, cuántas puertas cumplen y qué lo está frenando.'], 'cicloGeneral'),
      P('Verificar la entrega', ['QA marca los puntos manuales del Estándar mínimo con su evidencia (texto y enlace, o un PDF o imagen de hasta 10 MB) para la versión. Los puntos automáticos no se marcan a mano: salen de los escaneos y del CI.'], 'entregaQa'),
      P('Semáforo de entregas', ['El Área de revisión ve en Entregas qué proyectos pueden pasar a Producción (verde), cuáles tienen evidencia pendiente (ámbar) y cuáles fallan (rojo), con su próxima versión, los puntos pendientes y los hallazgos que bloquean. Tres días antes de cada entrega con pendientes llega un aviso.', 'Solo el Área de revisión y el Administrador pueden forzar una entrega en rojo, con un motivo de al menos 20 caracteres y su código del segundo factor; también pueden aceptar riesgos en cualquier proyecto.'], 'semaforo'),
      PROVEEDORES,
      P('Bitácora', ['El Área de revisión ve todos los proyectos (aunque sean privados) y puede consultar la bitácora de la organización en Configuración · Auditoría. Puede comentar, pero no editar.'], 'bitacora'),
    ],
    coming: [],
  },
  {
    file: 'Manual-Auditor',
    name: 'Auditor y Revisor de auditoría',
    intro: 'Ejecuta auditorías con normas, evalúa controles y emite el informe con QR. Son roles de proyecto: se asignan en cada proyecto auditado.',
    sections: [...AUDIT, PROVEEDORES],
    coming: [],
  },
  {
    file: 'Manual-Cliente',
    name: 'Cliente y Cliente auditado',
    intro: 'Sigue el avance de su proyecto y, si contrató auditoría, ve sus informes en el portal.',
    sections: [
      P('Seguir el proyecto', ['Con el rol «Cliente / Observador» ves el proyecto y sus incidencias y puedes comentar, pero no crear ni cambiar incidencias.'], 'resumen'),
      P('Versiones y entornos', ['Ves las versiones con su fecha y en Ciclo de vida · Entornos y despliegues qué versión está instalada en cada entorno. El código del proyecto no se muestra a los clientes.'], 'versiones'),
      P('Portal del cliente', ['Con el rol «Cliente auditado» ves en Portal del cliente las auditorías que el auditor marcó como visibles: dictamen, puntaje, vigencia, hallazgos abiertos con su plazo (sin código ni archivos) y los comentarios con el auditor. Descarga el informe en PDF y, con «Verificar», abre la página pública del QR.'], 'portal'),
      P('Verificar un informe', ['Cualquier persona que reciba el PDF puede escanear su QR, sin cuenta. La página muestra si el informe está vigente, vencido, reemplazado o revocado, el dictamen, la vigencia y la huella SHA-256: si coincide con la del PDF, el documento no fue modificado.']),
    ],
    coming: [],
  },
]
