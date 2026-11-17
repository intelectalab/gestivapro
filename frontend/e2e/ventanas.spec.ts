import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers'

/**
 * Las ventanas que se abren desde la barra superior («+ Nuevo proyecto», «+ Nueva incidencia») salían cortadas
 * arriba en producción (17/11/2026): el desenfoque de la barra las encerraba. Deben verse completas y centradas
 * en la pantalla, en escritorio y en celular.
 */
async function fullyVisible(page: Page, title: string) {
  const dialog = page.getByRole('dialog', { name: title })
  await expect(dialog).toBeVisible({ timeout: 20000 })
  await expect(dialog.getByRole('heading', { name: title })).toBeInViewport()
  const box = (await dialog.locator('> div').boundingBox())!
  const view = page.viewportSize()!
  expect(box.y).toBeGreaterThanOrEqual(0)
  expect(box.y + box.height).toBeLessThanOrEqual(view.height + 1)
  // Centrada en la pantalla, no en la barra superior.
  expect(Math.abs(box.y + box.height / 2 - view.height / 2)).toBeLessThan(view.height * 0.25)
}

test('«+ Nuevo proyecto» y «+ Nueva incidencia» se ven completas, con el título a la vista', async ({ page }) => {
  await page.setViewportSize(page.viewportSize()!.width < 768 ? { width: 390, height: 760 } : { width: 1600, height: 770 })
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos')
  await page.getByRole('button', { name: '+ Nuevo proyecto' }).click()
  await fullyVisible(page, 'Nuevo proyecto')
  await page.keyboard.press('Escape')

  await page.goto('/proyectos/PCL/resumen')
  await page.getByRole('button', { name: '+ Nueva incidencia' }).click()
  await fullyVisible(page, 'Nueva incidencia')
})
