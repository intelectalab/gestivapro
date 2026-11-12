import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la planificación se prueba en escritorio; el celular se revisa con capturas')

test('la líder ve el cronograma de PCL, mueve una tarea un día hábil con el teclado y lo deshace', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/gantt')
  await expect(page.locator('.gx-summary')).toContainText('Fin planificado', { timeout: 45_000 })
  await expect(page.locator('.gx-release', { hasText: '2.4' })).toBeVisible()
  const bar = page.getByRole('button', { name: /^PCL-91 Cabecera CSP/ })
  await bar.scrollIntoViewIfNeeded()
  const before = (await bar.getAttribute('aria-label')) ?? ''
  await bar.focus()
  await page.keyboard.press('Alt+ArrowRight')
  const undo = page.locator('.gx-undo')
  await expect(undo).toContainText('PCL-91 movida', { timeout: 20_000 })
  await expect(bar).not.toHaveAttribute('aria-label', before)
  await undo.getByRole('button', { name: 'Deshacer' }).click()
  await expect(page.getByText('Se deshizo el cambio.')).toBeVisible()
  await expect(bar).toHaveAttribute('aria-label', before)
})

test('dependencias y riesgos del proyecto', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/dependencias')
  const link = page.locator('.dep-chain', { hasText: 'PCL-92' }).filter({ hasText: 'PCL-94' })
  await expect(link).toContainText('bloquea a', { timeout: 45_000 })

  await page.goto('/proyectos/PCL/riesgos')
  await expect(page.getByText('Proveedor de pagos cambia su API')).toBeVisible({ timeout: 45_000 })
  await page.getByRole('button', { name: '+ Nuevo riesgo' }).click()
  const title = `Riesgo de prueba ${Date.now()}`
  await page.getByLabel('Riesgo', { exact: true }).fill(title)
  await page.getByLabel('Probabilidad').selectOption('4')
  await page.getByLabel('Impacto').selectOption('4')
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Riesgo registrado.')).toBeVisible()
  const row = page.getByRole('row', { name: new RegExp(title) })
  await expect(row).toContainText('4 × 4')
  await expect(row).toContainText('alto')

  page.once('dialog', (d) => void d.accept())
  await row.getByRole('button', { name: title }).click()
  await page.getByRole('button', { name: 'Quitar' }).click()
  await expect(page.getByText('Riesgo quitado.')).toBeVisible()
  await expect(page.getByRole('row', { name: new RegExp(title) })).toHaveCount(0)
})

test('el desarrollador inicia y detiene el temporizador en PCL-87', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/incidencias/87')
  await expect(page.getByRole('heading', { name: 'Dependencias' })).toBeVisible({ timeout: 45_000 })
  await expect(page.locator('b', { hasText: 'Bloquea a' })).toBeVisible()
  await page.getByRole('tab', { name: 'Tiempo' }).or(page.getByRole('button', { name: 'Tiempo', exact: true })).first().click()
  const stop = page.getByRole('button', { name: /^Detener temporizador/ })
  if (await stop.isVisible()) await stop.click()
  await page.getByRole('button', { name: 'Iniciar temporizador' }).click()
  await expect(page.getByText('Temporizador en marcha para PCL-87.')).toBeVisible()
  await page.getByRole('button', { name: /^Detener temporizador/ }).click()
  await expect(page.getByText(/Temporizador detenido|Se registraron/)).toBeVisible()
  await expect(page.getByRole('button', { name: 'Iniciar temporizador' })).toBeVisible()
})
