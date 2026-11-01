import { applyAppearance, darken, DEFAULT_APPEARANCE } from './appearance'

describe('apariencia por organización', () => {
  it('oscurece el color principal para el degradado del menú', () => {
    expect(darken('#0A3A73', 0)).toBe('#0a3a73')
    expect(darken('#ffffff', 0.5)).toBe('#808080')
  })

  it('aplica los colores válidos de la organización', () => {
    const root = document.createElement('div')
    applyAppearance({ ...DEFAULT_APPEARANCE, primary: '#1D4F91', accent: '#D97706' }, root)
    expect(root.style.getPropertyValue('--brand')).toBe('#1D4F91')
    expect(root.style.getPropertyValue('--accent')).toBe('#D97706')
  })

  it('ignora un color que no tiene el formato #RRGGBB (no se puede inyectar CSS)', () => {
    const root = document.createElement('div')
    applyAppearance({ ...DEFAULT_APPEARANCE, primary: 'red; background:url(x)', accent: '#D97706' }, root)
    expect(root.style.getPropertyValue('--brand')).toBe('')
  })
})
