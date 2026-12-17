import { Link, useLocation } from 'react-router'
import { helpFor } from './articles'

/**
 * Botón «?»: abre en el Centro de ayuda el artículo de la pantalla actual (o el que se indique).
 * Lleva la dirección de origen para que «Ir a la pantalla» vuelva al mismo proyecto.
 */
export function HelpButton({ slug }: { slug?: string }) {
  const { pathname, search } = useLocation()
  // S51 (HLP-09): el avance del kit es una pestaña (?tab=kit) de Análisis con IA y tiene su propio artículo.
  const kitTab = /^\/proyectos\/[^/]+\/verificacion-ia/.test(pathname) && new URLSearchParams(search).get('tab') === 'kit'
  const target = slug ?? (kitTab ? 'avance-del-kit' : helpFor(pathname)?.slug)
  const to = `/ayuda${target ? `/${target}` : ''}?desde=${encodeURIComponent(pathname)}`

  return (
    <Link className="btn tf-iconbtn" to={to} aria-label="Ayuda de esta pantalla" title="Ayuda de esta pantalla">
      ?
    </Link>
  )
}
