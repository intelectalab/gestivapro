import { useMemo, useState } from 'react'
import { Link, Navigate, useParams, useSearchParams } from 'react-router'
import { AppShell } from '../layout/AppShell'
import { useSession } from '../lib/session'
import { Button } from '../components/ui'
import { CATEGORIES, gotoFor, searchArticles, visibleArticles } from './articles'
import { openHelp } from './openHelp'
import './help.css'

/** Centro de ayuda: índice por categoría con buscador y el artículo elegido. */
export function HelpPage() {
  const { slug } = useParams()
  const [params] = useSearchParams()
  const from = params.get('desde')
  const { me } = useSession()
  const [query, setQuery] = useState('')

  const visible = useMemo(() => visibleArticles(me), [me])
  const found = useMemo(() => searchArticles(visible, query), [visible, query])
  const article = slug ? visible.find((a) => a.slug === slug) : visible[0]

  // Un artículo que no existe (o que no es para este rol) vuelve al índice.
  if (slug && !article) return <Navigate to="/ayuda" replace />

  const suffix = from ? `?desde=${encodeURIComponent(from)}` : ''
  const goto = article ? gotoFor(article, from) : undefined

  return (
    <AppShell
      crumb="Proyectos › Ayuda"
      title="Centro de ayuda"
      search={
        <label className="tf-search help-search">
          Buscar
          <input type="search" aria-label="Buscar en la ayuda" placeholder="¿Qué necesitas hacer?" value={query} onChange={(e) => setQuery(e.target.value)} />
        </label>
      }
    >
      <div className={`help-wrap${slug ? ' has-art' : ''}`}>
        <nav className="card help-nav" aria-label="Artículos">
          {found.length === 0 && <p className="muted" style={{ padding: '12px' }}>No encontramos artículos con «{query}».</p>}
          {CATEGORIES.map((cat) => {
            const items = found.filter((a) => a.cat === cat)
            if (items.length === 0) return null
            return (
              <div key={cat}>
                <div className="help-cat">{cat}</div>
                {items.map((a) => (
                  <Link key={a.slug} to={`/ayuda/${a.slug}${suffix}`} className={`help-item${a.slug === article?.slug ? ' on' : ''}`} aria-current={a.slug === article?.slug ? 'page' : undefined}>
                    {a.title}
                  </Link>
                ))}
              </div>
            )
          })}
        </nav>

        {article && (
          <article className="card help-art">
            <div className="muted" style={{ fontSize: 12.5 }}>
              {article.cat} · para {article.aud}
            </div>
            <h2>{article.title}</h2>
            <p className="intro">{article.intro}</p>
            <ol className="help-steps">
              {article.steps.map((s, i) => (
                <li key={i}>{s}</li>
              ))}
            </ol>
            {article.code && (
              <>
                <b style={{ fontSize: 14 }}>Ejemplo</b>
                <pre className="help-code">{article.code}</pre>
              </>
            )}
            {article.evidence && (
              <p style={{ margin: 0, fontSize: 14, lineHeight: 1.6 }}>
                <b>Evidencia que se sube:</b> {article.evidence}
              </p>
            )}
            <div className="help-fail">
              <b>Si algo falla:</b> {article.fail}
            </div>
            {goto && (
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }}>
                <Link className="btn" to={goto}>
                  Ir a la pantalla
                </Link>
              </div>
            )}
            <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>
              Este artículo se abre también con el botón «?» de su pantalla.
            </p>
            <div className="help-otra"><Button small onClick={() => openHelp()}>¿Tienes otra duda?</Button></div>
          </article>
        )}
      </div>
    </AppShell>
  )
}
