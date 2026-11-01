# S2 · Proyectos e incidencias · 01/11/2026

## Qué hay ahora

**Proyectos**
- **Lista de proyectos:** muestra los que la persona puede ver, con avance, estado y líder. El semáforo de entrega llega en S5.
- **«+ Nuevo proyecto»**, como en el prototipo:
  - nombre y clave (2 a 10 letras, fija);
  - plantilla: Scrum, Kanban, Cascada o una propia;
  - ciclo de vida, visibilidad, cliente y «Aplicar el Estándar mínimo».
- **Plantillas propias:** se guarda un proyecto (con o sin sus incidencias) y se usa para crear otros iguales.
- **Visibilidad:**
  - **Privado:** solo los integrantes.
  - **Organización:** todos lo ven y solo los integrantes lo cambian.
  - Nada se ve fuera de la organización. El Administrador y el Área de revisión ven todos los proyectos.
- **Archivar** deja el proyecto en solo lectura; **«Enviar a la papelera»** lo retira sin borrarlo.
- **Rol nuevo de organización, «Líder de proyectos»:** crea proyectos y queda como líder de los que crea.

**Dentro de cada proyecto** (menú del proyecto como en el prototipo; lo que llega después dice en qué sprint)
- **Resumen:** avance, en curso, abiertas, atrasadas y sprint activo.
- **Backlog y sprints:**
  - se ordena arrastrando y se mueve entre backlog y sprints;
  - solo puede haber un sprint activo;
  - al cerrar uno, lo no terminado pasa al backlog o al sprint siguiente.
- **Tablero:**
  - se arrastran tarjetas entre columnas con mouse, dedo o teclado;
  - si una regla lo impide, se explica el motivo y la tarjeta vuelve a su lugar;
  - se actualiza solo cada 30 segundos y al volver a la pestaña.
- **Lista** con la casilla «Hecha».
- **Tabla:** edición en la misma fila, elección de columnas y exportación para Excel, protegida contra fórmulas maliciosas.
- **Ficha de la incidencia:**
  - descripción con formato sencillo y criterios de aceptación;
  - pestañas de comentarios, subtareas y actividad;
  - panel de detalles editable y campos personalizados;
  - clonar y enviar a la papelera.
- **Equipo:**
  - roles de proyecto;
  - invitar por correo: si la persona no está en la organización, le llega la invitación de S1 y al aceptarla queda en el proyecto.
- **Actividad:** todo lo que pasó en el proyecto.
- **Configuración del proyecto:**
  - **General:** metodología, sprint, visibilidad, estado, líder y exigir criterios.
  - **Flujo de trabajo:** estados, límite por columna, quién puede mover y transiciones con «Requiere aprobación» o «Criterios cumplidos».
  - **Etiquetas y componentes.**
  - **Campos:** texto, número, fecha, lista y casilla, por tipo y obligatorios.

**Organización**
- **Mi trabajo:** mis incidencias abiertas de todos mis proyectos, por vencimiento.
- **Configuración · Tipos de incidencia:** nombre, color y activo.

**Datos de demostración:** `tfa:demo` crea los 6 proyectos del prototipo con las incidencias de Portal de Pagos PCL (PCL-80 a PCL-94), y a Luis (desarrollador) y Rocío (QA).

## Cómo lo probé

- **Backend: 70 pruebas (19 nuevas de S2), todas pasan.**
  - **Separación:**
    - otra organización con un proyecto de la misma clave «PCL» no ve las incidencias ajenas;
    - la base bloquea leerlas con SQL directo;
    - un proyecto privado no aparece ni responde a quien no es parte;
    - uno visible para la organización se ve pero no se cambia.
  - **Permisos:**
    - un Usuario no crea proyectos;
    - un Cliente comenta pero no crea ni edita;
    - nadie edita el comentario de otro;
    - no se puede asignar a alguien de fuera del proyecto ni usar etiquetas de otro proyecto;
    - el Área de revisión ve los proyectos privados pero no edita.
  - **Reglas del flujo:**
    - un desarrollador no pasa a «Hecho»;
    - QA sí, pero solo con los criterios marcados;
    - «requiere aprobación» exige el permiso Aprobar;
    - se respeta el límite de la columna.
  - **Lo demás:**
    - números correlativos que no se reusan;
    - proyecto archivado en solo lectura;
    - un solo sprint activo y cierre que devuelve lo pendiente;
    - plantilla que crea un proyecto igual con sus incidencias;
    - invitación desde el proyecto;
    - Mi trabajo;
    - avance en la lista.
