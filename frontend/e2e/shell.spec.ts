import { expect, test } from '@playwright/test'

test('sin sesión, cualquier página lleva a ingresar', async ({ page }) => {
  await page.goto('/configuracion/usuarios')

  await expect(page).toHaveURL(/\/ingresar$/)
  await expect(page.getByRole('heading', { name: 'Ingresar' })).toBeVisible()
})

test('la pantalla de ingreso no se desplaza a los lados', async ({ page }) => {
  await page.goto('/ingresar')

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(0)
})

test('un ingreso fallido no dice si el correo existe', async ({ page }) => {
  await page.goto('/ingresar')
  await page.getByLabel('Correo').fill(`nadie-${Date.now()}@ejemplo.test`)
  await page.getByLabel('Contraseña').fill('no-es-la-clave')
  await page.getByRole('button', { name: 'Ingresar' }).click()

  await expect(page.getByRole('alert')).toHaveText('El correo o la contraseña no son correctos.')
})

test('la API responde con cabeceras de seguridad', async ({ request }) => {
  const response = await request.get('/api/apariencia')

  expect(response.status()).toBe(200)
  expect(response.headers()['x-frame-options']).toBe('DENY')
  expect(response.headers()['x-content-type-options']).toBe('nosniff')
})
