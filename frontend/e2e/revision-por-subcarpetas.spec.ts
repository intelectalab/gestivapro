import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio')

// D-GRA · Caso real (RRHH, 18/12/2026): 421 partes y US$ 76, sin forma de revisarlo todo. Se simula la respuesta del
// cálculo con números parecidos (la demo no tiene un repositorio tan grande ni IA activa).
const BIG = {
  tokens: 7850000, month_used: 0, month_cap: 15000000, files: 2834, reviewers: 0, mode: 'revision', over_limit: false,
  folders: [{ folder: 'apps', parts: 311 }, { folder: 'infra', parts: 1 }],
  subfolders: { apps: [{ folder: 'apps/web', parts: 30 }, { folder: 'apps/api', parts: 281 }], 'apps/api': [{ folder: 'apps/api/src', parts: 270 }] },
}
type Scope = { folders: string[]; all_files: boolean; changed_only: boolean; large: boolean; economic: boolean; whole?: boolean }

test('un proyecto grande se revisa entero con un clic y las opciones bajan el costo', async ({ page }) => {
  await page.route('**/api/proyectos/PCL/verificacion-ia', async (route) => {
    if (route.request().method() !== 'GET') {
      started = route.request().postDataJSON().scope
      return route.fulfill({ status: 422, json: { message: 'Prueba: no se corre de verdad.' } })
    }
    const response = await route.fetch()
    const json = await response.json()
    json.data.ai = { ...json.data.ai, ready: true, provider: 'anthropic', main_excluded: false, reviewers: [], rules: { min_per_run: 0, max_per_run: 6, defaults: [] } }
    await route.fulfill({ response, json })
  })
  let started: Scope | undefined
  const sent: Scope[] = []
  await page.route('**/api/proyectos/PCL/verificacion-ia/estimar', async (route) => {
    const scope: Scope = route.request().postDataJSON().scope
    sent.push(scope)
    const parts = scope.folders.includes('apps/web') ? 30 : scope.large ? 105 : 311
    const usd = (scope.large ? 40 : 56) * (scope.economic ? 0.5 : 1)
    await route.fulfill({ json: { data: { ...BIG, parts, usd, too_big: parts > 40, unchanged: 12, secondary: scope.all_files ? {} : { pruebas: 339, traducciones: 159 } } } })
  })

  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Revisión del código' }) })
  await card.getByRole('button', { name: 'Calcular costo' }).click({ timeout: 20000 })

  // De fábrica: solo código importante y solo lo que cambió; se dice qué queda fuera.
  await expect(card.getByText('Quedan fuera: 339 de pruebas, 159 de traducciones.')).toBeVisible()
  await expect(card.getByText('12 archivos siguen iguales y no se vuelven a pagar.')).toBeVisible()
  expect(sent[0]).toMatchObject({ all_files: false, changed_only: true, large: false, economic: false })
  await expect(card.getByRole('button', { name: 'Revisar todo (311 partes)' })).toBeEnabled()

  // Las carpetas se ven siempre, y las de más de 40 partes vienen abiertas con sus subcarpetas.
  await expect(card.getByText('Carpetas (opcional: sin elegir, se revisa todo)')).toBeVisible()
  await expect(card.getByRole('checkbox', { name: 'web (30 partes)', exact: true })).toBeVisible()
  await expect(card.getByRole('checkbox', { name: 'src (270 partes)', exact: true })).toBeVisible()
  await card.getByRole('button', { name: 'Ocultar subcarpetas' }).first().click()
  await expect(card.getByRole('checkbox', { name: 'web (30 partes)', exact: true })).toBeHidden()

  // Cada opción vuelve a calcular.
  await card.getByRole('checkbox', { name: 'Partes grandes' }).check()
  await expect(card.getByText('US$ 40.00')).toBeVisible()
  await card.getByRole('checkbox', { name: /^Modo económico/ }).check()
  await expect(card.getByText('US$ 20.00')).toBeVisible()
  await card.screenshot({ path: test.info().outputPath('revisar-todo.png') })

  // Un solo clic: una corrida con todo.
  await card.getByRole('button', { name: 'Revisar todo (105 partes)' }).click()
  await expect(card.getByText('Prueba: no se corre de verdad.')).toBeVisible()
  expect(started).toMatchObject({ whole: true, large: true, economic: true, folders: [] })

  // También se pueden elegir carpetas: con 30 partes es la revisión de siempre.
  await card.getByRole('button', { name: 'Ver subcarpetas (2)' }).click()
  await card.getByRole('checkbox', { name: 'web (30 partes)', exact: true }).check()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeEnabled()
  await card.getByRole('checkbox', { name: 'apps (311 partes)', exact: true }).check()
  await expect.poll(() => sent.at(-1)?.folders).toEqual(['apps'])
})

test('en un proyecto chico también se ven las carpetas y se puede elegir solo una', async ({ page }) => {
  await page.route('**/api/proyectos/PCL/verificacion-ia', async (route) => {
    const response = await route.fetch()
    const json = await response.json()
    json.data.ai = { ...json.data.ai, ready: true, provider: 'anthropic', main_excluded: false, reviewers: [], rules: { min_per_run: 0, max_per_run: 6, defaults: [] } }
    await route.fulfill({ response, json })
  })
  const sent: string[][] = []
  await page.route('**/api/proyectos/PCL/verificacion-ia/estimar', async (route) => {
    const folders: string[] = route.request().postDataJSON().scope.folders
    sent.push(folders)
    await route.fulfill({ json: { data: { ...BIG, usd: 1, parts: folders.length ? 5 : 12, too_big: false, unchanged: 0, secondary: {},
      folders: [{ folder: 'backend', parts: 9 }, { folder: 'frontend', parts: 3 }], subfolders: { backend: [{ folder: 'backend/app', parts: 5 }, { folder: 'backend/config', parts: 1 }] } } } })
  })
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Revisión del código' }) })
  await card.getByRole('button', { name: 'Calcular costo' }).click({ timeout: 20000 })
  await expect(card.getByRole('checkbox', { name: 'backend (9 partes)', exact: true })).toBeVisible()
  await card.getByRole('button', { name: 'Ver subcarpetas (2)' }).click()
  await card.getByRole('checkbox', { name: 'app (5 partes)', exact: true }).check()
  await expect.poll(() => sent.at(-1)).toEqual(['backend/app'])
  await expect(card.getByText('Carpetas elegidas')).toBeVisible()
  await expect(card.getByRole('button', { name: 'Correr revisión' })).toBeEnabled()
})
