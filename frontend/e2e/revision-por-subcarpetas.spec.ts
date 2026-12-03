import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio')

// S45 · Caso real (edunova, 03/12/2026): 93 partes y la carpeta «apps» sola con 79, así que no había forma de correr la
// revisión. Se simula la respuesta del cálculo con esos números (la demo no tiene un repositorio tan grande ni IA activa).
const BIG = {
  tokens: 1788804, usd: 9.39, month_used: 0, month_cap: 15000000, parts: 93, files: 762, too_big: true, reviewers: 0, mode: 'revision',
  folders: [{ folder: 'apps', parts: 79 }, { folder: 'infra', parts: 1 }, { folder: '(raíz)', parts: 1 }, { folder: '.github', parts: 1 }, { folder: 'packages', parts: 1 }],
  subfolders: {
    apps: [{ folder: 'apps/web', parts: 30 }, { folder: 'apps/api', parts: 25 }, { folder: 'apps/admin', parts: 24 }],
    'apps/web': [{ folder: 'apps/web/src', parts: 29 }],
  },
  batches: { count: 3, parts: [33, 31, 24], folders: [['apps/web', 'infra', '(raíz)', '.github'], ['apps/api', 'packages'], ['apps/admin']], skipped: 1, too_big: [] },
}

test('una carpeta de más de 40 partes se abre y se revisa por subcarpetas', async ({ page }) => {
  await page.route('**/api/proyectos/PCL/verificacion-ia', async (route) => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const json = await response.json()
    json.data.ai = { ...json.data.ai, ready: true }
    await route.fulfill({ response, json })
  })
  const sent: string[][] = []
  await page.route('**/api/proyectos/PCL/verificacion-ia/estimar', async (route) => {
    const folders: string[] = route.request().postDataJSON()?.scope?.folders ?? []
    sent.push(folders)
    const parts = folders.length === 0 ? 93 : folders.reduce((sum, f) => sum + (f === 'apps' ? 79 : f === 'apps/web' ? 30 : f === 'apps/api' ? 25 : f === 'apps/admin' ? 24 : 1), 0)
    await route.fulfill({ json: { data: { ...BIG, parts, too_big: parts > 40 } } })
  })

  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Revisión del código' }) })
  await card.getByRole('button', { name: 'Calcular costo' }).click({ timeout: 20000 })
  await expect(card.getByText('Son más de 40 partes: elige solo algunas carpetas.')).toBeVisible()

  // «apps» (79 partes) aparece abierta con sus subcarpetas.
  await expect(card.getByRole('button', { name: 'Ocultar subcarpetas' })).toBeVisible()
  await expect(card.getByRole('checkbox', { name: 'web (30 partes)', exact: true })).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeDisabled()
  // S45-3: dice por qué no se puede, y S45-2 ofrece revisar todo en varias corridas.
  await expect(card.getByText('«apps» sola tiene 79 partes y el máximo por corrida es 40', { exact: false })).toBeVisible()
  const batches = card.getByRole('group', { name: 'Revisión en varias corridas' })
  await expect(batches.getByText('En varias corridas: 3 corridas, una después de otra')).toBeVisible()
  await expect(batches.getByText('apps/admin', { exact: false })).toBeVisible()
  await expect(card.getByRole('button', { name: 'Revisar todo en varias corridas (3)' })).toBeEnabled()
  await card.screenshot({ path: test.info().outputPath('varias-corridas.png') })

  // Primera tanda: apps/web → 30 partes, ya se puede correr.
  await card.getByRole('checkbox', { name: 'web (30 partes)', exact: true }).check()
  await expect(card.getByText(/carpetas: apps\/web\)/)).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeEnabled()

  // Elegir la carpeta entera quita la subcarpeta (ya va dentro) y vuelve a pasar de 40.
  await card.getByRole('checkbox', { name: 'apps (79 partes)', exact: true }).check()
  await expect(card.getByRole('checkbox', { name: 'web (30 partes)', exact: true })).not.toBeChecked()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeDisabled()
  await expect.poll(() => sent.at(-1)).toEqual(['apps'])

  // Y elegir una subcarpeta quita la carpeta que la contiene.
  await card.getByRole('checkbox', { name: 'api (25 partes)', exact: true }).check()
  await expect.poll(() => sent.at(-1)).toEqual(['apps/api'])
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeEnabled()

  // Una subcarpeta con sus propias subcarpetas también se abre.
  await card.getByRole('button', { name: 'Ver subcarpetas (1)' }).click()
  await expect(card.getByRole('checkbox', { name: 'src (29 partes)', exact: true })).toBeVisible()
})
