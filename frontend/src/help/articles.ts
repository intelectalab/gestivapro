import type { Me } from '../lib/session'

/**
 * Artículos del Centro de ayuda. Cada pantalla abre el suyo con el botón «?» de la cabecera
 * (ver `match`: direcciones que lo abren; el primero que coincide gana, así que van de lo más
 * específico a lo más general). `goto` es la pantalla del artículo; «:key» se cambia por el
 * proyecto desde donde se abrió la ayuda.
 */
export type HelpArticle = {
  slug: string
  title: string
  cat: string
  aud: string
  intro: string
  steps: string[]
  fail: string
  goto?: string
  code?: string
  evidence?: string
  match?: RegExp[]
  show?: (me: Me) => boolean
}

const isPlatform = (me: Me) => me.user.is_platform_admin
const canSettings = (me: Me) => me.permissions.includes('settings_manage')
const canUsers = (me: Me) => me.permissions.includes('users_manage')
const canAudit = (me: Me) => me.permissions.includes('audit_log_view')

export const CATEGORIES = ['Seguridad y entrega', 'Estándar mínimo · Seguridad', 'Estándar mínimo · Funcionamiento', 'Primeros pasos', 'Proyectos e incidencias', 'Código y ciclo de vida', 'Configuración', 'Plataforma'] as const

const STD = 'Seguridad y entrega'
const SEC = 'Estándar mínimo · Seguridad'
const FUN = 'Estándar mínimo · Funcionamiento'

/** Pie común de los puntos manuales del Estándar mínimo. */
const manualSteps = (check: string): string[] => [
  `Revisa la versión: ${check}`,
  'En el proyecto, entra a Entrega, busca el punto y pulsa «Marcar con evidencia».',
  'Escribe qué revisaste y adjunta la evidencia (enlace, PDF o captura de hasta 10 MB).',
  'La evidencia vale solo para esa versión: en la siguiente hay que volver a marcarlo.',
]

