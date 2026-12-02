import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'la configuración de IA se prueba en escritorio; el celular se revisa con capturas')

// S42: más proveedores, selector de modelo con precio y aviso de consumo, «Otras IA» y el supervisor de pull requests.
test('el administrador elige proveedor y modelo de otra IA y ve cuánto consume', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/asistente-ia')
  await expect(page.getByRole('heading', { name: 'Otras IA', exact: true })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('heading', { name: 'Otras IA en el supervisor de pull requests' })).toBeVisible()

  await page.getByRole('button', { name: 'Agregar otra IA' }).click()
  const modal = page.getByRole('dialog', { name: 'Agregar otra IA' })
  await expect(modal).toBeVisible()
  await modal.getByRole('combobox', { name: /^Proveedor/ }).selectOption('deepseek')
  await expect(modal.getByText('https://api.deepseek.com')).toBeVisible()
  await expect(modal.getByRole('option', { name: /DeepSeek V4 Pro · US\$/ })).toHaveCount(1)
  await expect(modal.getByText('Cuánto consume (estimado)')).toBeVisible()
  await expect(modal.getByLabel('Precio de entrada (US$ por millón de tokens)')).not.toHaveValue('')
  await expect(modal.getByRole('button', { name: 'Probar conexión' })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('otras-ia.png'), fullPage: true })
  await page.keyboard.press('Escape')
})
