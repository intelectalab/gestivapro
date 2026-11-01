import { useId, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes } from 'react'

/** Campo de texto con etiqueta y mensaje de error enlazado (accesible). */
export function TextField({ label, error, hint, ...props }: InputHTMLAttributes<HTMLInputElement> & { label: ReactNode; error?: string; hint?: string }) {
  const id = useId()
  return (
    <label className="fl" htmlFor={id}>
      {label}
      <input id={id} className="in" aria-invalid={error ? true : undefined} aria-describedby={error ? `${id}-e` : hint ? `${id}-h` : undefined} {...props} />
      {hint && !error && (
        <small id={`${id}-h`} className="muted" style={{ fontWeight: 400 }}>
          {hint}
        </small>
      )}
      {error && (
        <span id={`${id}-e`} className="field-error">
          {error}
        </span>
      )}
    </label>
  )
}

export function SelectField({ label, error, children, ...props }: SelectHTMLAttributes<HTMLSelectElement> & { label: ReactNode; error?: string; children: ReactNode }) {
  const id = useId()
  return (
    <label className="fl" htmlFor={id}>
      {label}
      <select id={id} className="in" aria-invalid={error ? true : undefined} {...props}>
        {children}
      </select>
      {error && <span className="field-error">{error}</span>}
    </label>
  )
}
