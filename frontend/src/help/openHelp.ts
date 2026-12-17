/** S48 (AYU-01): abre el panel «Consultas» desde cualquier pantalla (por ejemplo, «¿Tienes otra duda?» de un artículo). */
export const OPEN_HELP = 'tf:consultas'

export function openHelp(question = ''): void {
  window.dispatchEvent(new CustomEvent(OPEN_HELP, { detail: { question } }))
}
