import { Chip } from '../../components/ui'
import { priority, type Field, type IssueType, type Priority } from '../../lib/projects'
import { initials } from '../../lib/session'

export function PriorityChip({ value }: { value: Priority }) {
  const p = priority(value)
  return <Chip tone={p.tone}>{p.label}</Chip>
}

export function Avatar({ name, size = 26 }: { name: string; size?: number }) {
  return (
    <span className="av" title={name} style={{ width: size, height: size, fontSize: size < 28 ? 11 : 12 }}>
      {initials(name)}
    </span>
  )
}

export function TypeDot({ type }: { type: IssueType | null }) {
  if (!type) return null
  return <span title={type.name} aria-label={type.name} style={{ display: 'inline-block', width: 10, height: 10, borderRadius: 3, background: type.color, flex: 'none' }} />
}

type KitFields = { kit_code?: string | null; kit_status?: string | null; kit_needs_review?: boolean }

/** S46 (KIT-01, KIT-02): código de la historia del kit; tachada si el kit la retiró; aviso si hay que volver a verificarla. */
export function KitTag({ issue }: { issue: KitFields }) {
  if (!issue.kit_code) return null
  return (
    <span style={{ display: 'inline-flex', gap: 4, alignItems: 'center', flex: 'none' }}>
      <Chip tone="gris">{issue.kit_code}</Chip>
      {issue.kit_status === 'retirada' && <Chip tone="gris">Retirada del kit</Chip>}
      {issue.kit_needs_review && <Chip tone="alta">Por volver a verificar</Chip>}
    </span>
  )
}

/** Un campo personalizado como control de formulario. */
export function CustomFieldInput({ field, value, onChange, error, disabled }: { field: Field; value: unknown; onChange: (v: string | number | boolean | null) => void; error?: string; disabled?: boolean }) {
  const label = `${field.name}${field.required ? ' *' : ''}`
  const common = { className: 'in', disabled, 'aria-label': field.name } as const
  let control
  switch (field.type) {
    case 'list':
      control = (
        <select {...common} value={(value as string) ?? ''} onChange={(e) => onChange(e.target.value || null)}>
          <option value="">—</option>
          {(field.options ?? []).map((o) => <option key={o} value={o}>{o}</option>)}
        </select>
      )
      break
    case 'checkbox':
      return (
        <label className="check">
          <input type="checkbox" disabled={disabled} checked={!!value} onChange={(e) => onChange(e.target.checked)} /> {label}
        </label>
      )
    case 'number':
      control = <input {...common} type="number" value={(value as number | undefined) ?? ''} onChange={(e) => onChange(e.target.value === '' ? null : Number(e.target.value))} />
      break
    case 'date':
      control = <input {...common} type="date" value={(value as string) ?? ''} onChange={(e) => onChange(e.target.value || null)} />
      break
    default:
      control = <input {...common} maxLength={500} value={(value as string) ?? ''} onChange={(e) => onChange(e.target.value)} />
  }
  return (
    <label className="fl">
      {label}
      {control}
      {error && <span className="field-error">{error}</span>}
    </label>
  )
}
