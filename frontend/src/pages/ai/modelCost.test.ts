import { COST_EXAMPLES, costLevel, costUsd, findModel, formatUsd, tokensLabel, type Catalog } from './modelCost'

describe('Costo estimado de un modelo (S42)', () => {
  it('calcula los dólares con el precio por millón de entrada y de salida', () => {
    // 20 mil de entrada a US$ 3 y 2 mil de salida a US$ 15 = 0.06 + 0.03
    expect(costUsd(20_000, 2_000, 3, 15)).toBeCloseTo(0.09, 6)
    expect(costUsd(450_000, 15_000, 1, 5)).toBeCloseTo(0.525, 6)
    expect(costUsd(1_000, 1_000, 0, 0)).toBe(0)
  })

  it('dice si el modelo es barato, medio o caro según un pull request típico', () => {
    expect(COST_EXAMPLES[0]).toMatchObject({ input: 20_000, output: 2_000 })
    expect(costLevel(0.25, 2)).toBe('barato')
    expect(costLevel(3, 15)).toBe('medio')
    expect(costLevel(5, 25)).toBe('caro')
  })

  it('muestra los montos y los tokens en palabras simples', () => {
    expect(formatUsd(0.09)).toBe('US$ 0.09')
    expect(formatUsd(0.004)).toBe('menos de US$ 0.01')
    expect(formatUsd(0)).toBe('US$ 0.00')
    expect(tokensLabel(20_000)).toBe('20 mil')
    expect(tokensLabel(450_000)).toBe('450 mil')
    expect(tokensLabel(900)).toBe('900')
  })

  it('encuentra el modelo en el catálogo del proveedor', () => {
    const catalog: Catalog = { checked: '2026-12-02', providers: [{ key: 'openai', label: 'OpenAI', fixed_url: 'https://api.openai.com', help: '', models: [{ id: 'gpt-x', name: 'GPT X', tier: 'potente', in: 2, out: 8, context: 0, verified: true }] }] }
    expect(findModel(catalog, 'openai', 'gpt-x')?.name).toBe('GPT X')
    expect(findModel(catalog, 'openai', 'otro')).toBeNull()
    expect(findModel(catalog, 'google', 'gpt-x')).toBeNull()
  })
})
