export type SearchResult = { type: string; title: string; subtitle: string; link: string }

export const TYPE_LABEL: Record<string, string> = {
  proyecto: 'Proyecto',
  incidencia: 'Incidencia',
  hallazgo: 'Hallazgo',
  documento: 'Documento',
  archivo: 'Archivo',
  persona: 'Persona',
  comentario: 'Comentario',
}
