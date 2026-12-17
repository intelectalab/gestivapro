import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'el registro de activos se prueba en escritorio; el celular se revisa con capturas')

// D-SRV-1 a D-SRV-7: un servidor se registra con su nombre o IP, se revisa desde fuera (intensidad) y desde dentro (script).
test('la líder registra un servidor, ve su intensidad y baja el script para revisarlo desde dentro', async ({ page }) => {
  const host = `e2e-${Date.now()}.pagos-pcl.pe`
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/activos')
  await page.getByRole('button', { name: '+ Nuevo activo' }).click()
  const modal = page.getByRole('dialog')
  await modal.getByRole('combobox', { name: /^Tipo/ }).selectOption('servidor')
  await expect(modal.getByText('Los servidores internos solo se revisan desde dentro', { exact: false })).toBeVisible()
  await modal.getByLabel('Nombre o IP pública del servidor').fill(`https://${host}`)
  await modal.getByRole('button', { name: /Guardar|Registrar/ }).click()
  await expect(modal.getByText('sin https:// ni puerto', { exact: false })).toBeVisible()
  await modal.getByLabel('Nombre o IP pública del servidor').fill(host)
  await modal.getByRole('button', { name: /Guardar|Registrar/ }).click()
  await expect(page.getByText('Servidor registrado', { exact: false })).toBeVisible()

  const row = page.getByRole('row', { name: new RegExp(host.replaceAll('.', '\\.')) })
  await expect(row.getByText('No se revisa desde fuera')).toBeVisible()
  await expect(row.getByRole('button', { name: 'Subir carta' })).toBeVisible()
  await expect(row.getByRole('button', { name: 'Verificar servidor' })).toBeVisible()

  // Script del servidor: se baja con el número del activo y sin ningún token escrito.
  await row.getByRole('button', { name: 'Script del servidor' }).click()
  const script = page.getByRole('dialog', { name: /Revisar desde dentro/ })
  await expect(script.getByText('Lynis', { exact: false }).first()).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('servidor-script.png'), fullPage: false })
  const [download] = await Promise.all([page.waitForEvent('download'), script.getByRole('link', { name: 'Bajar el script' }).click()])
  expect(download.suggestedFilename()).toMatch(/^gestivapro-servidor-\d+\.sh$/)
  const text = readFileSync(await download.path(), 'utf8')
  expect(text).toContain('lynis audit system')
  expect(text).not.toMatch(/tfc_[0-9a-f]{8}/)
  await script.getByRole('button', { name: 'Cerrar' }).click()

  // Perfil: intensidad suave de fábrica; la completa avisa que pide la política.
  await row.getByRole('link', { name: 'Perfil' }).click()
  const intensity = page.getByLabel('Intensidad')
  await expect(intensity).toHaveValue('pasivo')
  await expect(intensity.locator('option[value="activo"]')).toHaveText(/pide la política de pruebas activas/)
  await expect(page.getByText('naabu · puertos abiertos desde internet', { exact: false })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('servidor-perfil.png'), fullPage: false })

  // Limpieza: se retira el servidor de prueba.
  await page.goto('/proyectos/PCL/seguridad/activos')
  page.once('dialog', (d) => void d.accept())
  await page.getByRole('row', { name: new RegExp(host.replaceAll('.', '\\.')) }).getByRole('button', { name: 'Retirar' }).click()
  await expect(page.getByText('retir', { exact: false }).first()).toBeVisible()
})
