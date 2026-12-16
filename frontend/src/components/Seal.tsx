import { useId } from 'react'

export type SealTone = 'rojo' | 'ambar' | 'verde' | 'neutro'

const RING: Record<SealTone, string> = {
  rojo: 'ESTÁNDAR MÍNIMO · NO APTO PARA PRODUCCIÓN · ',
  ambar: 'ESTÁNDAR MÍNIMO · FALTA EVIDENCIA · ',
  verde: 'ESTÁNDAR MÍNIMO · APTO PARA PRODUCCIÓN · ',
  neutro: 'ESTÁNDAR MÍNIMO · SIN EVALUAR · ',
}

/**
 * Rediseño «sello» (16/12/2026): el resultado del Estándar mínimo como un sello de certificación, con el texto
 * alrededor y la cifra al centro. El color sale del semáforo y no cambia con la marca de la organización.
 * `ring` reemplaza el texto del anillo (por ejemplo, el dictamen de una auditoría).
 */
export function Seal({ tone, value, caption, ring, size = 140, label }: { tone: SealTone; value: string; caption: string; ring?: string; size?: number; label: string }) {
  const id = useId()
  // El anillo se reparte en toda la vuelta: un texto corto se repite para que no quede con letras muy separadas.
  let text = ring ?? RING[tone]
  while (text.length < 40) text += text
  return (
    <div className={`seal seal-${tone}`} style={{ width: size, height: size, ['--seal-size' as string]: `${size}px` }} role="img" aria-label={label}>
      <svg viewBox="0 0 150 150" aria-hidden="true">
        <defs>
          <path id={id} d="M75,75 m-58,0 a58,58 0 1,1 116,0 a58,58 0 1,1 -116,0" />
        </defs>
        <circle className="seal-outer" cx="75" cy="75" r="72" />
        <circle className="seal-inner" cx="75" cy="75" r="46" />
        <text className="seal-ring" textLength="364" lengthAdjust="spacing">
          <textPath href={`#${id}`}>{text}</textPath>
        </text>
      </svg>
      <div className="seal-center">
        <b>{value}</b>
        <span>{caption}</span>
      </div>
    </div>
  )
}
