/**
 * S42 · Cuánto consume un modelo: ejemplos de costo calculados en la pantalla a partir del precio por millón de tokens.
 * Son estimaciones: el consumo real depende del tamaño del código y de lo que responda la IA.
 */

export type Tier = 'potente' | 'equilibrado' | 'economico'
export type CatalogModel = { id: string; name: string; tier: Tier; in: number; out: number; context: number; verified: boolean }
export type CatalogProvider = { key: string; label: string; fixed_url: string | null; help: string; models: CatalogModel[] }
export type Catalog = { checked: string; providers: CatalogProvider[] }

export const TIERS: [Tier, string][] = [['potente', 'Potente'], ['equilibrado', 'Equilibrado'], ['economico', 'Económico']]

/** Trabajos típicos con los tokens aproximados que gastan. */
export const COST_EXAMPLES: { label: string; input: number; output: number }[] = [
  { label: 'Revisar un pull request', input: 20_000, output: 2_000 },
  { label: 'Análisis de código de 10 partes', input: 450_000, output: 15_000 },
  { label: 'Revisar 20 hallazgos de ciberseguridad', input: 120_000, output: 10_000 },
]

export type CostLevel = 'barato' | 'medio' | 'caro'

/** Dólares que cuesta un trabajo con estos precios (US$ por millón de tokens). */
export function costUsd(input: number, output: number, priceIn: number, priceOut: number): number {
  return (input * priceIn + output * priceOut) / 1_000_000
}

/** Barato, medio o caro según lo que cuesta revisar un pull request típico. */
export function costLevel(priceIn: number, priceOut: number): CostLevel {
  const pr = costUsd(COST_EXAMPLES[0].input, COST_EXAMPLES[0].output, priceIn, priceOut)
  if (pr < 0.035) return 'barato'
  if (pr <= 0.12) return 'medio'
  return 'caro'
}

/** «US$ 0.09», o «menos de US$ 0.01» cuando es casi nada. */
export function formatUsd(v: number): string {
  if (v > 0 && v < 0.01) return 'menos de US$ 0.01'
  return `US$ ${v.toFixed(2)}`
}

/** «20 mil», «450 mil», «1.5 millones» para leer los tokens sin contar ceros. */
export function tokensLabel(t: number): string {
  if (t >= 1_000_000) return `${(t / 1_000_000).toLocaleString('es-PE', { maximumFractionDigits: 1 })} ${t === 1_000_000 ? 'millón' : 'millones'}`
  if (t >= 1_000) return `${Math.round(t / 1_000).toLocaleString('es-PE')} mil`
  return t.toLocaleString('es-PE')
}

/** El modelo del catálogo para ese proveedor, si existe. */
export function findModel(catalog: Catalog, provider: string, model: string): CatalogModel | null {
  return catalog.providers.find((p) => p.key === provider)?.models.find((m) => m.id === model) ?? null
}

/** Lo que se elige en el selector de modelo (los precios como texto, tal como se escriben). */
export type ModelChoice = { provider: string; model: string; base_url: string; is_local: boolean; price_in: string; price_out: string }

const priceText = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v))
export const priceNumber = (v: string): number | null => (v.trim() === '' || Number.isNaN(Number(v)) ? null : Number(v))

/** Lo guardado (o el precio del catálogo si no hay precio guardado). */
export function initialChoice(
  saved: { provider: string | null; model: string | null; base_url: string | null; is_local: boolean; price_in?: number | null; price_out?: number | null } | null,
  catalog: Catalog,
): ModelChoice {
  const provider = saved?.provider ?? ''
  const model = saved?.model ?? ''
  const known = findModel(catalog, provider, model)
  return {
    provider, model, base_url: saved?.base_url ?? '', is_local: saved?.is_local ?? false,
    price_in: saved?.price_in != null ? priceText(saved.price_in) : priceText(known?.in),
    price_out: saved?.price_out != null ? priceText(saved.price_out) : priceText(known?.out),
  }
}

/** Lo que se envía a la API: la dirección solo para «compatible» y los precios como números (vacío = el del catálogo). */
export function choiceBody(v: ModelChoice, allowLocal = true) {
  const compatible = v.provider === 'compatible'
  return {
    provider: v.provider || null, model: v.model.trim() || null,
    base_url: compatible ? v.base_url.trim() || null : null, is_local: allowLocal && compatible ? v.is_local : false,
    price_in: priceNumber(v.price_in), price_out: priceNumber(v.price_out),
  }
}

/** S42 · Cómo trabajan las otras IA: los mismos textos en Configuración › IA y en Análisis con IA. */
export type CrossMode = 'revision' | 'paralelo'
export const MODE_LABEL: Record<CrossMode, string> = {
  revision: 'Revisión: la principal busca y las demás confirman',
  paralelo: 'En paralelo: todas analizan y se votan entre ellas (cuesta más)',
}
