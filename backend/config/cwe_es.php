<?php

/*
 * Explicación en español de los tipos de debilidad (CWE) más comunes, para la ficha del hallazgo (S5-6).
 * Los títulos de los motores (Gitleaks, Trivy, ZAP) suelen venir en inglés: aquí está qué significa y cómo
 * corregirlo. CWE => [nombre, qué pasa, cómo corregirlo].
 * Si un hallazgo no tiene CWE, se usa la categoría (secreto, dependencias) o el título original.
 */

return [
    'cwe' => [
        'CWE-89' => ['Inyección SQL', 'El texto que escribe el usuario se une a la consulta a la base de datos; alguien puede leer o borrar datos que no le corresponden.', 'Usa consultas preparadas con parámetros (en Laravel, el constructor de consultas o Eloquent; nunca DB::raw con texto del usuario).'],
        'CWE-79' => ['Secuencia de comandos en sitios cruzados (XSS)', 'La página muestra texto del usuario sin escaparlo; alguien puede ejecutar código en el navegador de otra persona.', 'Escapa toda salida ({{ }} en Blade, texto normal en React) y no uses innerHTML ni {!! !!} con datos del usuario.'],
        'CWE-80' => ['XSS básico', 'Se refleja HTML del usuario en la página sin limpiarlo.', 'Escapa la salida y valida la entrada en el servidor.'],
        'CWE-352' => ['Falsificación de petición (CSRF)', 'Otra página puede enviar un formulario en nombre de una persona que tiene la sesión abierta.', 'Exige el token CSRF en todo formulario que cambia datos y usa cookies SameSite.'],
        'CWE-22' => ['Recorrido de rutas', 'Con «../» en un nombre de archivo se puede leer o escribir fuera de la carpeta prevista.', 'No uses nombres de archivo del usuario: genera el nombre en el servidor y valida contra una lista.'],
        'CWE-78' => ['Inyección de comandos del sistema', 'El texto del usuario llega a un comando del servidor.', 'No llames a la consola con datos del usuario; si es inevitable, pasa los argumentos como lista y escápalos.'],
        'CWE-94' => ['Inyección de código', 'El texto del usuario se ejecuta como código (eval o similar).', 'Elimina eval y equivalentes; usa estructuras de datos en lugar de código generado.'],
        'CWE-502' => ['Deserialización insegura', 'Se reconstruyen objetos a partir de datos que manda el usuario; puede ejecutar código.', 'Usa JSON en lugar de unserialize/pickle y valida el contenido.'],
        'CWE-611' => ['Entidades externas XML (XXE)', 'El lector de XML acepta referencias a archivos o direcciones externas.', 'Desactiva las entidades externas en el lector de XML.'],
        'CWE-918' => ['Falsificación de peticiones del servidor (SSRF)', 'El servidor visita direcciones que indica el usuario y puede llegar a la red interna.', 'Permite solo https a direcciones públicas, sin redirecciones, y bloquea IP internas.'],
        'CWE-639' => ['Acceso a registros ajenos (IDOR)', 'Cambiando un número en la dirección se ve o cambia un registro de otra persona.', 'Comprueba en el servidor que el registro pertenece a quien lo pide (políticas o filtros por dueño).'],
        'CWE-862' => ['Falta de autorización', 'Una acción no revisa si la persona tiene permiso.', 'Revisa el permiso en el servidor en cada acción, no solo ocultando botones.'],
        'CWE-287' => ['Autenticación débil', 'Se puede entrar sin probar bien la identidad.', 'Usa el sistema de autenticación del marco y el segundo factor para cuentas importantes.'],
        'CWE-307' => ['Sin límite de intentos', 'Se pueden probar contraseñas sin freno.', 'Limita los intentos por cuenta y por IP y bloquea un tiempo tras varios fallos.'],
        'CWE-798' => ['Clave escrita en el código', 'Una contraseña o clave de API está dentro del código; cualquiera con acceso al repositorio la ve.', 'Cambia esa clave ya (considérala robada), muévela a variables de entorno o a un gestor de secretos.'],
        'CWE-259' => ['Contraseña escrita en el código', 'Hay una contraseña fija en el código.', 'Cámbiala y léela desde la configuración del entorno.'],
        'CWE-327' => ['Cifrado roto o débil', 'Se usa un algoritmo de cifrado que ya no es seguro.', 'Usa los algoritmos actuales del marco (AES-256-GCM, Crypt de Laravel).'],
        'CWE-328' => ['Huella (hash) débil', 'Se usa MD5 o SHA-1 donde se necesita seguridad.', 'Para contraseñas usa bcrypt o argon2; para huellas, SHA-256.'],
        'CWE-916' => ['Contraseñas guardadas con poca protección', 'Las contraseñas se guardan con una huella rápida y se pueden adivinar.', 'Usa Hash::make (bcrypt o argon2).'],
        'CWE-200' => ['Exposición de información', 'La aplicación muestra datos internos que ayudan a un atacante.', 'Muestra mensajes genéricos y deja el detalle solo en el registro del servidor.'],
        'CWE-209' => ['Errores con detalles internos', 'Los mensajes de error muestran rutas, consultas o versiones.', 'Apaga APP_DEBUG en producción y usa páginas de error propias.'],
        'CWE-497' => ['Datos del sistema expuestos', 'Se ven versiones o rutas del servidor.', 'Quita cabeceras y páginas que revelan versiones.'],
        'CWE-614' => ['Cookie sin Secure', 'La cookie de sesión puede viajar sin cifrar.', 'Marca las cookies con Secure (SESSION_SECURE_COOKIE=true).'],
        'CWE-1004' => ['Cookie sin HttpOnly', 'Un script del navegador puede leer la cookie de sesión.', 'Marca las cookies de sesión con HttpOnly.'],
        'CWE-1275' => ['Cookie sin SameSite', 'La cookie viaja en peticiones desde otros sitios.', 'Usa SameSite=Lax o Strict.'],
        'CWE-693' => ['Falta una protección del navegador', 'Falta una cabecera de seguridad (CSP, X-Frame-Options, nosniff, HSTS).', 'Agrega las cabeceras de seguridad en el servidor web o en un middleware.'],
        'CWE-1021' => ['Se puede incrustar la página (clickjacking)', 'Otra página puede mostrar la tuya dentro de un marco y engañar al usuario.', 'Envía X-Frame-Options: DENY o frame-ancestors en la CSP.'],
        'CWE-319' => ['Datos sin cifrar en tránsito', 'La información viaja por http sin cifrar.', 'Usa https en todo el sitio y redirige http a https con HSTS.'],
        'CWE-942' => ['CORS demasiado abierto', 'Cualquier sitio puede leer respuestas de tu API.', 'Permite solo los orígenes que necesitas.'],
        'CWE-548' => ['Listado de carpetas', 'El servidor muestra el contenido de una carpeta.', 'Desactiva el listado de directorios en el servidor web.'],
        'CWE-434' => ['Subida de archivos sin control', 'Se puede subir un archivo peligroso o enorme.', 'Valida tipo por contenido y tamaño, y guarda fuera de la carpeta pública con nombre generado.'],
        'CWE-601' => ['Redirección abierta', 'La aplicación redirige a cualquier dirección que le pasen.', 'Redirige solo a rutas internas o a una lista permitida.'],
        'CWE-1104' => ['Componente sin mantenimiento', 'Se usa una librería abandonada o muy antigua.', 'Actualízala o reemplázala.'],
        'CWE-1395' => ['Dependencia con vulnerabilidad conocida', 'Una librería que usas tiene una falla publicada.', 'Actualiza a la versión corregida que indica el hallazgo.'],
    ],
    'category' => [
        'secreto' => ['Clave o secreto en el código', 'Se encontró algo que parece una clave, token o contraseña dentro del repositorio. Aunque se borre, sigue en el historial de git.', 'Cambia esa clave en el servicio que la emitió (considérala robada) y guárdala en variables de entorno o un gestor de secretos.'],
        'sca' => ['Dependencia con vulnerabilidad conocida', 'Una librería que usa el proyecto tiene una falla publicada (CVE).', 'Actualiza la librería a la versión corregida que indica el hallazgo y vuelve a escanear.'],
        'sast' => ['Problema en el código', 'El análisis del código encontró un patrón inseguro.', 'Revisa la línea indicada y aplica la recomendación del motor.'],
        'licencia' => ['Licencia', 'Un componente del proyecto usa una licencia que la política de la organización prohíbe (por ejemplo GPL o AGPL en un producto que se vende).', 'Reemplaza el componente por uno con licencia permitida, o pide una excepción (riesgo aceptado) con su justificación.'],
        'dast' => ['Problema en el sitio publicado', 'El escaneo del sitio web (ZAP) encontró una configuración o respuesta insegura.', 'Revisa la dirección indicada y corrige la configuración del servidor o la aplicación.'],
    ],
];
