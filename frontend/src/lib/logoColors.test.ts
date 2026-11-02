import { describe, expect, it } from 'vitest'
import { contrast } from './appearance'
import { buildSuggestions, dominantColors, FALLBACK_ACCENT, hueName, isNeutral, readableOnWhite, type Rgb } from './logoColors'

const many = (rgb: Rgb, n: number): Rgb[] => Array.from({ length: n }, () => rgb)

describe('colores a partir del logo', () => {
  it('descarta fondo blanco, texto negro y grises', () => {
    expect(isNeutral([255, 255, 255])).toBe(true)
    expect(isNeutral([10, 10, 10])).toBe(true)
    expect(isNeutral([128, 130, 129])).toBe(true)
    expect(isNeutral([29, 107, 58])).toBe(false)
  })

  it('nombra los colores en español por su tono', () => {
    expect(hueName('#1D6B3A')).toBe('Verde')
    expect(hueName('#F2994A')).toBe('Naranja')
    expect(hueName('#1D4F91')).toBe('Azul')
    expect(hueName('#C0392B')).toBe('Rojo')
    expect(hueName('#7D3C98')).toBe('Morado')
  })

  it('encuentra los colores dominantes ignorando el fondo y une los muy parecidos', () => {
    const pixels = [...many([255, 255, 255], 500), ...many([29, 107, 58], 300), ...many([33, 112, 62], 50), ...many([242, 153, 74], 120), ...many([0, 0, 0], 80)]
    const colors = dominantColors(pixels)
    expect(colors).toHaveLength(2)
    expect(hueName('#' + colors[0].rgb.map((c) => Math.round(c).toString(16).padStart(2, '0')).join(''))).toBe('Verde')
    expect(colors[0].weight).toBe(350)
  })

  it('un logo gris o negro no da sugerencias', () => {
    expect(buildSuggestions(dominantColors([...many([255, 255, 255], 100), ...many([40, 40, 40], 100)]))).toEqual([])
  })

  it('oscurece el principal hasta que el texto blanco se lea', () => {
    const r = readableOnWhite('#F4D03F')
    expect(r.adjusted).toBe(true)
    expect(contrast(r.hex, '#ffffff')).toBeGreaterThanOrEqual(4.5)
    expect(readableOnWhite('#1D4F91')).toEqual({ hex: '#1D4F91', adjusted: false })
  })

  it('arma combinaciones distintas con el principal legible', () => {
    const s = buildSuggestions(dominantColors([...many([29, 107, 58], 300), ...many([242, 153, 74], 120)]))
    expect(s.length).toBeGreaterThanOrEqual(3)
    expect(s.length).toBeLessThanOrEqual(4)
    expect(s.map((x) => x.name)).toEqual(['Verde + Naranja', 'Verde oscuro + Naranja', 'Naranja oscuro + Verde', 'Verde + Naranja (genérico)'])
    for (const x of s) expect(contrast(x.primary, '#ffffff')).toBeGreaterThanOrEqual(4.5)
    expect(new Set(s.map((x) => `${x.primary}${x.accent}`)).size).toBe(s.length)
    // El naranja como principal se oscurece y lo dice.
    const orange = s.find((x) => x.name.startsWith('Naranja'))
    expect(orange?.adjusted).toBe(true)
    expect(orange?.name).toContain('oscuro')
  })

  it('con un solo color usa el acento genérico', () => {
    const s = buildSuggestions(dominantColors(many([29, 79, 145], 200)))
    expect(s[0].accent).toBe(FALLBACK_ACCENT)
    expect(s.length).toBeGreaterThanOrEqual(2)
  })
})
