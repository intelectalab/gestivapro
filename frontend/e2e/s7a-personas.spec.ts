import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'personas y equipos se prueban en escritorio; el celular se revisa con capturas')

test('la líder abre la ficha de Luis desde la carga y ve sus tareas y su carga', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/carga-de-trabajo')
  await page.getByRole('link', { name: 'Luis Paredes' }).first().click()
  await expect(page).toHaveURL(/\/personas\/\d+$/)
  await expect(page.getByRole('heading', { name: 'Luis Paredes' }).first()).toBeVisible()
  await expect(page.getByText('Carga esta semana')).toBeVisible()
  await expect(page.locator('.kpi').filter({ hasText: 'Carga esta semana' })).toContainText(/h \/ \d+ h/)
  await page.getByRole('tab', { name: /Tareas/ }).click()
  await expect(page.getByRole('link', { name: 'PCL-87' })).toBeVisible()
  await expect(page.getByRole('tab', { name: 'Permisos' })).toHaveCount(0) // solo el Administrador
})

test('el Administrador ve los permisos; el desarrollador no los ve en la ficha de otra persona', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/equipos')
  await page.getByRole('region', { name: 'Desarrollo SaaS' }).getByRole('link', { name: 'Luis Paredes' }).click()
  await expect(page.getByRole('heading', { name: 'Luis Paredes' }).first()).toBeVisible()
  await page.getByRole('tab', { name: 'Permisos' }).click()
  await expect(page.getByRole('cell', { name: 'Portal de Pagos PCL' })).toBeVisible()

  await page.context().clearCookies()
  await login(page, 'luis@gsc.test')
  await page.goto('/equipos')
  await page.getByRole('region', { name: 'Desarrollo SaaS' }).getByRole('link', { name: 'Carla Mendoza' }).click()
  await expect(page.getByRole('heading', { name: 'Carla Mendoza' }).first()).toBeVisible()
  await expect(page.getByRole('tab', { name: 'Permisos' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: /usuario de GitHub|Cambiar/ })).toHaveCount(0)
})

test('la líder crea un equipo con Rocío y lo quita', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/equipos')
  const name = `Equipo prueba ${Date.now() % 100000}`
  await page.getByRole('button', { name: '+ Nuevo equipo' }).click()
  await page.getByLabel('Nombre', { exact: true }).fill(name)
  await page.getByLabel('Buscar persona').fill('rocio')
  await page.getByRole('dialog').getByLabel('Rocío Quispe').check()
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Equipo creado.')).toBeVisible()
  const card = page.getByRole('region', { name })
  await expect(card).toContainText('1 integrante')
  await expect(card.getByRole('link', { name: 'Rocío Quispe' })).toBeVisible()

  await card.getByRole('button', { name: 'Editar' }).click()
  await page.getByRole('button', { name: 'Quitar' }).click()
  await page.getByRole('button', { name: 'Sí, quitar el equipo' }).click()
  await expect(page.getByRole('region', { name })).toHaveCount(0)
})
