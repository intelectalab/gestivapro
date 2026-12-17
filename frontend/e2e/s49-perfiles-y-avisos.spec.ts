import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/**
 * S49 (IAJ-02, CAR-02, AYU-02) · Perfiles de evaluación de fábrica, su programación en un proyecto y los avisos de la
 * cartera. Solo de lectura sobre la demo: las corridas programadas, los avisos y la ayuda con datos se prueban en el
 * backend (AiEvalProfilesTest, PortfolioAlertsTest, HelpProjectDataTest).
 */
test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio; el celular se revisa con capturas')

test('perfiles de evaluación: los de fábrica y su programación en el proyecto', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/perfiles-ia')
  await expect(page.getByRole('heading', { name: 'Rápida' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('heading', { name: 'Auditoría' })).toBeVisible()
  await expect(page.getByText('En paralelo con votación').first()).toBeVisible()
  await page.getByRole('button', { name: 'Nuevo perfil' }).click()
  await expect(page.getByRole('dialog')).toContainText('Qué analiza')
  await page.getByRole('button', { name: 'Cancelar' }).click()

  await page.goto('/proyectos/CRM/verificacion-ia?tab=perfiles')
  await expect(page.getByRole('heading', { name: 'Perfiles y programación' })).toBeVisible({ timeout: 20000 })
  const when = page.getByLabel('Cuándo corre Rápida')
  await expect(when).toHaveValue('manual')
  await when.selectOption('semanal')
  await expect(page.getByLabel('Día de la semana')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Guardar' })).toBeVisible()
})

test('cartera: avisos con los días sin commits que cambia el Administrador', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/cartera')
  await expect(page.getByRole('heading', { name: 'Avisos de la cartera' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(/lleva 7 días sin commits/)).toBeVisible()
  await expect(page.getByLabel('Días sin commits')).toHaveCount(0)
})

test('cartera: el Administrador ve los días sin commits para editarlos', async ({ page }) => {
  await login(page, PEOPLE.superadmin)
  await page.goto('/cartera')
  await expect(page.getByLabel('Días sin commits')).toHaveValue('7', { timeout: 20000 })
})
