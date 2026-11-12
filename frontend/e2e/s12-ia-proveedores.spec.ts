import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'riesgo IA y proveedores se prueban en escritorio; el celular se revisa con capturas')

test('la líder ve el índice de riesgo IA de PCL en «alto» con sus 4 señales y la tendencia', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/riesgo-ia')
  await expect(page).toHaveURL(/\/proyectos\/PCL\/seguridad\/riesgo-ia$/)
  const score = page.getByLabel('Índice de riesgo IA')
  await expect(score).toContainText('Riesgo alto', { timeout: 20000 })
  for (const s of ['PR grandes sin revisión', 'Commits con coautor IA', 'Dependencias sospechosas', 'Hallazgos por cada 1 000 líneas']) {
    await expect(page.getByText(s, { exact: true })).toBeVisible()
  }
  await expect(page.getByRole('heading', { name: 'Tendencia por mes' })).toBeVisible()
  await expect(page.getByText('Sugerencia:')).toBeVisible()
  await page.getByRole('button', { name: 'Últimos 90 días' }).click()
  await expect(page).toHaveURL(/dias=90/)
  await expect(score).toContainText(/Riesgo (alto|medio|bajo)/)
})

test('el administrador ve Proveedores con DevSur SAC y abre su historial de auditorías', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/proveedores')
  const devsur = page.getByRole('button', { name: /DevSur SAC/ })
  await expect(devsur).toBeVisible({ timeout: 20000 })
  await devsur.click()
  await expect(page.getByRole('heading', { name: 'Auditorías de DevSur SAC' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'AUD-2026-005' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'AUD-2026-007' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Editar datos' })).toBeVisible()
})

test('Configuración › Inteligencia artificial guarda el asistente apagado sin pedir clave', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/asistente-ia')
  const card = page.locator('section.card', { has: page.getByRole('heading', { name: 'Asistente de hallazgos' }) })
  await expect(card.getByText('Qué se envía:', { exact: false })).toBeVisible({ timeout: 20000 })
  const toggle = card.getByLabel('Activar')
  if (await toggle.isChecked()) await toggle.uncheck()
  await card.getByRole('button', { name: 'Guardar', exact: true }).click()
  await expect(card.getByRole('status')).toBeVisible()
})

test('el desarrollador no ve «Proveedores» en el menú', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/')
  await expect(page.getByRole('link', { name: 'Mi trabajo' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: /Proveedores/ })).toHaveCount(0)
})
