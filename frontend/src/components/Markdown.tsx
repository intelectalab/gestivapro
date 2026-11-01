import ReactMarkdown from 'react-markdown'
import remarkGfm from 'remark-gfm'

/**
 * Texto con formato sencillo (negrita, listas, enlaces, código). No se interpreta HTML: si alguien
 * escribe etiquetas o scripts, se muestran como texto. Los enlaces abren en otra pestaña.
 */
export function Markdown({ text }: { text: string | null }) {
  if (!text) return <p className="muted" style={{ margin: 0 }}>Sin descripción.</p>
  return (
    <div className="md">
      <ReactMarkdown
        remarkPlugins={[remarkGfm]}
        skipHtml
        components={{ a: ({ href, children }) => <a href={href} target="_blank" rel="noopener noreferrer nofollow">{children}</a> }}
      >
        {text}
      </ReactMarkdown>
    </div>
  )
}
