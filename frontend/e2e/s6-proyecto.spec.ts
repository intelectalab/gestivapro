import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la planificación se prueba en escritorio; el celular se revisa con capturas')

test('la líder ve el Gantt de PCL y mueve una barra un día (y la deja como estaba)', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/gantt')
  await expect(page.getByText('La entrega queda bloqueada si el Estándar mínimo no está completo')).toBeVisible({ timeout: 45_000 })
  await expect(page.locator('.gantt-label', { hasText: 'Entrega 2.4' })).toBeVisible()
  const bar = page.getByLabel(/^PCL-87 del /)
  await expect(bar).toBeVisible()
  await bar.scrollIntoViewIfNeeded()
  const before = (await bar.getAttribute('aria-label')) ?? ''

  const box = (await bar.boundingBox())!
  const day = 26
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
  await page.mouse.down()
  await page.mouse.move(box.x + box.width / 2 + day * 2 + 4, box.y + box.height / 2, { steps: 6 })
  await page.mouse.up()
  await expect(page.getByText(/^PCL-87: del /)).toBeVisible()
  await expect(bar).not.toHaveAttribute('aria-label', before)
  await expect(bar).not.toHaveClass(/dragging/)

  // Volver a las fechas originales.
  const moved = (await bar.boundingBox())!
  await page.mouse.move(moved.x + moved.width / 2, moved.y + moved.height / 2)
  await page.mouse.down()
  await page.mouse.move(moved.x + moved.width / 2 - day * 2 - 4, moved.y + moved.height / 2, { steps: 6 })
  await page.mouse.up()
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
