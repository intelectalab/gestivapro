import { useId } from 'react'

/**
 * Logo de fábrica (el matraz de IntelectaLab, igual que en cursos.intelectalab.com): se muestra en el
 * ingreso y en el menú cuando la organización no subió el suyo. Es el mismo dibujo que public/intelectalab.svg.
 */
export function DefaultLogo({ size = 34 }: { size?: number }) {
  const gradient = useId()
  return (
    <svg className="default-logo" width={size} height={size} viewBox="0 0 64 64" aria-hidden="true">
      <defs>
        <linearGradient id={gradient} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#0f5aa6" />
          <stop offset="1" stopColor="#0ea5e9" />
        </linearGradient>
      </defs>
      <rect width="64" height="64" rx="15" fill={`url(#${gradient})`} />
      <g transform="translate(8 8)" fill="none" stroke="#fff" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round">
        <path d="M19 6h10M21 6v10l-11 18a4 4 0 003.4 6h21.2a4 4 0 003.4-6L27 16V6" />
        <path d="M14 28c3 1 7-1 10 0s7 1 10 0" fill="#bae6fd" fillOpacity="0.6" stroke="none" />
        <circle cx="24" cy="22" r="1.5" fill="#fff" />
      </g>
    </svg>
  )
}
