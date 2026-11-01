import { expect, test, type Page } from '@playwright/test'
import { login, PEOPLE } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'búsqueda, filtros y papelera se prueban en escritorio; el celular se revisa con capturas')

/** Pedido a la API con la sesión del navegador (Sanctum pide Origin/Referer). */
async function apiCall(page: Page, method: 'get' | 'post' | 'delete', path: string) {
  const origin = new URL(page.url()).origin
  const xsrf = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '')
  const res = await page.request.fetch(`${origin}/api${path}`, { method, headers: { Accept: 'application/json', Origin: origin, Referer: `${origin}/`, 'X-XSRF-TOKEN': xsrf } })
  return { status: res.status(), body: res.status() === 204 ? null : await res.json() }
}

test('Ctrl K busca en lo que la persona ve, sin importar las tildes', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.keyboard.press('Control+k')
  const box = page.getByRole('combobox', { name: /Buscar en proyectos/ })
  await expect(box).toBeFocused()
  await box.fill('pagos')
  const list = page.getByRole('listbox', { name: 'Resultados' })
  await expect(list.getByRole('option', { name: /Portal de Pagos PCL/ }).first()).toBeVisible()
  await expect(list.getByRole('option', { name: /PCL-87/ }).first()).toBeVisible()

  // Sin tilde encuentra «búsqueda».
  await box.fill('busqueda')
  await expect(list.getByRole('option', { name: /búsqueda/i }).first()).toBeVisible()

  // Flechas + Enter abren el resultado elegido; Esc cierra.
  await box.fill('PCL-87')
  await expect(list.getByRole('option', { name: /PCL-87 · Parametrizar/ })).toBeVisible()
  await box.press('Enter')
  await expect(page).toHaveURL(/\/proyectos\/PCL\/incidencias\/87$/)
  await page.keyboard.press('Control+k')
  await page.keyboard.press('Escape')
  await expect(page.getByRole('dialog', { name: 'Buscar' })).toHaveCount(0)

  // «Ver todos los resultados» lleva a la página Búsqueda.
  await page.getByRole('button', { name: 'Buscar (Ctrl K)' }).click()
  await page.getByRole('combobox', { name: /Buscar en proyectos/ }).fill('pagos')
  await page.getByRole('option', { name: /Ver todos los resultados/ }).click()
  await expect(page).toHaveURL(/\/buscar\?q=pagos$/)
  await expect(page.getByRole('cell', { name: 'Portal de Pagos PCL' }).first()).toBeVisible()
})

test('los hallazgos solo aparecen para quien ve la seguridad; otra organización no ve nada', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  const mine = await apiCall(page, 'get', '/buscar?q=consulta')
  expect(mine.body.data.results.some((r: { type: string }) => r.type === 'hallazgo')).toBe(true)

  await page.context().clearCookies()
  await login(page, PEOPLE.adminAndina)
  const other = await apiCall(page, 'get', '/buscar?q=consulta')
  expect(other.status).toBe(200)
  expect(other.body.data.results).toEqual([])
  await page.goto('/buscar?q=pagos')
  await expect(page.getByText('Sin resultados.')).toBeVisible({ timeout: 30_000 }) // el servidor compartido puede tardar
})

test('Filtros aplica el filtro compartido «Vencen esta semana»', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/filtros')
  await page.getByRole('button', { name: /Vencen esta semana/ }).click()
  await expect(page).toHaveURL(/due=semana/)
  await expect(page.getByLabel('Vence')).toHaveValue('semana')
  await expect(page.getByRole('region', { name: 'Incidencias' }).locator('tbody tr').first()).toBeVisible()
  await page.getByLabel('Prioridad').selectOption('critica')
  await expect(page).toHaveURL(/priority=critica/)
})

test('la papelera restaura «Pruebas de carga v0»', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/papelera')
  await expect(page.getByText('Lo eliminado se puede restaurar durante 30 días.')).toBeVisible()
  const row = page.getByRole('row').filter({ hasText: 'Pruebas de carga v0' })
  await expect(row).toContainText(/Luis Paredes|Carla Mendoza/) // quien la mandó a la papelera (la demo: Luis; tras una corrida de esta prueba: Carla)
  await row.getByRole('button', { name: /Restaurar/ }).click()
  await expect(page.getByText(/volvió a su lugar/)).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'Pruebas de carga v0' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Vaciar papelera' })).toHaveCount(0) // solo el Administrador

  // Se deja la demostración como estaba: vuelve a la papelera.
  const found = await apiCall(page, 'get', '/filtros/incidencias?q=Pruebas%20de%20carga&state=todas')
  const number = found.body.data.rows.find((r: { title: string }) => r.title === 'Pruebas de carga v0').number
  expect((await apiCall(page, 'delete', `/proyectos/PCL/incidencias/${number}`)).status).toBe(200)
})
