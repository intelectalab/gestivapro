import { contrast } from './appearance'

/**
 * Colores sugeridos a partir del logo (rediseño del 01/11/2026, R-3): todo pasa en el navegador, sin
 * enviar el logo a ningún servicio ni usar librerías. Se descartan el fondo y el texto (blancos, negros y
 * grises), se agrupan los colores por tono y con los 1–3 que más pesan se arman 3–4 combinaciones.
 * El principal debe dejar leer texto blanco encima: si no, se oscurece y se avisa.
 */

export type Rgb = [number, number, number]
export type Weighted = { rgb: Rgb; weight: number }
export type Suggestion = { name: string; primary: string; accent: string; adjusted: boolean }

/** Acento genérico de fábrica, para logos de un solo color. */
export const FALLBACK_ACCENT = '#D97706'

export function toHex([r, g, b]: Rgb): string {
  return '#' + [r, g, b].map((c) => Math.max(0, Math.min(255, Math.round(c))).toString(16).padStart(2, '0')).join('').toUpperCase()
}

export function fromHex(hex: string): Rgb {
  const n = parseInt(hex.slice(1), 16)
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255]
}

/** Tono (0–360), saturación y luminosidad (0–1). */
export function toHsl([r, g, b]: Rgb): [number, number, number] {
  const [rr, gg, bb] = [r / 255, g / 255, b / 255]
  const max = Math.max(rr, gg, bb)
  const min = Math.min(rr, gg, bb)
  const l = (max + min) / 2
  if (max === min) return [0, 0, l]
  const d = max - min
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min)
  const h = max === rr ? (gg - bb) / d + (gg < bb ? 6 : 0) : max === gg ? (bb - rr) / d + 2 : (rr - gg) / d + 4
  return [h * 60, s, l]
}

/** Fondo, texto o gris: no sirve como color de marca. */
export function isNeutral(rgb: Rgb): boolean {
  const [, s, l] = toHsl(rgb)
  return l > 0.92 || l < 0.08 || s < 0.18
}

/** Nombre del color en español según su tono. */
export function hueName(hex: string): string {
  const [h, s, l] = toHsl(fromHex(hex))
  if (s < 0.18) return l < 0.5 ? 'Gris oscuro' : 'Gris'
  const names: Array<[number, string]> = [[15, 'Rojo'], [35, 'Naranja'], [48, 'Ámbar'], [65, 'Amarillo'], [160, 'Verde'], [190, 'Turquesa'], [235, 'Azul'], [260, 'Índigo'], [295, 'Morado'], [340, 'Rosa'], [360, 'Rojo']]
  return names.find(([max]) => h < max)?.[1] ?? 'Rojo'
}

function distance(a: Rgb, b: Rgb): number {
  return Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2])
}

/**
 * Agrupa los píxeles por tono (24 grupos de 15°) y devuelve el color medio de cada grupo con su peso,
 * del más usado al menos usado; une los que quedan muy parecidos.
 */
export function dominantColors(pixels: Rgb[], max = 3): Weighted[] {
  const buckets = new Map<number, { sum: Rgb; weight: number }>()
  for (const px of pixels) {
    if (isNeutral(px)) continue
    const key = Math.floor(toHsl(px)[0] / 15) % 24
    const b = buckets.get(key) ?? { sum: [0, 0, 0], weight: 0 }
    b.sum = [b.sum[0] + px[0], b.sum[1] + px[1], b.sum[2] + px[2]]
    b.weight++
    buckets.set(key, b)
  }
  const total = [...buckets.values()].reduce((n, b) => n + b.weight, 0)
  const colors = [...buckets.values()]
    .filter((b) => b.weight >= Math.max(1, total * 0.03)) // un borde suavizado no es un color de marca
    .map((b) => ({ rgb: b.sum.map((c) => c / b.weight) as Rgb, weight: b.weight }))
    .sort((a, b) => b.weight - a.weight)
  const merged: Weighted[] = []
  for (const c of colors) {
    const near = merged.find((m) => distance(m.rgb, c.rgb) < 48)
    if (near) {
      const w = near.weight + c.weight
      near.rgb = near.rgb.map((v, i) => (v * near.weight + c.rgb[i] * c.weight) / w) as Rgb
      near.weight = w
    } else {
      merged.push({ ...c })
    }
  }
  return merged.slice(0, max)
}

