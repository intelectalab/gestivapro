import ReactMarkdown from 'react-markdown'
import remarkGfm from 'remark-gfm'

/** Menciones guardadas como `@[Nombre](user:12)` (S7b): se muestran como chip, nunca como enlace. */
const MENTION = /@\[([^\]\n]{1,80})\]\(user:(\d+)\)/g
const MENTION_HREF = '#mencion-'

/**
 * Texto con formato sencillo (negrita, listas, enlaces, código). No se interpreta HTML: si alguien
 * escribe etiquetas o scripts, se muestran como texto. Los enlaces abren en otra pestaña.
 * Con `images={false}` no se dibujan imágenes (por ejemplo, en lo que responde una IA: una imagen
 * pediría un archivo a un servidor ajeno apenas se muestra).
 */
export function Markdown({ text, images = true }: { text: string | null; images?: boolean }) {
  if (!text) return <p className="muted" style={{ margin: 0 }}>Sin descripción.</p>
  const source = text.replace(MENTION, (_m, name: string, id: string) => `[@${name.replace(/[[\]]/g, '')}](${MENTION_HREF}${id})`)
  return (
    <div className="md">
      <ReactMarkdown
        remarkPlugins={[remarkGfm]}
        skipHtml
        components={{
          a: ({ href, children }) =>
            href?.startsWith(MENTION_HREF) ? (
              <span className="mention">{children}</span>
            ) : (
              <a href={href} target="_blank" rel="noopener noreferrer nofollow">{children}</a>
            ),
          ...(images ? {} : { img: () => null }),
        }}
      >
        {source}
      </ReactMarkdown>
    </div>
  )
}
