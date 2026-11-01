import type { ButtonHTMLAttributes, ReactNode } from 'react'

/** Componentes base con el aspecto del prototipo (clases de styles/components.css). */

export function Card({ title, children, isNew }: { title?: string; children: ReactNode; isNew?: boolean }) {
  return (
    <section className="card card-sec">
      {title && (
        <h2>
          {title} {isNew && <NewBadge />}
        </h2>
      )}
      {children}
    </section>
  )
}

export function NewBadge() {
  return <span className="tf-new">NUEVO</span>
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
    <div className="card kpi" style={color ? { borderLeftColor: color } : undefined}>
      <b>{value}</b>
      <span>{label}</span>
    </div>
  )
}

export function KpiGrid({ children }: { children: ReactNode }) {
  return <div className="grid-kpi">{children}</div>
}

export type Column<T> = { key: string; title: string; render: (row: T) => ReactNode }

export function Table<T>({ columns, rows, rowKey, empty = 'No hay registros.' }: { columns: Column<T>[]; rows: T[]; rowKey: (row: T) => string | number; empty?: string }) {
  return (
    <div className="t-wrap">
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
                {empty}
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

export function Tabs({ items, current, onChange }: { items: { key: string; label: string; isNew?: boolean }[]; current: string; onChange: (key: string) => void }) {
  return (
    <div className="tabs" role="tablist">
      {items.map((t) => (
        <button key={t.key} type="button" role="tab" aria-selected={t.key === current} className={`tb${t.key === current ? ' on' : ''}`} onClick={() => onChange(t.key)}>
          {t.label} {t.isNew && <NewBadge />}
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
