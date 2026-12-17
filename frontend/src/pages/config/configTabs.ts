/** Pestañas de Configuración, en el orden del prototipo. Las que aún no existen dicen en qué sprint llegan. */
export const CONFIG_TABS: { slug: string; label: string; perm?: string; sprint?: string }[] = [
  { slug: 'general', label: 'General', perm: 'settings_manage' },
  { slug: 'organizacion', label: 'Organización y apariencia', perm: 'settings_manage' },
  { slug: 'usuarios', label: 'Usuarios', perm: 'users_manage' },
  { slug: 'roles', label: 'Roles y permisos', perm: 'users_manage' },
  { slug: 'tipos', label: 'Tipos de incidencia', perm: 'settings_manage' },
  { slug: 'correo', label: 'Correo (SMTP)', perm: 'settings_manage' },
  { slug: 'plantillas-correo', label: 'Plantillas de correo', perm: 'settings_manage' },
  { slug: 'recordatorios', label: 'Recordatorios', perm: 'settings_manage' },
  { slug: 'acceso', label: 'Seguridad de acceso', perm: 'settings_manage' },
  { slug: 'copias', label: 'Copias de seguridad', sprint: 'S5' },
  { slug: 'auditoria', label: 'Auditoría', perm: 'audit_log_view' },
  { slug: 'seguridad', label: 'Seguridad y entrega', perm: 'settings_manage' },
  { slug: 'estandar', label: 'Estándar mínimo', sprint: 'S5' },
  { slug: 'licencias', label: 'Licencias', sprint: 'S10' },
  { slug: 'integraciones', label: 'Integraciones externas', perm: 'settings_manage' },
  { slug: 'asistente-ia', label: 'Inteligencia artificial', perm: 'settings_manage' },
  { slug: 'normas', label: 'Normas', sprint: 'S11' },
]

/**
 * S33b (UX-03): ajustes que encuentra el buscador de Configuración, con la sección donde están. Cada búsqueda revisa el
 * nombre del ajuste y el de su sección; solo muestra las secciones que la persona puede abrir.
 */
export const SETTING_INDEX: { slug: string; label: string }[] = [
  { slug: 'general', label: 'Nombre de la organización' }, { slug: 'general', label: 'Zona horaria' }, { slug: 'general', label: 'Idioma y formato de fecha' },
  { slug: 'organizacion', label: 'Logo y colores' }, { slug: 'organizacion', label: 'Nombre visible' }, { slug: 'organizacion', label: 'Tema claro u oscuro' },
  { slug: 'usuarios', label: 'Invitar personas' }, { slug: 'usuarios', label: 'Reenviar o cancelar una invitación' }, { slug: 'usuarios', label: 'Desactivar o reactivar a una persona' }, { slug: 'usuarios', label: 'Cambiar el rol de una persona' },
  { slug: 'roles', label: 'Permisos de cada rol' }, { slug: 'roles', label: 'Comparar dos roles' }, { slug: 'roles', label: 'Crear un rol' },
  { slug: 'tipos', label: 'Tipos de incidencia y sus campos' }, { slug: 'correo', label: 'Servidor de correo (SMTP)' }, { slug: 'correo', label: 'Remitente de los correos' },
  { slug: 'plantillas-correo', label: 'Texto de los correos' }, { slug: 'recordatorios', label: 'Recordatorios de vencimiento' }, { slug: 'recordatorios', label: 'Resumen diario de avisos' },
  { slug: 'acceso', label: 'Segundo factor obligatorio' }, { slug: 'acceso', label: 'Largo mínimo de la contraseña' }, { slug: 'acceso', label: 'Tiempo de la sesión' }, { slug: 'acceso', label: 'Bloqueo por intentos fallidos' },
  { slug: 'copias', label: 'Copias de seguridad y restauración' }, { slug: 'copias', label: 'Rotación de la llave de firmas' },
  { slug: 'auditoria', label: 'Bitácora de acciones' }, { slug: 'auditoria', label: 'Verificar la cadena de la bitácora' }, { slug: 'auditoria', label: 'Exportar la bitácora' },
  { slug: 'seguridad', label: 'Plazos de corrección por prioridad (SLA)' }, { slug: 'seguridad', label: 'Desde qué prioridad se bloquea Producción' }, { slug: 'seguridad', label: 'Modelo de amenazas obligatorio' }, { slug: 'seguridad', label: 'Tiempo máximo de un escaneo' },
  { slug: 'integraciones', label: 'GitHub, webhooks y API' }, { slug: 'asistente-ia', label: 'Proveedor de inteligencia artificial' }, { slug: 'asistente-ia', label: 'Presupuesto mensual de IA' }, { slug: 'asistente-ia', label: 'Supervisor IA de entregas' }, { slug: 'asistente-ia', label: 'Otras IA' }, { slug: 'asistente-ia', label: 'Modelos y precios de IA' }, { slug: 'asistente-ia', label: 'Consumo de IA por proyecto' },
]
