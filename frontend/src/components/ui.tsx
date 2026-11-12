import type { ButtonHTMLAttributes, ReactNode } from 'react'

/** Componentes base con el aspecto del prototipo (clases de styles/components.css). */

export function Card({ title, children }: { title?: string; children: ReactNode }) {
  return (
    <section className="card card-sec">
      {title && (
        <h2>{title}</h2>
      )}
      {children}
    </section>
  )
}

export type ChipTone = 'crit' | 'alta' | 'media' | 'baja' | 'ok' | 'gris' | 'lila'

export function Chip({ tone = 'gris', children }: { tone?: ChipTone; children: ReactNode }) {
  return <span className={`chip c-${tone}`}>{children}</span>
}

type ButtonVariant = 'default' | 'primary' | 'accent'

export function Button({
  variant = 'default',
  small,
  className = '',
  type = 'button',
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: ButtonVariant; small?: boolean }) {
  const v = variant === 'primary' ? ' p' : variant === 'accent' ? ' g' : ''
  return <button type={type} className={`btn${v}${small ? ' s' : ''} ${className}`.trim()} {...props} />
}

export function Kpi({ value, label, color }: { value: ReactNode; label: string; color?: string }) {
  return (
    <div className="card kpi" style={color ? { borderLeftColor: color, background: `color-mix(in srgb, ${color} 7%, var(--surface))` } : undefined}>
      <b>{value}</b>
      <span>{label}</span>
    </div>
  )
}

export function KpiGrid({ children }: { children: ReactNode }) {
  return <div className="grid-kpi">{children}</div>
}

export type Column<T> = { key: string; title: string; render: (row: T) => ReactNode }

/** S27 (UX-01): estado de la carga de una tabla (lo que devuelve useApi: loading, error y reload). */
export type TableState = { loading?: boolean; error?: string | null; reload?: () => unknown }

export function Table<T>({ columns, rows, rowKey, empty = 'No hay registros.', state }: { columns: Column<T>[]; rows: T[]; rowKey: (row: T) => string | number; empty?: ReactNode; state?: TableState }) {
  const failed = !!state?.error
  const loading = !failed && !!state?.loading && rows.length === 0
  return (
    <div className="t-wrap">
      {failed && (
        <div className="tf-state tf-state-error" role="alert">
          <span>{state?.error}</span>
          {state?.reload && <Button small onClick={() => void state.reload?.()}>Reintentar</Button>}
        </div>
      )}
      <table className="t">
        <thead>
          <tr>
            {columns.map((c) => (
              <th key={c.key} scope="col">
                {c.title}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.length === 0 ? (
            <tr>
              <td colSpan={columns.length} className="muted">
                {loading ? <span className="tf-state" role="status" style={{ padding: 0, background: 'none' }}><span className="tf-spinner" aria-hidden="true" /> Cargando…</span> : failed ? 'No se pudo cargar.' : empty}
              </td>
            </tr>
          ) : (
            rows.map((r) => (
              <tr key={rowKey(r)}>
                {columns.map((c) => (
                  <td key={c.key}>{c.render(r)}</td>
                ))}
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  )
}

export function Tabs({ items, current, onChange }: { items: { key: string; label: string }[]; current: string; onChange: (key: string) => void }) {
  return (
    <div className="tabs" role="tablist">
      {items.map((t) => (
        <button key={t.key} type="button" role="tab" aria-selected={t.key === current} className={`tb${t.key === current ? ' on' : ''}`} onClick={() => onChange(t.key)}>
          {t.label}
        </button>
      ))}
    </div>
  )
}

export function Field({ label, children }: { label: string; children: ReactNode }) {
  return (
    <label className="fl">
      {label}
      {children}
    </label>
  )
}

export function ProgressBar({ value }: { value: number }) {
  const pct = Math.max(0, Math.min(100, value))
  return (
    <div className="bar" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}>
      <i style={{ width: `${pct}%` }} />
    </div>
  )
}

export function EmptyState({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="card empty">
      <h2>{title}</h2>
      {children}
    </div>
  )
}
