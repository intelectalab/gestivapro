import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'la plataforma se prueba en escritorio; el celular se revisa con capturas')

// No se guarda nada ni se envía a un servidor real: solo se ve la pantalla, se llena con Elastic Email y se cancela.
test('correo de la plataforma: se usa el del .env, se llena con Elastic Email y guardar pide el segundo factor', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/correo')
  await expect(page.getByRole('heading', { level: 1, name: 'Correo' })).toBeVisible()
  await expect(page.getByText(/Se usa el del archivo \.env del servidor/)).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(/Último envío correcto/)).toBeVisible()

  const card = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Servidor de correo (SMTP)' }) })
  await expect(card.getByLabel('Clave')).toHaveAttribute('type', 'password')
  await card.getByRole('button', { name: 'Llenar con Elastic Email' }).click()
  await expect(card.getByLabel('Servidor')).toHaveValue('smtp.elasticemail.com')
  await expect(card.getByLabel('Puerto')).toHaveValue('2525')

  await card.getByRole('button', { name: 'Probar y guardar' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByText('El correo de la plataforma solo se cambia con el segundo factor. El cambio queda en la bitácora sin la clave.')).toBeVisible()
  await dialog.getByRole('button', { name: 'Cancelar' }).click()
  await expect(dialog).toBeHidden()
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
})

test('la organización ve qué significa cada forma de envío', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/correo')
  await expect(page.getByText('Los correos salen desde la dirección de la plataforma con el nombre de tu organización. No hay que configurar nada.')).toBeVisible({ timeout: 20000 })
  await page.getByLabel('Envío').selectOption('log')
  await expect(page.getByText(/No se envía ningún correo/)).toBeVisible()
})
