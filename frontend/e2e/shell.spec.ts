import { expect, test } from '@playwright/test'

test('el inicio muestra el armazón con el diseño del prototipo', async ({ page }) => {
  await page.goto('/')

  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
  await expect(page.getByRole('link', { name: /Entregas/ })).toContainText('NUEVO')
  await expect(page.locator('.tf-side')).toHaveCSS('background-image', /rgb\(10, 58, 115\)/)
})

test('una opción del menú que aún no existe dice en qué sprint llega', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('link', { name: 'Proyectos', exact: true }).click()

  await expect(page.getByText('Llega en el sprint S2')).toBeVisible()
})

test('la página no se desplaza a los lados', async ({ page }) => {
  await page.goto('/componentes')

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(0)
})

test('la API responde con cabeceras de seguridad', async ({ request }) => {
  const response = await request.get('/api/apariencia')

  expect(response.status()).toBe(200)
  expect(response.headers()['x-frame-options']).toBe('DENY')
  expect(response.headers()['x-content-type-options']).toBe('nosniff')
  expect((await response.json()).data.labels).toEqual({})
})