- **Frontend: 13 pruebas.**
  - el texto con formato no ejecuta HTML, scripts ni enlaces `javascript:`;
  - la exportación neutraliza fórmulas (`=`, `@`…).
- **Navegador: 21 pruebas, todas pasan.**
  - **Flujo nuevo, de principio a fin:**
    1. la líder crea un proyecto Kanban;
    2. crea una incidencia con un criterio;
    3. comenta con HTML (se muestra como texto);
    4. arrastra la tarjeta a «En progreso»;
    5. intenta pasarla a «Hecho» y la regla lo impide con su mensaje;
    6. la actividad lo registra.
  - **Control de acceso:** el desarrollador no ve un proyecto ajeno ni la configuración.
- **Comparación con el prototipo:** capturas lado a lado de Proyectos, Tablero, Backlog, Ficha de la incidencia, Flujo y celular.

**Errores reales encontrados y corregidos:**
- la lista de proyectos fallaba cuando había incidencias (las pruebas solo la revisaban vacía);
- QA no podía pasar a «Hecho» la incidencia de otro (ahora quien aprueba mueve el estado y marca criterios sin editar el contenido);
- crear un sprint sin nombre fallaba;
- al llenar rápido el formulario de proyecto, la clave sugerida podía pisar la escrita;
- la cabecera en el celular aplastaba la miga;
- la lista ordenaba «CRM» antes que «Citas»;
- el servidor local atendía un pedido a la vez y se trababa con el tablero (ahora 4 en paralelo).

**No se probó:**
- dos personas moviendo la misma tarjeta a la vez (gana la última y queda en la actividad);
- proyectos con miles de incidencias (la lista trae hasta 1 000);
- arrastrar en un celular real (solo con el simulador);
- lectores de pantalla.

## Qué quedó corto

Está en [../pendientes.md](../pendientes.md):
- ordenar tarjetas dentro de una misma columna del tablero (hoy solo se ordena en el backlog);
- los roles propios de proyecto no aparecen en «quién puede mover» del flujo;
- la papelera para restaurar llega en S7b;
- las menciones con @ llegan con las notificaciones (S7b).

## Lo que decidí yo (se puede cambiar)

1. **Quien tiene «Aprobar» (QA, Área de revisión) puede mover el estado y marcar criterios** de cualquier incidencia, sin poder editar título, descripción ni otros datos. Es lo que necesita QA para verificar.
2. **La clave sugerida** sale de las iniciales del nombre («Portal de Pagos» → «PDP»); se puede cambiar antes de crear.
3. **La exportación de la Tabla es CSV para Excel** (separado por punto y coma). El Excel con formato y el PDF llegan con Reportes (S8).
4. **Las tarjetas del tablero muestran puntos, responsable y etiquetas**, además de lo que muestra el prototipo.
5. **En la ficha de la incidencia los detalles son editables** para quien puede editar. El prototipo los muestra como texto fijo.
6. **Los números de las incidencias de demostración siguen al prototipo** (PCL-80, PCL-87…).
7. **Agregué dos librerías:** `@dnd-kit` (arrastrar con mouse, dedo y teclado) y `react-markdown` (texto con formato, sin HTML).
8. **Activé 4 procesos en paralelo para el servidor local** (`PHP_CLI_SERVER_WORKERS=4`).

## Siguiente paso

S3 · Código y ciclo de vida (GitHub, CI, despliegues). Antes de construir se traen sus decisiones.
