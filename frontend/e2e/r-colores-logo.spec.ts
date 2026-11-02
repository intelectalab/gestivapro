import { deflateSync } from 'node:zlib'
import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/** PNG de prueba: mitad verde y mitad naranja sobre fondo blanco (sin archivos guardados en el repositorio). */
function twoColorPng(): Buffer {
  const w = 40
  const h = 20
  const rows: number[] = []
  for (let y = 0; y < h; y++) {
    rows.push(0) // sin filtro
    for (let x = 0; x < w; x++) {
      const border = y < 2 || y >= h - 2
      const [r, g, b] = border ? [255, 255, 255] : x < 26 ? [29, 107, 58] : [242, 153, 74]
      rows.push(r, g, b)
    }
  }
  const crcTable = Array.from({ length: 256 }, (_, n) => {
    let c = n
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1
    return c >>> 0
  })
  const crc = (buf: Buffer) => {
    let c = 0xffffffff
    for (const byte of buf) c = crcTable[(c ^ byte) & 0xff] ^ (c >>> 8)
    return (c ^ 0xffffffff) >>> 0
  }
  const chunk = (type: string, data: Buffer) => {
    const len = Buffer.alloc(4)
    len.writeUInt32BE(data.length)
    const td = Buffer.concat([Buffer.from(type, 'ascii'), data])
    const c = Buffer.alloc(4)
    c.writeUInt32BE(crc(td))
    return Buffer.concat([len, td, c])
  }
  const ihdr = Buffer.alloc(13)
  ihdr.writeUInt32BE(w, 0)
  ihdr.writeUInt32BE(h, 4)
  ihdr[8] = 8 // bits por canal
  ihdr[9] = 2 // RGB
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(Buffer.from(rows))), chunk('IEND', Buffer.alloc(0))])
}

test('el administrador sube el logo, ve colores sugeridos y los usa en la vista previa (sin guardar)', async ({ page }) => {
  await login(page, PEOPLE.adminAndina)
  await page.goto('/configuracion/organizacion')
  await expect(page.getByRole('heading', { name: 'Colores sugeridos a partir del logo' })).toBeVisible({ timeout: 20000 })

  await page.getByLabel('Subir logo').setInputFiles({ name: 'logo-prueba.png', mimeType: 'image/png', buffer: twoColorPng() })
  const first = page.getByRole('button', { name: /^Verde \+ Naranja #/ })
  await expect(first).toBeVisible({ timeout: 15000 })
  await expect(first).toHaveAttribute('aria-pressed', 'false')
  // El naranja como principal se oscurece para que el texto blanco se lea.
  await expect(page.getByText('Se oscureció para que el texto blanco se lea.').first()).toBeVisible()

  const preview = page.getByLabel('Vista previa de los colores')
  await first.click()
  await expect(first).toHaveAttribute('aria-pressed', 'true')
  const brand = await preview.evaluate((el) => getComputedStyle(el).getPropertyValue('--brand').trim())
  expect(brand.toUpperCase()).toBe('#1D6B3A')

  await page.getByRole('button', { name: 'Usar estos colores' }).click()
  await expect(page.getByLabel('Color principal')).toHaveValue('#1d6b3a')
  await expect(page.getByLabel('Color de acento')).toHaveValue('#f2994a')

  // No se guarda: se quita el logo de prueba para dejar la demostración como estaba.
  await page.getByRole('button', { name: 'Quitar' }).first().click()
  await expect(page.getByText('Imagen quitada.')).toBeVisible()
})