/** Oscurece de a poco hasta que el texto blanco se lea encima (contraste 4,5). */
export function readableOnWhite(hex: string): { hex: string; adjusted: boolean } {
  let rgb = fromHex(hex)
  let current = toHex(rgb)
  let steps = 0
  while (contrast(current, '#ffffff') < 4.5 && steps < 40) {
    rgb = rgb.map((c) => c * 0.94) as Rgb
    current = toHex(rgb)
    steps++
  }
  return { hex: current, adjusted: steps > 0 }
}

/** Un poco más oscuro, para la variante «oscura» de la marca. */
export function deepen(hex: string, amount = 0.22): string {
  return toHex(fromHex(hex).map((c) => c * (1 - amount)) as Rgb)
}

/** Arma las combinaciones sugeridas a partir de los colores dominantes (sin repetir). */
export function buildSuggestions(colors: Weighted[]): Suggestion[] {
  if (colors.length === 0) return []
  const main = toHex(colors[0].rgb)
  const second = colors[1] ? toHex(colors[1].rgb) : null
  const third = colors[2] ? toHex(colors[2].rgb) : null
  const out: Suggestion[] = []
  const add = (primary: string, accent: string, dark = false) => {
    const p = readableOnWhite(primary)
    const name = `${hueName(p.hex)}${p.adjusted || dark ? ' oscuro' : ''} + ${hueName(accent)}${accent === FALLBACK_ACCENT ? ' (genérico)' : ''}`
    if (!out.some((s) => s.primary === p.hex && s.accent === accent.toUpperCase())) {
      out.push({ name, primary: p.hex, accent: accent.toUpperCase(), adjusted: p.adjusted })
    }
  }
  const accent = second ?? FALLBACK_ACCENT
  add(main, accent)
  add(deepen(readableOnWhite(main).hex), accent, true)
  if (second) add(second, main)
  if (third) add(main, third)
  else if (second) add(main, FALLBACK_ACCENT)
  return out.slice(0, 4)
}

/** Lee el logo (archivo elegido o imagen ya guardada), lo achica y devuelve las combinaciones. */
export async function extractPalette(source: File | string, maxSide = 96): Promise<Suggestion[]> {
  let objectUrl: string
  if (typeof source === 'string') {
    // La imagen guardada se pide por la misma dirección que la aplicación (así el lienzo puede leerla).
    const u = new URL(source, window.location.href)
    const res = await fetch(u.pathname.startsWith('/api/') ? u.pathname + u.search : source, { credentials: 'include' })
    if (!res.ok) throw new Error('No se pudo leer el logo guardado.')
    objectUrl = URL.createObjectURL(await res.blob())
  } else {
    objectUrl = URL.createObjectURL(source)
  }
  try {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const el = new Image()
      el.onload = () => resolve(el)
      el.onerror = () => reject(new Error('No se pudo abrir la imagen del logo.'))
      el.src = objectUrl
    })
    const scale = Math.min(1, maxSide / Math.max(img.naturalWidth, img.naturalHeight))
    const w = Math.max(1, Math.round(img.naturalWidth * scale))
    const h = Math.max(1, Math.round(img.naturalHeight * scale))
    const canvas = document.createElement('canvas')
    canvas.width = w
    canvas.height = h
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    if (!ctx) return []
    ctx.drawImage(img, 0, 0, w, h)
    const data = ctx.getImageData(0, 0, w, h).data
    const pixels: Rgb[] = []
    for (let i = 0; i < data.length; i += 4) {
      if (data[i + 3] >= 128) pixels.push([data[i], data[i + 1], data[i + 2]])
    }
    return buildSuggestions(dominantColors(pixels))
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}
