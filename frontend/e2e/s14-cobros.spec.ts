import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'la plataforma se prueba en escritorio; el celular se revisa con capturas')

// No se guardan claves ni se cambia nada: solo se ve la pantalla y se prueba la conexión sin clave.
test('cobros y facturación: Mercado Pago y facturación electrónica apagados, dirección de avisos y prueba sin clave', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/cobros')
  await expect(page.getByRole('heading', { level: 1, name: 'Cobros y facturación' })).toBeVisible()
  await expect(page.getByText('Pagos en línea: apagados')).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('Facturación electrónica: apagada')).toBeVisible()

  const mp = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Mercado Pago (pagos en línea)' }) })
  await expect(mp.getByRole('switch', { name: 'Activar pagos en línea' })).not.toBeChecked()
  await expect(mp.getByLabel('Access Token')).toHaveAttribute('type', 'password')
  await expect(mp.getByText('Se guarda cifrada y nunca se vuelve a mostrar.').first()).toBeVisible()
  await expect(mp.getByText(/\/api\/pagos\/mercadopago\/aviso/)).toBeVisible()
  await mp.getByRole('button', { name: 'Probar conexión' }).click()
  await expect(page.getByText('Primero pega el Access Token.')).toBeVisible()

  const mifact = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Facturación electrónica (Mifact · SUNAT)' }) })
  await expect(mifact.getByText(/Apagada de fábrica/)).toBeVisible()
  await expect(mifact.getByRole('switch', { name: 'Activar facturación electrónica' })).not.toBeChecked()
  await expect(mifact.getByLabel('Facturas', { exact: true })).toHaveValue('F001')

  // Guardar pide el código del segundo factor (se cancela sin guardar).
  await mifact.getByRole('button', { name: 'Guardar' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByLabel('Código de tu app autenticadora')).toBeVisible()
  await dialog.getByRole('button', { name: 'Cancelar' }).click()
  await expect(dialog).toBeHidden()
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
})
