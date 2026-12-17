import { readFileSync } from 'node:fs'
import { expect, test, type Locator, type Page } from '@playwright/test'
import { login } from './helpers'

/** Hace clic como la persona y revisa que lo descargado sea un PDF con el nombre esperado. */
async function expectPdf(page: Page, link: Locator, name: RegExp): Promise<void> {
  const [download] = await Promise.all([page.waitForEvent('download'), link.click()])
  expect(download.suggestedFilename()).toMatch(name)
  const path = await download.path()
  expect(readFileSync(path).subarray(0, 4).toString()).toBe('%PDF')
}

test.describe.configure({ mode: 'serial' })

// PDF del resultado de cada corrida terminada, para mandarlo al encargado (D-PDF-1..6). Solo lectura sobre la demo.
test('en Perfiles y escaneos, cada escaneo terminado se baja en PDF', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/escaneos')
  const pdfs = page.getByRole('link', { name: /Descargar el PDF del escaneo/ })
  await expect(pdfs.first()).toBeVisible({ timeout: 15000 })
  // Un escaneo en cola o que falló no tiene PDF: hay menos enlaces que filas.
  const rows = page.locator('table.t tbody tr, .tf-table tbody tr')
  expect(await pdfs.count()).toBeLessThan(await rows.count())

  const href = await pdfs.first().getAttribute('href')
  expect(href).toMatch(/^\/api\/proyectos\/PCL\/seguridad\/escaneos\/\d+\/informe\.pdf$/)
  await expectPdf(page, pdfs.first(), /^escaneo-PCL-\d+\.pdf$/)
  await page.screenshot({ path: test.info().outputPath('escaneos-pdf.png'), fullPage: true })
})

test('en Análisis con IA, la corrida terminada se baja en PDF', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia?tab=avance')
  const pdf = page.getByRole('link', { name: /Descargar el PDF del análisis/ }).first()
  await expect(pdf).toBeVisible({ timeout: 15000 })
  await expectPdf(page, pdf, /^analisis-ia-PCL-\d+\.pdf$/)
})
