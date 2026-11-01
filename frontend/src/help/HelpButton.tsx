import { Link, useLocation } from 'react-router'
import { helpFor } from './articles'

/**
 * Botón «?»: abre en el Centro de ayuda el artículo de la pantalla actual (o el que se indique).
 * Lleva la dirección de origen para que «Ir a la pantalla» vuelva al mismo proyecto.
 */
export function HelpButton({ slug }: { slug?: string }) {
  const { pathname } = useLocation()
  const target = slug ?? helpFor(pathname)?.slug
  const to = `/ayuda${target ? `/${target}` : ''}?desde=${encodeURIComponent(pathname)}`

  return (
    <Link className="btn tf-iconbtn" to={to} aria-label="Ayuda de esta pantalla" title="Ayuda de esta pantalla">
      ?
    </Link>
  )
}