export const ARTICLES: HelpArticle[] = [
  // ——— Seguridad y entrega (pantallas de S5) ———
  {
    slug: 'estandar-minimo',
    title: 'Estándar mínimo de entrega',
    cat: STD,
    aud: 'todos',
    goto: '/proyectos/:key/entrega',
    match: [/^\/proyectos\/[^/]+\/entrega/],
    intro: 'Son 21 puntos (14 de seguridad y 7 de funcionamiento) que toda versión debe cumplir antes de pasar a Producción. Recogen los problemas que más aparecen en una prueba de intrusión.',
    steps: [
      'Abre el proyecto y entra a Entrega. Se evalúa la versión en curso que tiene fecha de entrega.',
      'Los puntos automáticos se calculan con los hallazgos abiertos y el último escaneo web. Si no hay escaneo web de los últimos 30 días, el punto queda «Sin evidencia» (ámbar), nunca en verde.',
      'Los puntos manuales se marcan con «Marcar con evidencia»: un texto y un enlace, PDF o imagen.',
      'Rojo: algún punto falla. Ámbar: hay puntos sin evidencia. Verde: los 21 cumplen y la versión puede pasar a Producción.',
    ],
    fail: 'si hay una urgencia, quien tiene el permiso «Forzar entrega» puede liberar con un motivo escrito y su código del segundo factor; queda en la bitácora.',
  },
  {
    slug: 'forzar-entrega',
    title: 'Forzar una entrega con puntos pendientes',
    cat: STD,
    aud: 'Área de revisión y administradores',
    goto: '/proyectos/:key/entrega',
    intro: 'Con el semáforo en rojo, o con un hallazgo abierto de prioridad alta o mayor, no se puede registrar un despliegue a Producción. Forzar la entrega es la salida para una urgencia, y queda registrada.',
    steps: [
      'Necesitas el permiso «Forzar entrega». De fábrica lo tienen el Área de revisión y el Administrador, no el líder: quien entrega no se autoriza a sí mismo.',
      'En Entrega pulsa «Forzar entrega…».',
      'Escribe el motivo (mínimo 20 caracteres): qué se corrige después y cuándo.',
      'Confirma con el código de tu app autenticadora.',
      'El motivo queda en la bitácora del ciclo de vida y en la auditoría de la organización.',
    ],
    fail: 'si no ves el botón, pide el permiso al Administrador. Si el código no pasa, espera el siguiente: cada código se usa una sola vez.',
  },
  {
    slug: 'hallazgos',
    title: 'Lista de hallazgos',
    cat: STD,
    aud: 'todos',
    goto: '/proyectos/:key/seguridad/hallazgos',
    match: [/^\/proyectos\/[^/]+\/seguridad\/hallazgos\/?$/],
    intro: 'Todos los problemas que encontraron los escáneres en los activos del proyecto, uno por cada problema aunque lo vean varios escaneos.',
    steps: [
      'Filtra por estado, prioridad, categoría (código, secretos, dependencias, web), activo, plazo o punto del Estándar.',
      'Los estados son: Nuevo → En corrección → Corregido (por verificar) → Cerrado. Aparte están «Falso positivo» y «Riesgo aceptado».',
      'Marca varios para asignarlos, crear una incidencia por cada uno o cambiarles el estado.',
      'Abre uno para ver dónde está, por qué tiene esa prioridad y cómo corregirlo.',
    ],
    fail: 'si un hallazgo que corregiste sigue abierto, es normal: solo el siguiente escaneo lo cierra de verdad.',
  },
  {
    slug: 'atender-hallazgo',
    title: 'Atender un hallazgo',
    cat: STD,
    aud: 'todos',
    goto: '/proyectos/:key/seguridad/hallazgos',
    match: [/^\/proyectos\/[^/]+\/seguridad\/hallazgos\/.+/],
    intro: 'La ficha del hallazgo explica qué es, dónde está, por qué tiene su prioridad, cuándo vence el plazo y qué punto del Estándar bloquea.',
    steps: [
      'Lee la explicación en español, la ubicación (archivo y línea, o dirección web) y la recomendación.',
      'Asigna un responsable: el hallazgo pasa a «En corrección».',
      'Crea la incidencia para corregirlo: se crea un «Error» con la etiqueta seguridad, vinculado al hallazgo.',
      'Al cerrar la incidencia, o con «Marcar corregido», el hallazgo queda «Corregido (por verificar)».',
      'El siguiente escaneo lo cierra si ya no lo ve. Si lo vuelve a ver, se reabre solo.',
    ],
    fail: 'si crees que no es un problema real, márcalo como falso positivo con una justificación (necesitas «Aceptar riesgos»).',
  },
  {
    slug: 'falso-positivo-y-riesgo',
    title: 'Falso positivo y riesgo aceptado',
    cat: STD,
    aud: 'líderes y Área de revisión',
    goto: '/proyectos/:key/seguridad/hallazgos',
    intro: 'Dos formas de sacar un hallazgo de la lista sin corregirlo. Las dos piden justificación y quedan en el historial.',
    steps: [
      'Falso positivo: el escáner se equivocó. Ese hallazgo exacto queda silenciado y sigue visible con el filtro «Todos».',
      'Riesgo aceptado: el problema es real, pero se decide no corregirlo por ahora. Lleva fecha de vencimiento, como máximo 365 días.',
      'Las dos necesitan el permiso «Aceptar riesgos» (Líder del proyecto y Área de revisión de fábrica).',
      'Cuando vence un riesgo aceptado, el hallazgo vuelve a abrirse solo y se avisa al responsable.',
    ],
    fail: 'si no ves la opción, pide el permiso a tu líder de proyecto.',
  },
  {
    slug: 'plazos-de-correccion',
    title: 'Plazos de corrección (SLA)',
    cat: STD,
    aud: 'todos',
    goto: '/proyectos/:key/seguridad/hallazgos',
    intro: 'Cada hallazgo tiene un plazo según su prioridad, contado desde la primera vez que se vio.',
    steps: [
      'De fábrica: crítica 7 días, alta 30, media 90 y baja 180.',
      'El administrador los cambia en Configuración › Seguridad y entrega. El cambio vale para los hallazgos nuevos.',
      'Tres días antes del vencimiento se avisa al responsable; al vencer, se avisa otra vez y aparece en «Vencidos».',
      'La prioridad sube con el catálogo KEV (siempre crítica), con EPSS alto y con la criticidad del activo; el motivo se ve en la ficha.',
    ],
    fail: 'si un plazo no se puede cumplir, documenta el motivo y, si corresponde, acepta el riesgo con fecha.',
  },
  {
    slug: 'semaforo',
    title: 'Semáforo de entregas',
    cat: STD,
    aud: 'Área de revisión y líderes',
    goto: '/entregas',
    match: [/^\/entregas/],
    intro: 'Muestra qué proyectos pueden pasar a Producción, cuáles no y qué entregas vienen.',
    steps: [
      'Rojo: algún punto del Estándar falla porque hay un hallazgo abierto. Ámbar: faltan evidencias. Verde: listo.',
      'Filtra por las entregas de esta semana o solo las que están en rojo.',
      'Abre un proyecto para ver qué puntos faltan y qué hallazgos bloquean.',
      'Tres días antes de cada entrega con puntos pendientes se avisa al líder y al Área de revisión.',
    ],
    fail: 'si un proyecto no aparece, revisa que tenga marcado «Aplicar el Estándar mínimo» en su configuración y una versión con fecha.',
  },
  {
    slug: 'config-seguridad-entrega',
    title: 'Configurar seguridad y entrega',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/seguridad',
    match: [/^\/configuracion\/seguridad/, /^\/configuracion\/estandar/],
    show: canSettings,
    intro: 'Valores de toda la organización: plazos de corrección, cómo se calcula la prioridad, qué bloquea una entrega y límites de los escaneos.',
    steps: [
      'Plazos (SLA) por prioridad, en días.',
      'Umbrales de prioridad: CVSS y EPSS. Lo que está en el catálogo KEV siempre es crítico.',
      'Desde qué prioridad un hallazgo abierto bloquea Producción y cuántos días antes se avisa de una entrega.',
      'Tiempo máximo de escaneo, días que se guardan los archivos crudos y tamaño máximo de un resultado.',
      'Cada cambio queda en la auditoría con el valor anterior y el nuevo.',
    ],
    fail: 'los cambios se aplican a los hallazgos nuevos; los que ya existen conservan su plazo.',
  },
  {
    slug: 'avisos',
    title: 'Avisos y preferencias',
    cat: 'Primeros pasos',
    aud: 'todos',
    goto: '/notificaciones',
    match: [/^\/notificaciones/],
    intro: 'La campana muestra los avisos; algunos también llegan por correo.',
    steps: [
      'Llegan al momento: hallazgo crítico nuevo, cuenta bloqueada e ingreso desde un equipo nuevo.',
      'Llegan en un resumen diario a las 8:00: plazos por vencer o vencidos y entregas en rojo o ámbar.',
      'En Mi cuenta puedes apagar el correo por tipo de aviso. Los de seguridad de tu cuenta no se apagan.',
      '«Marcar todas como leídas» limpia la campana.',
    ],
    fail: 'si no llegan correos, pide al administrador que revise Configuración › Correo.',
  },
  {
    slug: 'dashboard',
    title: 'Tu inicio (dashboard)',
    cat: 'Primeros pasos',
    aud: 'todos',
    goto: '/',
    match: [/^\/$/],
    intro: 'La pantalla de inicio resume lo que te toca según tu rol.',
    steps: [
      'Cuatro números: tus incidencias abiertas, hallazgos vencidos, entregas próximas y proyectos en rojo.',
      'Debajo, el avance de cada proyecto con su semáforo de entrega.',
      'Pulsa un número o un proyecto para ir al detalle.',
    ],
    fail: 'si ves todo en cero, puede que todavía no participes en ningún proyecto: pide a un líder que te agregue.',
  },
  {
    slug: 'copias-de-seguridad',
    title: 'Copias de seguridad y salud del sistema',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/copias',
    match: [/^\/plataforma\/copias/],
    show: isPlatform,
    intro: 'Cada día a las 2:00 se hace una copia cifrada de la base. Se guardan 14 diarias y 8 semanales, y cada semana se prueba una restauración.',
    steps: [
      '«Crear copia» hace una copia manual, por ejemplo antes de actualizar.',
      'Descargar una copia pide el código del segundo factor.',
      'La restauración se hace por comando en el servidor, no desde la web (ver el manual de instalación).',
      'El panel de salud revisa la base, la cola, el disco y la última copia; si algo falla, avisa por correo al superadministrador.',
      'La lista de errores agrupa los errores repetidos con su primera y última vez.',
    ],
    fail: 'si la prueba de restauración sale en rojo, no esperes: revisa el registro y crea una copia manual nueva.',
  },

  // ——— Estándar mínimo · Seguridad (S1 a S14) ———
  {
    slug: 'entrega-s1-secretos-expuestos',
    title: 'S1 · Sin claves, .env, .git ni copias accesibles',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Revisa que ninguna clave quede en el código y que la web no deje descargar archivos sensibles como .env, la carpeta .git o copias .zip/.sql.',
    steps: [
      'Automático: no debe haber hallazgos abiertos de secretos (Gitleaks) ni la alerta de ZAP de archivos ocultos expuestos.',
      'Saca las claves del código y guárdalas en variables de entorno o en los secretos del CI.',
      'Si una clave llegó al repositorio, cámbiala: borrarla del código no basta, sigue en el historial.',
      'Configura el servidor para que la carpeta pública sea solo public/.',
    ],
    code: '# Nginx: nada que empiece con punto\nlocation ~ /\\. { deny all; }\n\n# Laravel: el sitio apunta a /public, nunca a la raíz del proyecto',
    fail: 'si Gitleaks marca una clave de prueba, márcala como falso positivo con la justificación.',
  },
  {
    slug: 'entrega-s2-https-y-cabeceras',
    title: 'S2 · HTTPS y cabeceras de seguridad',
    cat: SEC,
    aud: 'desarrollo e infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'El sitio debe redirigir a HTTPS y enviar las cabeceras HSTS, CSP, X-Frame-Options y X-Content-Type-Options.',
    steps: [
      'Automático: el escaneo web (ZAP) no debe encontrar cabeceras faltantes.',
      'Redirige todo el tráfico http a https en el servidor.',
      'Agrega las cabeceras en el servidor o con un middleware.',
      'Vuelve a escanear la dirección web para que el punto se actualice.',
    ],
    code: "// Laravel: middleware que agrega las cabeceras\n$response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');\n$response->headers->set('X-Frame-Options', 'DENY');\n$response->headers->set('X-Content-Type-Options', 'nosniff');\n$response->headers->set('Content-Security-Policy', \"default-src 'self'\");",
    fail: 'si no hay escaneo web de los últimos 30 días, el punto queda «Sin evidencia»: registra la dirección y sube su carta de autorización.',
  },
  {
    slug: 'entrega-s3-cookies',
    title: 'S3 · Cookies con Secure, HttpOnly y SameSite',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Las cookies de sesión no deben poder leerse desde JavaScript ni viajar por http, y deben limitar el envío entre sitios.',
    steps: [
      'Automático: ZAP no debe encontrar cookies sin Secure, sin HttpOnly o sin SameSite.',
      'En Laravel ajusta config/session.php.',
      'Vuelve a escanear la dirección web.',
    ],
    code: "// config/session.php\n'secure' => true,\n'http_only' => true,\n'same_site' => 'lax',",
    fail: 'si una cookie la pone un servicio de terceros, documenta el caso y acepta el riesgo con fecha.',
  },
  {
    slug: 'entrega-s4-inyeccion-sql',
    title: 'S4 · Consultas parametrizadas, sin inyección SQL',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Nunca se une el texto que escribe el usuario dentro de una consulta SQL. Se usan consultas preparadas.',
    steps: [
      'Automático: no debe haber hallazgos abiertos CWE-89 ni la alerta de inyección SQL de ZAP.',
      'Busca las consultas que concatenan variables y cámbialas por parámetros.',
      'En Laravel usa el constructor de consultas o Eloquent; con DB::raw pasa siempre los valores aparte.',
    ],
    code: "// Mal\n$sql = \"SELECT * FROM pagos WHERE referencia LIKE '%\" . $_GET['q'] . \"%'\";\n\n// Bien (PDO)\n$st = $db->prepare('SELECT * FROM pagos WHERE referencia LIKE ?');\n$st->execute(['%' . $q . '%']);\n\n// Bien (Laravel)\nPago::where('referencia', 'like', '%' . $q . '%')->get();",
    fail: 'si el hallazgo sigue abierto después de corregir, espera el siguiente escaneo: él lo cierra.',
  },
  {
    slug: 'entrega-s5-xss',
    title: 'S5 · Salida escapada, sin XSS',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Todo lo que viene del usuario se escapa antes de mostrarse, para que no se pueda inyectar código en la página.',
    steps: [
      'Automático: no debe haber hallazgos abiertos CWE-79/80 ni alertas de XSS de ZAP.',
      'En Blade usa {{ }} y evita {!! !!} con datos del usuario.',
      'En React no uses dangerouslySetInnerHTML con texto del usuario.',
      'Si necesitas HTML enriquecido, límpialo con una lista blanca.',
    ],
    code: '{{-- Bien: se escapa --}}\n<p>{{ $comentario }}</p>\n\n{{-- Mal: se imprime tal cual --}}\n<p>{!! $comentario !!}</p>',
    fail: 'si el motor marca una salida que ya está escapada, márcala como falso positivo explicando por qué.',
  },
  {
    slug: 'entrega-s6-csrf',
    title: 'S6 · Token CSRF en formularios',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Cada formulario que cambia datos lleva un token que impide que otro sitio lo envíe en nombre del usuario.',
    steps: [
      'Automático: no debe haber hallazgos abiertos CWE-352 ni la alerta de formularios sin token de ZAP.',
      'En Blade agrega @csrf a cada formulario.',
      'No excluyas rutas del middleware de CSRF salvo los webhooks firmados.',
    ],
    code: '<form method="POST" action="/pagos">\n  @csrf\n  ...\n</form>',
    fail: 'si una API usa tokens en la cabecera y no cookies, documéntalo y marca falso positivo.',
  },
  {
    slug: 'entrega-s7-idor',
    title: 'S7 · Cada registro se valida contra su dueño (sin IDOR)',
    cat: SEC,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/entrega',
    intro: 'Cambiar un número en la dirección (por ejemplo /facturas/15 por /facturas/16) no debe mostrar datos de otra persona.',
    steps: manualSteps('con dos usuarios de prueba, intenta abrir, editar y borrar registros del otro cambiando el id en la dirección y en la API. Todo debe responder 403 o 404.'),
    code: "// Laravel: política por registro\npublic function view(User $user, Factura $factura): bool\n{\n    return $factura->user_id === $user->id;\n}\n// En el controlador\n$this->authorize('view', $factura);",
    evidence: 'Lista de pantallas y rutas probadas con el resultado (403/404), o el enlace a las pruebas automáticas que lo comprueban.',
    fail: 'si algún id ajeno se abre, crea una incidencia crítica y no marques el punto.',
  },
  {
    slug: 'entrega-s8-limite-de-intentos',
    title: 'S8 · Límite de intentos en login y recuperación',
    cat: SEC,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/entrega',
    intro: 'Tras varios intentos fallidos, el ingreso y la recuperación de clave se frenan por un tiempo, para impedir que se adivinen contraseñas.',
    steps: manualSteps('intenta ingresar con una clave equivocada varias veces seguidas y pide la recuperación varias veces. Debe bloquearse o frenarse.'),
    code: "// Laravel: límite en la ruta\nRoute::post('/login', ...)->middleware('throttle:5,1');",
    evidence: 'Captura del mensaje de bloqueo y la configuración del límite (intentos y minutos).',
    fail: 'si no se bloquea, crea una incidencia alta antes de marcar el punto.',
  },
  {
    slug: 'entrega-s9-contrasenas',
    title: 'S9 · Contraseñas con bcrypt o argon2, sin claves por defecto',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Las contraseñas se guardan con un algoritmo lento (bcrypt o argon2) y no existen usuarios con claves conocidas como admin/admin.',
    steps: [
      'Parte automática: no debe haber hallazgos abiertos de cifrado débil o claves en el código (CWE-327, 328, 916, 798).',
      'Parte manual: revisa que no queden usuarios de prueba ni claves por defecto en Producción y marca el punto con evidencia.',
      'En Laravel usa Hash::make; nunca md5 ni sha1 para contraseñas.',
    ],
    code: "$user->password = Hash::make($request->password);\n// Al verificar\nHash::check($request->password, $user->password);",
    evidence: 'Captura de la configuración de hashing y confirmación de que se eliminaron los usuarios de prueba.',
    fail: 'si aparece un usuario por defecto, bórralo o cámbiale la clave antes de marcar.',
  },
  {
    slug: 'entrega-s10-subida-de-archivos',
    title: 'S10 · Subida de archivos validada y fuera de la carpeta pública',
    cat: SEC,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/entrega',
    intro: 'Los archivos que sube la gente se revisan por tipo y tamaño y se guardan donde la web no los pueda ejecutar.',
    steps: manualSteps('intenta subir un archivo .php renombrado, uno muy grande y uno con extensión permitida pero contenido distinto. Todos deben rechazarse.'),
    code: "$request->validate(['archivo' => ['required', 'file', 'mimes:pdf,jpg,png', 'max:10240']]);\n$path = $request->file('archivo')->store('adjuntos'); // disco local, no public",
    evidence: 'Captura de los rechazos y dónde se guardan los archivos.',
    fail: 'si un archivo se puede abrir desde la web con su dirección directa, muévelo fuera de public.',
  },
  {
    slug: 'entrega-s11-errores',
    title: 'S11 · Errores sin rutas, consultas ni versiones',
    cat: SEC,
    aud: 'desarrollo e infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'Cuando algo falla, el usuario ve un mensaje simple; los detalles técnicos van solo al registro de errores.',
    steps: [
      'Automático: ZAP no debe encontrar mensajes de error con detalles ni versiones del servidor.',
      'En Producción deja APP_DEBUG=false.',
      'Oculta la versión del servidor y de PHP en las cabeceras.',
    ],
    code: "# .env de Producción\nAPP_DEBUG=false\n\n# php.ini\nexpose_php = Off\n\n# Nginx\nserver_tokens off;",
    fail: 'si sigue apareciendo, revisa que no haya un manejador de errores propio que imprima la excepción.',
  },
  {
    slug: 'entrega-s12-dependencias',
    title: 'S12 · Dependencias sin vulnerabilidades críticas o altas',
    cat: SEC,
    aud: 'desarrollo',
    goto: '/proyectos/:key/entrega',
    intro: 'Las librerías que usa el proyecto (Composer, npm, imágenes Docker) no deben tener vulnerabilidades conocidas críticas o altas.',
    steps: [
      'Automático: no debe haber hallazgos abiertos de dependencias (Trivy) con severidad alta o crítica.',
      'Actualiza a la versión corregida que indica la ficha del hallazgo.',
      'Corre composer update o npm update de esa librería y vuelve a escanear.',
    ],
    code: 'composer update vendor/paquete --with-dependencies\nnpm install paquete@version-corregida',
    fail: 'si no hay versión corregida todavía, acepta el riesgo con fecha y una medida que lo reduzca.',
  },
  {
    slug: 'entrega-s13-cors-y-directorios',
    title: 'S13 · CORS restringido y sin listado de directorios',
    cat: SEC,
    aud: 'desarrollo e infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'Solo los dominios propios pueden llamar a la API desde el navegador, y el servidor no muestra el contenido de las carpetas.',
    steps: [
      'Automático: ZAP no debe encontrar CORS abierto a cualquier origen ni listados de carpetas.',
      'En Laravel limita allowed_origins en config/cors.php.',
      'Desactiva el listado de directorios en el servidor.',
    ],
    code: "// config/cors.php\n'allowed_origins' => ['https://app.midominio.pe'],\n\n# Nginx\nautoindex off;",
    fail: 'si una API es pública a propósito, documéntalo y acepta el riesgo.',
  },
  {
    slug: 'entrega-s14-aislamiento-saas',
    title: 'S14 · En SaaS, una empresa nunca ve datos de otra',
    cat: SEC,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/entrega',
    intro: 'En un sistema multiempresa, cada empresa ve solo lo suyo, aunque cambie ids en la dirección o en la API.',
    steps: manualSteps('crea dos empresas de prueba y, con un usuario de la primera, intenta leer y cambiar datos de la segunda por la pantalla, la API y las exportaciones.'),
    code: "// Laravel: alcance global por empresa\nprotected static function booted(): void\n{\n    static::addGlobalScope('empresa', fn ($q) => $q->where('empresa_id', auth()->user()->empresa_id));\n}",
    evidence: 'Informe de las pruebas con dos empresas (rutas probadas y resultado) o enlace a las pruebas automáticas.',
    fail: 'si se cruza un solo dato, es crítico: crea la incidencia y bloquea la entrega.',
  },

  // ——— Estándar mínimo · Funcionamiento (F1 a F7) ———
  {
    slug: 'entrega-f1-pruebas-criticas',
    title: 'F1 · Pruebas de los flujos críticos pasando',
    cat: FUN,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/codigo/ci',
    intro: 'Las pruebas automáticas de lo más importante (ingreso, pago, registro principal) pasan en el CI.',
    steps: [
      'Automático: la última ejecución del CI en la rama principal debe estar en verde.',
      'Conecta el repositorio en Código (GitHub) para que el sistema lea el CI.',
      'Si falla, abre la ejecución en GitHub, corrige y vuelve a correr.',
    ],
    fail: 'sin repositorio conectado el punto queda «Sin evidencia».',
  },
  {
    slug: 'entrega-f2-carga',
    title: 'F2 · Prueba básica de carga',
    cat: FUN,
    aud: 'QA e infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'El sistema aguanta el uso que se espera (por ejemplo 50 personas a la vez) sin errores ni lentitud grave.',
    steps: manualSteps('con una herramienta como k6 o JMeter, simula el uso esperado en las pantallas principales y mide tiempos y errores.'),
    evidence: 'Reporte de la prueba: usuarios simulados, duración, tiempo de respuesta y porcentaje de errores.',
    fail: 'si hay errores con poca carga, revisa consultas lentas e índices antes de marcar.',
  },
  {
    slug: 'entrega-f3-copias',
    title: 'F3 · Copia automática y restauración probada',
    cat: FUN,
    aud: 'infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'Hay copias automáticas de la base y de los archivos, y alguien comprobó que se pueden restaurar.',
    steps: manualSteps('confirma que la copia corre sola cada día, que se guarda fuera del servidor y que restauraste una en una base de prueba.'),
    evidence: 'Captura de la programación de copias y del resultado de la restauración de prueba (fecha y tablas recuperadas).',
    fail: 'una copia que nunca se restauró no cuenta: haz la prueba antes de marcar.',
  },
  {
    slug: 'entrega-f4-monitoreo',
    title: 'F4 · Registro de errores y aviso de caída',
    cat: FUN,
    aud: 'infraestructura',
    goto: '/proyectos/:key/entrega',
    intro: 'Los errores quedan registrados y, si el sistema se cae, alguien se entera sin esperar a que llame un cliente.',
    steps: manualSteps('revisa que los errores se guarden (archivo diario o servicio), que exista una dirección de salud y que un monitor avise por correo o mensaje si deja de responder.'),
    evidence: 'Captura del monitor configurado y de un aviso de prueba recibido.',
    fail: 'si no hay monitor externo todavía, anótalo como pendiente con fecha.',
  },
  {
    slug: 'entrega-f5-validacion',
    title: 'F5 · Validación de formularios en el servidor',
    cat: FUN,
    aud: 'desarrollo y QA',
    goto: '/proyectos/:key/entrega',
    intro: 'Cada dato se valida en el servidor, no solo en el navegador, porque el navegador se puede saltar.',
    steps: manualSteps('envía formularios con campos vacíos, textos muy largos y formatos inválidos directamente a la API (sin la pantalla). Todos deben rechazarse con un mensaje claro.'),
    code: "$request->validate([\n    'email' => ['required', 'email', 'max:190'],\n    'monto' => ['required', 'numeric', 'min:0'],\n]);",
    evidence: 'Lista de formularios probados y captura de los mensajes de error.',
    fail: 'si un dato inválido se guarda, crea la incidencia antes de marcar.',
  },
  {
    slug: 'entrega-f6-navegadores',
    title: 'F6 · Funciona en celular y navegadores principales',
    cat: FUN,
    aud: 'QA',
    goto: '/proyectos/:key/entrega',
    intro: 'Las pantallas principales se ven y funcionan en celular, Chrome, Edge, Firefox y Safari.',
    steps: manualSteps('recorre los flujos principales en un celular y en los navegadores principales. Revisa que no haya desplazamiento lateral ni botones que no se puedan pulsar.'),
    evidence: 'Capturas en celular y escritorio, con la lista de navegadores y versiones probadas.',
    fail: 'si una pantalla no funciona en celular, regístrala como incidencia.',
  },
  {
    slug: 'entrega-f7-manuales',
    title: 'F7 · Manual de usuario y de despliegue entregados',
    cat: FUN,
    aud: 'líder del proyecto',
    goto: '/proyectos/:key/entrega',
    intro: 'El cliente recibe un manual de uso y el equipo de operación uno de instalación y despliegue.',
    steps: manualSteps('confirma que los manuales están actualizados a esta versión y que se entregaron.'),
    evidence: 'Los manuales en PDF o el enlace donde se entregaron.',
    fail: 'si el manual es de una versión anterior, actualízalo antes de marcar.',
  },

  // ——— Código y ciclo de vida (S3–S4) ———
  {
    slug: 'conectar-ci',
    title: 'Conectar el CI',
    cat: STD,
    aud: 'líderes y desarrollo',
    goto: '/proyectos/:key/seguridad/ci',
    match: [/^\/proyectos\/[^/]+\/seguridad\/ci/],
    intro: 'Así cada cambio del repositorio se escanea solo y los resultados llegan al proyecto.',
    steps: [
      'Crea un token de CI: solo sirve para subir resultados de este proyecto y vence en un año.',
      'Guárdalo como secreto del repositorio (no lo pegues en el código).',
      'Copia la plantilla de GitHub Actions o GitLab CI y súbela al repositorio.',
      'Haz un cambio y revisa que el escaneo aparezca en «Perfiles y escaneos».',
    ],
    fail: 'si no llega nada, revisa que el token no esté revocado ni vencido y que la dirección del sistema sea la correcta.',
  },
  {
    slug: 'activos-y-escaneos',
    title: 'Activos, perfiles y escaneos',
    cat: STD,
    aud: 'líderes y desarrollo',
    goto: '/proyectos/:key/seguridad/activos',
    match: [/^\/proyectos\/[^/]+\/seguridad\/(activos|escaneos)/],
    intro: 'Un activo es lo que se escanea: un repositorio, una dirección web, una imagen Docker o un ZIP.',
    steps: [
      'Registra el activo con su criticidad y entorno: la criticidad sube la prioridad de sus hallazgos.',
      'Para escanear una dirección web con ZAP, sube la carta de autorización en PDF con su vigencia.',
      'En el perfil eliges los motores, la frecuencia (diaria, semanal o manual) y el tiempo máximo.',
      '«Escanear ahora» lo deja en cola para el runner; también puedes subir resultados a mano.',
    ],
    fail: 'si un escaneo falla, abre su registro: suele ser el token de GitHub o la carta vencida.',
  },
  {
    slug: 'seguridad-resumen',
    title: 'Resumen de seguridad del proyecto',
    cat: STD,
    aud: 'todos',
    goto: '/proyectos/:key/seguridad',
    match: [/^\/proyectos\/[^/]+\/seguridad/],
    intro: 'Muestra los hallazgos abiertos por prioridad, los que están en el catálogo KEV, el último escaneo y el estado de cada activo.',
    steps: [
      'Revisa primero los críticos y los KEV: son los que se explotan hoy.',
      'Pulsa un número para ir a la lista de hallazgos filtrada.',
      'Revisa la fecha del último escaneo de cada activo.',
    ],
    fail: 'si todo está en cero y nunca hubo escaneos, registra un activo y conecta el CI.',
  },
  {
    slug: 'ciclo-de-vida',
    title: 'Ciclo de vida, fases y puertas',
    cat: 'Código y ciclo de vida',
    aud: 'líderes y Área de revisión',
    goto: '/proyectos/:key/ciclo',
    match: [/^\/proyectos\/[^/]+\/ciclo/, /^\/ciclo-de-vida/],
    intro: 'El proyecto avanza por fases; cada fase tiene puertas que deben cumplirse para pasar a la siguiente.',
    steps: [
      'Puertas manuales: las aprueba alguien con «Aprobar» o el Área de revisión.',
      'Puertas automáticas: CI en verde, despliegue en Staging, versión terminada.',
      'Puertas de seguridad: sin hallazgos abiertos que bloqueen y Estándar mínimo completo.',
      'En Entornos y despliegues se registra qué versión se instaló; Producción pide su permiso y el segundo factor.',
    ],
    fail: 'si una puerta automática falla, su detalle dice qué falta.',
  },
  {
    slug: 'codigo-github',
    title: 'Código (GitHub)',
    cat: 'Código y ciclo de vida',
    aud: 'líderes y desarrollo',
    goto: '/proyectos/:key/codigo',
    match: [/^\/proyectos\/[^/]+\/codigo/],
    intro: 'Conecta el repositorio para ver commits, pull requests, CI, releases y las métricas DORA.',
    steps: [
      'En Conexión pega el repositorio y un token de GitHub de solo lectura (o con escritura para crear ramas).',
      'Los commits y PR que mencionan la clave de una incidencia (por ejemplo PCL-87) quedan vinculados.',
      'La sincronización corre cada 5 minutos; «Sincronizar ahora» la adelanta.',
    ],
    fail: 'si no sincroniza, revisa que el token no haya vencido en GitHub.',
  },
  {
    slug: 'versiones',
    title: 'Versiones',
    cat: 'Código y ciclo de vida',
    aud: 'líderes',
    goto: '/proyectos/:key/versiones',
    match: [/^\/proyectos\/[^/]+\/versiones/],
    intro: 'Agrupan las incidencias que salen juntas. La versión en curso con fecha es la que evalúa el Estándar mínimo.',
    steps: [
      'Crea la versión con su fecha de entrega.',
      'Asigna las incidencias a la versión desde su ficha.',
      'Pásala a «En curso» cuando empiece y a «Liberada» cuando salga.',
    ],
    fail: 'una versión liberada o desplegada no se puede eliminar.',
  },

  // ——— Proyectos e incidencias (S2) ———
  {
    slug: 'incidencia',
    title: 'Trabajar una incidencia',
    cat: 'Proyectos e incidencias',
    aud: 'todos',
    goto: '/mi-trabajo',
    match: [/^\/proyectos\/[^/]+\/incidencias\//],
    intro: 'La ficha reúne descripción, criterios de aceptación, comentarios, código vinculado y su historial.',
    steps: [
      'Cambia el estado con el botón del flujo; algunas transiciones piden aprobación o criterios cumplidos.',
      'Edita los detalles en la columna derecha: responsable, prioridad, sprint, versión.',
      'Comenta para dejar constancia; el texto acepta formato simple.',
    ],
    fail: 'si no puedes mover el estado, la regla del flujo dice quién puede hacerlo.',
  },
  {
    slug: 'tablero-y-backlog',
    title: 'Backlog, tablero y listas',
    cat: 'Proyectos e incidencias',
    aud: 'todos',
    goto: '/proyectos/:key/tablero',
    match: [/^\/proyectos\/[^/]+\/(backlog|tablero|lista|tabla)/],
    intro: 'Cuatro formas de ver las incidencias del proyecto.',
    steps: [
      'Backlog: ordena por prioridad y arma los sprints arrastrando.',
      'Tablero: mueve las tarjetas entre columnas; se actualiza cada 30 segundos.',
      'Lista y Tabla: filtra, ordena y exporta a CSV para Excel.',
    ],
    fail: 'si una tarjeta no se mueve, revisa las reglas del flujo o tus permisos en el proyecto.',
  },
  {
    slug: 'equipo-del-proyecto',
    title: 'Equipo del proyecto',
    cat: 'Proyectos e incidencias',
    aud: 'líderes',
    goto: '/proyectos/:key/equipo',
    match: [/^\/proyectos\/[^/]+\/equipo/],
    intro: 'Quién participa y con qué rol: Líder, Desarrollador, Analista, QA, Cliente, Auditor.',
    steps: [
      'Agrega a una persona de la organización o invita a alguien nuevo por correo.',
      'Elige su rol de proyecto: define qué puede hacer dentro.',
      'Quita a alguien cuando deja el proyecto; su historial se conserva.',
    ],
    fail: 'si no puedes agregar, necesitas «Administrar» en el proyecto.',
  },
  {
    slug: 'config-proyecto',
    title: 'Configurar el proyecto',
    cat: 'Proyectos e incidencias',
    aud: 'líderes',
    goto: '/proyectos/:key/configuracion/general',
    match: [/^\/proyectos\/[^/]+\/configuracion/],
    intro: 'Datos generales, flujo de trabajo, etiquetas, campos e integraciones del proyecto.',
    steps: [
      'General: nombre, visibilidad, si aplica el Estándar mínimo, archivar.',
      'Flujo: estados y reglas de quién puede mover, aprobación y criterios.',
      'Integraciones: webhooks firmados y Slack, con botón «Probar».',
    ],
    fail: 'un proyecto archivado es de solo lectura; reactívalo para cambiarlo.',
  },
  {
    slug: 'resumen-proyecto',
    title: 'Resumen del proyecto',
    cat: 'Proyectos e incidencias',
    aud: 'todos',
    goto: '/proyectos/:key/resumen',
    match: [/^\/proyectos\/[^/]+(\/resumen|\/actividad)?\/?$/],
    intro: 'Avance, sprint actual, incidencias por estado y la actividad reciente del proyecto.',
    steps: [
      'Revisa el avance del sprint y lo que está bloqueado.',
      'En Actividad ves quién cambió qué y cuándo.',
    ],
    fail: 'si no ves el proyecto, pide a su líder que te agregue al equipo.',
  },
  {
    slug: 'proyectos',
    title: 'Proyectos y plantillas',
    cat: 'Proyectos e incidencias',
    aud: 'todos',
    goto: '/proyectos',
    match: [/^\/proyectos/],
    intro: 'La lista de proyectos que puedes ver y cómo crear uno nuevo.',
    steps: [
      '«Nuevo proyecto» lo puede crear el Administrador o un Líder de proyectos.',
      'Elige una plantilla (Scrum, Kanban, Cascada o una propia) y el modelo de ciclo de vida.',
      'Deja marcado «Aplicar el Estándar mínimo» si el proyecto llegará a Producción.',
    ],
    fail: 'la clave del proyecto (2 a 10 mayúsculas) no se puede cambiar después.',
  },
  {
    slug: 'mi-trabajo',
    title: 'Mi trabajo',
    cat: 'Primeros pasos',
    aud: 'todos',
    goto: '/mi-trabajo',
    match: [/^\/mi-trabajo/],
    intro: 'Todas las incidencias asignadas a ti, de todos tus proyectos.',
    steps: ['Ordénalas por vencimiento o prioridad.', 'Abre una para trabajarla o cambiarle el estado.'],
    fail: 'si falta una incidencia, revisa que esté asignada a ti.',
  },

  // ——— Primeros pasos y cuenta (S1) ———
  {
    slug: 'mi-cuenta',
    title: 'Mi cuenta y segundo factor',
    cat: 'Primeros pasos',
    aud: 'todos',
    goto: '/mi-cuenta',
    match: [/^\/mi-cuenta/],
    intro: 'Tus datos, tu contraseña, el segundo factor, las sesiones abiertas y tus preferencias de avisos.',
    steps: [
      'Activa el segundo factor con una app autenticadora y guarda los 8 códigos de recuperación.',
      'Cambia tu contraseña: mínimo 12 caracteres y no puede ser una de las comunes.',
      'Cierra las sesiones de equipos que no reconoces.',
    ],
    fail: 'si perdiste el celular, ingresa con un código de recuperación y vuelve a activar el segundo factor.',
  },
  {
    slug: 'ingresar',
    title: 'Ingresar y recuperar la contraseña',
    cat: 'Primeros pasos',
    aud: 'todos',
    goto: '/ingresar',
    intro: 'Cómo entrar al sistema y qué hacer si olvidaste la contraseña.',
    steps: [
      'Escribe tu correo y contraseña; si tienes segundo factor, te pedirá el código.',
      'Tras 5 intentos fallidos el ingreso se bloquea 15 minutos.',
      '«Olvidé mi contraseña» envía un enlace a tu correo que vale por poco tiempo.',
    ],
    fail: 'si no llega el correo, revisa la carpeta de spam o pide ayuda al administrador.',
  },

  // ——— Configuración (S1–S4) ———
  {
    slug: 'config-usuarios-roles',
    title: 'Usuarios, roles y permisos',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/usuarios',
    match: [/^\/configuracion\/(usuarios|roles)/],
    show: canUsers,
    intro: 'Quién está en la organización y qué puede hacer.',
    steps: [
      'Invita personas por correo; la invitación vale 72 horas y un solo uso.',
      'Roles de organización: Administrador, Área de revisión, Líder de proyectos, Usuario.',
      'En Roles y permisos puedes cambiar qué permisos tiene cada rol o crear roles propios.',
      'Suspender una cuenta cierra sus sesiones al instante.',
    ],
    fail: 'si alguien no recibió la invitación, reenvíala o revisa la configuración de correo.',
  },
  {
    slug: 'config-acceso',
    title: 'Seguridad de acceso',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/acceso',
    match: [/^\/configuracion\/acceso/],
    show: canSettings,
    intro: 'Reglas de contraseña, bloqueo por intentos y segundo factor para toda la organización.',
    steps: [
      'Largo mínimo de contraseña (12 o más) y vencimiento (0 = no vence).',
      'Intentos antes del bloqueo y minutos de bloqueo.',
      'A quién se exige el segundo factor: opcional, administradores o todos.',
    ],
    fail: 'cada cambio queda en la auditoría; si te equivocas, vuelve al valor anterior.',
  },
  {
    slug: 'config-correo',
    title: 'Correo de la organización',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/correo',
    match: [/^\/configuracion\/correo/],
    show: canSettings,
    intro: 'Por dónde salen los correos: el servidor de la plataforma o uno propio (SMTP).',
    steps: ['Elige «Plataforma» o «SMTP propio».', 'Con SMTP propio completa servidor, puerto, cifrado y usuario; la clave se guarda cifrada.', 'Pulsa «Enviar prueba» antes de guardar.'],
    fail: 'si la prueba falla, revisa el puerto (587 con TLS o 465 con SSL) y el usuario.',
  },
  {
    slug: 'config-auditoria',
    title: 'Auditoría de la organización',
    cat: 'Configuración',
    aud: 'administradores y Área de revisión',
    goto: '/configuracion/auditoria',
    match: [/^\/configuracion\/auditoria/],
    show: canAudit,
    intro: 'El registro de todo lo importante que se hizo: quién, qué, cuándo y desde dónde. No se puede borrar ni cambiar.',
    steps: ['Filtra por persona, acción o fecha.', 'Abre un registro para ver el valor anterior y el nuevo.', 'Exporta a CSV cuando lo pida una revisión.'],
    fail: 'si no ves la bitácora, necesitas el permiso «Ver la bitácora».',
  },
  {
    slug: 'config-integraciones',
    title: 'Integraciones externas',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/integraciones',
    match: [/^\/configuracion\/integraciones/],
    show: canSettings,
    intro: 'Servicios externos de la organización, como los runners propios de escaneo.',
    steps: ['Registra un runner de la organización y copia su token (se muestra una sola vez).', 'Instala el runner con Docker en un servidor propio.', 'Revisa que aparezca «En línea».'],
    fail: 'si el runner no se conecta, revisa que el servidor pueda llegar a la dirección del sistema.',
  },
  {
    slug: 'config-general',
    title: 'Configuración general y apariencia',
    cat: 'Configuración',
    aud: 'administradores',
    goto: '/configuracion/general',
    match: [/^\/configuracion/],
    show: canSettings,
    intro: 'Nombre del sistema, zona horaria, logo, colores, módulos y nombres del menú de tu organización.',
    steps: ['General: nombre visible y zona horaria.', 'Organización y apariencia: logo, colores y modo oscuro.', 'Al subir el logo, elige una de las combinaciones de colores sugeridas, pulsa «Usar estos colores» y luego «Guardar».', 'Tipos de incidencia y etiquetas de fábrica.'],
    fail: 'si un color no se lee bien, el sistema te avisa del contraste antes de guardar.',
  },

  // ——— Plataforma ———
  {
    slug: 'plataforma-runners',
    title: 'Runners de escaneo',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/runners',
    match: [/^\/plataforma\/runners/],
    show: isPlatform,
    intro: 'Los runners ejecutan los escaneos (Opengrep, Gitleaks, Trivy, Syft, ZAP) en contenedores aislados, sin acceso a la base.',
    steps: ['Registra el runner y guarda su token.', 'Arráncalo con docker compose en el servidor de escaneo.', 'Revisa su último contacto y los trabajos en cola.', 'En Integraciones activa o apaga EPSS, KEV y el modo sin internet.'],
    fail: 'si un runner deja de reportar, sus trabajos vuelven a la cola cuando vence su tiempo.',
  },
  {
    slug: 'negocio-y-planes',
    title: 'Negocio y planes',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/negocio',
    match: [/^\/plataforma\/negocio/],
    show: isPlatform,
    intro: 'Cómo va la venta del sistema: quién paga, quién está en prueba, quién tiene el pago atrasado y el estado de Mercado Pago y de la facturación electrónica (Mifact).',
    steps: [
      'En «Planes y límites» cambia precios (con IGV), límites y módulos de cada plan. Vacío = sin límite. Los precios son de prueba hasta que la empresa defina los reales.',
      '«Requieren atención» lista pagos atrasados, pruebas por vencer, cuentas en solo lectura y organizaciones cerca de su límite; «Alargar prueba» da días extra.',
      'Las transferencias informadas se confirman cuando el dinero llega: se activa el plan (y sale el comprobante si la facturación electrónica está activa). «No llegó» la descarta.',
      '«Devolver…» devuelve un pago por Mercado Pago y, con la facturación activa, emite la nota de crédito.',
      'La cuenta de Mercado Pago y la facturación electrónica (Mifact) se conectan en «Cobros y facturación», con tu segundo factor. La facturación viene apagada: hay que activarla antes de cobrar a clientes reales.',
      'El registro público queda cerrado hasta que asesoría legal apruebe los textos; al publicar una versión nueva de un texto, los registros nuevos aceptan esa.',
    ],
    fail: 'si un comprobante queda «por reenviar», Mifact no respondió: se reintenta solo y aquí puedes forzar el intento.',
  },
  {
    slug: 'cobros-y-facturacion',
    title: 'Cobros y facturación',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/cobros',
    match: [/^\/plataforma\/cobros/],
    show: isPlatform,
    intro: 'La cuenta de Mercado Pago donde llegan los pagos de los planes y la facturación electrónica con Mifact (apagada de fábrica).',
    steps: [
      'En Mercado Pago › Tus integraciones crea una aplicación «Sello de Software» y copia su Access Token (TEST- para probar, APP_USR- real), su clave pública y la clave secreta de los avisos.',
      'Pégalas aquí y pulsa Guardar: te pide el código del segundo factor y Mercado Pago confirma de quién es la cuenta. Las claves se guardan cifradas y nunca se vuelven a mostrar.',
      'En Mercado Pago, configura la dirección de avisos que aparece aquí con los eventos «Pagos» y «Planes y suscripciones».',
      'Escribe los datos para transferencia: el cliente los ve al elegir esa forma de pago.',
      'La facturación electrónica se activa al final: token de Mifact, datos del emisor y series. Al guardar, Mifact comprueba el token y el RUC.',
    ],
    fail: 'si «Probar conexión» falla, revisa que copiaste la clave completa y que la cuenta es de Perú; para Mifact, que el RUC sea el de la empresa que factura.',
  },
  {
    slug: 'correo-de-la-plataforma',
    title: 'Correo de la plataforma',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/correo',
    match: [/^\/plataforma\/correo/],
    show: isPlatform,
    intro: 'El servidor de correo general: lo usan los avisos del sistema y las organizaciones que no ponen el suyo. Sin configurarlo aquí se usa el del archivo del servidor.',
    steps: [
      'En Elastic Email crea un usuario SMTP y verifica el dominio del remitente con los registros SPF y DKIM que te indique.',
      'Pulsa «Llenar con Elastic Email», pega el usuario y la clave y escribe la dirección del remitente.',
      '«Probar y guardar» pide tu código del segundo factor y primero envía un correo de prueba a tu dirección: si no sale, no se guarda nada. La clave se guarda cifrada y no se vuelve a mostrar.',
      'Cada organización elige en Configuración › Correo si usa este correo (sale con su nombre), el suyo propio o solo registrar.',
    ],
    fail: 'si la prueba falla, revisa el servidor, el puerto (Elastic Email usa 2525), el usuario y la clave; si los correos llegan a spam, faltan los registros SPF y DKIM del dominio.',
  },
  {
    slug: 'plan-y-pagos',
    title: 'Plan, pagos y cuenta',
    cat: 'Configuración',
    aud: 'administrador',
    goto: '/plan-y-pagos',
    match: [/^\/plan-y-pagos/],
    show: canSettings,
    intro: 'Tu plan, cuánto usas de cada límite, cómo pagar, tus comprobantes SUNAT y la exportación o el cierre de la cuenta.',
    steps: [
      'La prueba dura 14 días sin tarjeta; te avisamos 3 días antes. Si vence sin pago, la cuenta queda en solo lectura: todo se ve, nada se crea.',
      'Elige el plan y cómo pagar: cobro automático cada mes o año, pago del periodo en Mercado Pago (tarjeta, Yape o saldo) o transferencia.',
      'Si al volver de Mercado Pago el plan no se activó, pulsa «Ya pagué, revisar».',
      'Al llegar al 80 % de un límite te avisamos; al 100 % solo se bloquea crear lo nuevo.',
      'Cuando la facturación electrónica está activa, cada pago trae su factura o boleta (PDF y XML) en «Pagos y comprobantes»; mientras no, dice «Se emitirá cuando se active la facturación electrónica».',
      '«Exportar todo» y «Cerrar la cuenta» piden el código del segundo factor. Una cuenta cerrada se borra a los 30 días y se puede reactivar antes.',
    ],
    fail: 'para factura guarda primero el RUC en los datos de facturación; sin RUC se emite boleta.',
  },
  {
    slug: 'plataforma',
    title: 'Organizaciones y usuarios de la plataforma',
    cat: 'Plataforma',
    aud: 'superadministrador',
    goto: '/plataforma/organizaciones',
    match: [/^\/plataforma/],
    show: isPlatform,
    intro: 'Administración de todas las organizaciones y cuentas del sistema.',
    steps: ['Crea una organización e invita a su primer administrador.', 'Suspende una organización si deja de usar el servicio; sus datos se conservan.', 'En Usuarios ves todas las cuentas y su segundo factor.'],
    fail: 'el superadministrador no entra a los datos de una organización: no existe «ingresar como».',
  },
]

const BY_SLUG = new Map(ARTICLES.map((a) => [a.slug, a]))

export function articleBySlug(slug: string | undefined): HelpArticle | undefined {
  return slug ? BY_SLUG.get(slug) : undefined
}

/** Artículo que corresponde a una dirección (o undefined: se abre el índice). */
export function helpFor(pathname: string): HelpArticle | undefined {
  return ARTICLES.find((a) => a.match?.some((re) => re.test(pathname)))
}

export function visibleArticles(me: Me | null | undefined): HelpArticle[] {
  return ARTICLES.filter((a) => !a.show || (me ? a.show(me) : false))
}

/** Busca sin distinguir mayúsculas ni tildes en título, introducción y pasos. */
export function searchArticles(list: HelpArticle[], query: string): HelpArticle[] {
  const norm = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
  const words = norm(query).split(/\s+/).filter(Boolean)
  if (words.length === 0) return list
  return list.filter((a) => {
    const text = norm([a.title, a.intro, a.cat, ...a.steps].join(' '))
    return words.every((w) => text.includes(w))
  })
}

/** «Ir a la pantalla»: cambia «:key» por el proyecto desde donde se abrió la ayuda. */
export function gotoFor(article: HelpArticle, from: string | null): string | undefined {
  if (!article.goto) return undefined
  if (!article.goto.includes(':key')) return article.goto
  const key = from?.match(/^\/proyectos\/([^/]+)/)?.[1]
  return key && key !== 'plantillas' ? article.goto.replace(':key', key) : '/proyectos'
}
