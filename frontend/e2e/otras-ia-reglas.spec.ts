import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'la configuración de IA se prueba en escritorio; el celular se revisa con capturas')
test.describe.configure({ mode: 'serial' })

const NAMES = ['E2E otra IA DeepSeek', 'E2E otra IA OpenAI']

/** Deja la demo como estaba: reglas de fábrica y sin las otras IA de esta prueba (con la sesión del navegador). */
async function cleanup(page: Page) {
  await page.evaluate(async (names) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf }
    await fetch('/api/org/ia/revisores/ajustes', { method: 'PUT', headers, body: JSON.stringify({ min_per_run: 0, max_per_run: 6, defaults: [], max_per_pr: 3 }) })
    const list = (await (await fetch('/api/org/ia/revisores', { headers })).json()).data.reviewers as { id: number; name: string }[]
    for (const r of list.filter((x) => names.includes(x.name))) await fetch(`/api/org/ia/revisores/${r.id}`, { method: 'DELETE', headers })
  }, NAMES)
}

// D-OIA-1 a D-OIA-5: el Administrador agrega varias otras IA seguidas y elige cuántas se usan y cuáles vienen marcadas.
test('el administrador agrega dos otras IA seguidas y fija de 2 a 3 por análisis', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/asistente-ia')
  await expect(page.getByRole('heading', { name: 'Otras IA', exact: true })).toBeVisible({ timeout: 20000 })
  await cleanup(page)
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Otras IA', exact: true })).toBeVisible({ timeout: 20000 })

  // «Otras IA» va antes que su uso en el supervisor de pull requests.
  await expect(page.getByRole('heading', { name: 'Otras IA en el supervisor de pull requests' })).toBeVisible()
  const order = await page.getByRole('heading', { name: /^Otras IA/ }).allInnerTexts()
  expect(order.indexOf('Otras IA')).toBeLessThan(order.indexOf('Otras IA en el supervisor de pull requests'))

  await page.getByRole('button', { name: 'Agregar otra IA' }).click()
  for (const [i, [name, provider]] of [[NAMES[0], 'deepseek'], [NAMES[1], 'openai']].entries()) {
    const modal = page.getByRole('dialog', { name: 'Agregar otra IA' })
    await expect(modal.getByLabel('Nombre')).toHaveValue('')
    await modal.getByLabel('Nombre').fill(name)
    await modal.getByRole('combobox', { name: /^Proveedor/ }).selectOption(provider)
    await modal.getByLabel('Clave de API').fill('clave-de-prueba-e2e-123456')
    await modal.getByRole('checkbox', { name: /Acepto la política de datos/ }).check()
    // La primera con «Guardar y agregar otra»: la ventana vuelve vacía. La segunda con «Guardar».
    await modal.getByRole('button', { name: i === 0 ? 'Guardar y agregar otra' : 'Guardar', exact: true }).click()
    if (i === 0) await expect(page.locator('.as-rev')).toContainText(NAMES[0])
  }
  await expect(page.getByRole('dialog', { name: 'Agregar otra IA' })).toHaveCount(0)
  await expect(page.locator('.as-rev')).toContainText(NAMES[1])

  const rules = page.getByRole('group', { name: 'Cuántas otras IA se usan' })
  await rules.getByLabel('Mínimo por análisis').selectOption('2')
  await rules.getByLabel('Máximo por análisis').selectOption('3')
  await rules.getByLabel('Máximo en el supervisor de pull requests').selectOption('4')
  for (const name of NAMES) await rules.getByRole('checkbox', { name: new RegExp(name) }).check()
  await rules.getByRole('button', { name: 'Guardar cuántas se usan' }).click()
  await expect(page.getByText('Guardado: cada análisis usa de 2 a 3 otras IA.')).toBeVisible()
  await expect(page.getByText('Además del supervisor, hasta 4 otras IA revisan cada pull request', { exact: false })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('otras-ia-reglas.png'), fullPage: true })
})

test('el análisis abre con las dos marcadas y avisa si se baja del mínimo', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia?tab=codigo')
  const box = page.getByRole('group', { name: 'Otras IA (al menos 2)' }).first()
  await expect(box).toBeVisible({ timeout: 20000 })
  for (const name of NAMES) await expect(box.getByRole('checkbox', { name: new RegExp(name) })).toBeChecked()
  await box.getByRole('checkbox', { name: new RegExp(NAMES[1]) }).uncheck()
  await expect(box.getByRole('status')).toHaveText('El Administrador pide al menos 2 otras IA en cada análisis: marca 1 más.')
  await box.screenshot({ path: test.info().outputPath('analisis-minimo.png') })
})

test('limpieza: la demo vuelve a las reglas de fábrica', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/asistente-ia')
  await expect(page.getByRole('heading', { name: 'Otras IA', exact: true })).toBeVisible({ timeout: 20000 })
  await cleanup(page)
})
