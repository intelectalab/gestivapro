import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio')

// D-CIB · La demo no tiene IA activa ni un repositorio grande: se simula el cálculo con números de proyectos reales.
const BASE = { tokens: 60000, usd: 0.9, month_used: 0, month_cap: 15000000, reviewers: 0, mode: 'revision' }

async function aiReady(page: Page) {
  await page.route('**/api/proyectos/PCL/verificacion-ia', async (route) => {
    if (route.request().method() !== 'GET') return route.fulfill({ status: 422, json: { message: 'Prueba: no se corre de verdad.' } })
    const response = await route.fetch()
    const json = await response.json()
    json.data.ai = { ...json.data.ai, ready: true, provider: 'anthropic', main_excluded: false, reviewers: [], rules: { min_per_run: 0, max_per_run: 6, defaults: [] } }
    await route.fulfill({ response, json })
  })
}

test('Ciberseguridad dice cuántos quedan, cuáles no se vuelven a pagar y deja revisarlos de nuevo', async ({ page }) => {
  await aiReady(page)
  const sent: { again: boolean }[] = []
  let data: Record<string, unknown> = { findings: 40, open: 57, reviewed: 0, left: 17, parts: 8 }
  await page.route('**/api/proyectos/PCL/verificacion-ia/estimar', async (route) => {
    sent.push(route.request().postDataJSON().scope)
    await route.fulfill({ json: { data: { ...BASE, ...data } } })
  })
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia?tab=ciberseguridad')
  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Revisar hallazgos' }) })
  await card.getByRole('button', { name: 'Calcular costo' }).click({ timeout: 20000 })
  await expect(card.getByText('40 de 57 hallazgos abiertos, en 8 grupos.')).toBeVisible()
  await expect(card.getByText(/Quedan 17 para la próxima corrida/)).toBeVisible()
  await card.screenshot({ path: test.info().outputPath('ciberseguridad.png') })

  // Todo revisado: no se puede pagar de nuevo sin pedirlo.
  await card.getByRole('button', { name: 'Cancelar' }).click()
  data = { findings: 0, open: 57, reviewed: 57, left: 0, parts: 0 }
  await card.getByRole('button', { name: 'Calcular costo' }).click()
  await expect(card.getByText('57 ya tienen opinión y no cambiaron: no se vuelven a pagar.')).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeDisabled()
  await card.getByRole('checkbox', { name: 'Volver a revisar los que ya tienen opinión' }).check()
  await card.getByRole('button', { name: 'Calcular costo' }).click()
  await expect.poll(() => sent.map((s) => s.again)).toEqual([false, false, true])
})

test('Pantallas marca las carpetas encontradas y no deja correr sin elegir ninguna', async ({ page }) => {
  await aiReady(page)
  const sent: string[][] = []
  let found = true
  await page.route('**/api/proyectos/PCL/verificacion-ia/estimar', async (route) => {
    const folders: string[] = route.request().postDataJSON().scope.folders
    sent.push(folders)
    const chosen = folders.length ? folders : found ? ['apps/web', 'apps/site'] : []
    await route.fulfill({ json: { data: {
      ...BASE, files: 700, parts: chosen.length ? 70 : 397, too_big: true, over_limit: false, unchanged: 0, secondary: {},
      detected: folders.length ? [] : chosen, needs_folders: chosen.length === 0,
      folders: [{ folder: 'apps', parts: 292 }, { folder: 'kit', parts: 43 }],
      subfolders: { apps: [{ folder: 'apps/api', parts: 224 }, { folder: 'apps/web', parts: 65 }, { folder: 'apps/site', parts: 5 }] },
    } } })
  })
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia?tab=pantallas')
  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Revisión de pantallas' }) })
  await card.getByRole('button', { name: 'Calcular costo' }).click({ timeout: 20000 })

  const web = card.getByRole('checkbox', { name: 'web (65 partes)' })
  const site = card.getByRole('checkbox', { name: 'site (5 partes)' })
  await expect(web).toBeChecked()
  await expect(site).toBeChecked()
  await expect(card.getByRole('checkbox', { name: 'api (224 partes)' })).not.toBeChecked()
  await expect(card.getByRole('button', { name: 'Revisar todo (70 partes)' })).toBeEnabled()
  await card.screenshot({ path: test.info().outputPath('pantallas.png') })

  await site.uncheck()
  await expect.poll(() => sent.at(-1)).toEqual(['apps/web'])
  await web.uncheck()
  await expect(card.getByText('Marca al menos una carpeta para ver el costo.')).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeDisabled()
  expect(sent).toHaveLength(2) // sin carpetas no se vuelve a calcular

  await card.getByRole('button', { name: 'Cancelar' }).click()
  found = false
  await card.getByRole('button', { name: 'Calcular costo' }).click()
  await expect(card.getByText(/No encontramos las carpetas de las pantallas/)).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeDisabled()
})
