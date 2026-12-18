import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { login } from './helpers'
import { currentStep, totp } from '../scripts/demo.mjs'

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

// D-SSH: el acceso SSH se guarda con el código del segundo factor; probar la conexión pide la carta y la verificación.
test('la líder guarda el acceso SSH con su segundo factor y la consola muestra los comandos de un escaneo', async ({ page }) => {
  const host = `ssh-${Date.now()}.pagos-pcl.pe`
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/activos')
  await page.getByRole('button', { name: '+ Nuevo activo' }).click()
  const modal = page.getByRole('dialog')
  await modal.getByRole('combobox', { name: /^Tipo/ }).selectOption('servidor')
  await modal.getByLabel('Nombre o IP pública del servidor').fill(host)
  await modal.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Servidor registrado', { exact: false })).toBeVisible()

  const row = page.getByRole('row', { name: new RegExp(host.replaceAll('.', '\\.')) })
  await row.getByRole('button', { name: 'Acceso SSH' }).click()
  const ssh = page.getByRole('dialog', { name: /Acceso SSH/ })
  await expect(ssh.getByLabel('Usuario')).toHaveValue('gestivapro')
  await ssh.getByLabel('Usuario').fill('root')
  await ssh.getByLabel('Llave privada').fill('-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmU\n-----END OPENSSH PRIVATE KEY-----')
  await ssh.getByLabel('Código de tu app autenticadora').fill('000000')
  await ssh.getByRole('button', { name: 'Guardar acceso' }).click()
  await expect(ssh.getByText('No uses root', { exact: false })).toBeVisible()
  await ssh.getByLabel('Usuario').fill('gestivapro')
  await ssh.getByLabel('Código de tu app autenticadora').fill(totp(currentStep() + 1))
  await ssh.getByRole('button', { name: 'Guardar acceso' }).click()
  await expect(page.getByText('Acceso guardado y cifrado', { exact: false })).toBeVisible()

  // Sin carta ni verificación, «Probar conexión» lo dice.
  await row.getByRole('button', { name: /Acceso SSH · confirmar huella/ }).click()
  await expect(ssh.getByText('Acceso guardado: usuario gestivapro, puerto 22, con llave', { exact: false })).toBeVisible()
  await expect(ssh.getByText('b3BlbnNzaC1r')).toHaveCount(0)
  await ssh.getByRole('button', { name: 'Probar conexión' }).click()
  await expect(ssh.getByText('Falta la carta de autorización del dueño del servidor', { exact: false })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('servidor-ssh.png'), fullPage: false })
  await ssh.getByRole('button', { name: 'Cerrar' }).click()

  // Limpieza.
  page.once('dialog', (d) => void d.accept())
  await row.getByRole('button', { name: 'Retirar' }).click()

  // Consola de un escaneo terminado de la demo: comandos y respuestas, sin claves.
  await page.goto('/proyectos/PCL/seguridad/escaneos')
  await page.getByRole('button', { name: /Consola del escaneo/ }).first().click()
  const console_ = page.getByRole('dialog', { name: /Consola · escaneo/ })
  await expect(console_.getByText(/^(Terminado|Falló|Cancelado|En cola|Corriendo|Procesando)$/).first()).toBeVisible()
  const text = console_.getByLabel(/Consola del escaneo \d+/)
  await expect(text).not.toContainText('Cargando')
  await expect(text).toContainText(/\d\d:\d\d:\d\d /)
  await expect(console_.getByText('Las claves, contraseñas y llaves nunca se muestran', { exact: false })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('consola.png'), fullPage: false })
})

// D-CARTA: la casilla del Administrador para pedir (o no) la carta de autorización. No se guarda: la demo queda igual.
test('el administrador ve la casilla para pedir la carta de autorización', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/seguridad')
  const box = page.getByRole('checkbox', { name: /Pedir carta de autorización antes de revisar/ })
  await expect(box).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('igual hay que verificar el dominio o el servidor', { exact: false })).toBeVisible()
  await box.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('casilla-carta.png'), fullPage: false })
})

// Quien no tiene app autenticadora confirma con la contraseña de su cuenta. El servidor se prueba en ServerScanTest.
test('sin app autenticadora, el acceso SSH pide la contraseña de la cuenta', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.route('**/api/**', async (route) => {
    if (route.request().method() !== 'GET') return route.fallback()
    const response = await route.fetch()
    const text = await response.text()
    await route.fulfill({ response, body: text.replace('"mfa_enabled":true', '"mfa_enabled":false') })
  })
  let sent: Record<string, unknown> = {}
  await page.route('**/credenciales', async (route) => {
    sent = route.request().postDataJSON()
    await route.fulfill({ status: 422, json: { message: 'La contraseña de tu cuenta no es correcta.', errors: { account_password: ['La contraseña de tu cuenta no es correcta.'] } } })
  })
  const host = `sinapp-${Date.now()}.pagos-pcl.pe`
  await page.goto('/proyectos/PCL/seguridad/activos')
  await page.getByRole('button', { name: '+ Nuevo activo' }).click()
  const modal = page.getByRole('dialog')
  await modal.getByRole('combobox', { name: /^Tipo/ }).selectOption('servidor')
  await modal.getByLabel('Nombre o IP pública del servidor').fill(host)
  await modal.getByRole('button', { name: 'Guardar' }).click()
  const row = page.getByRole('row', { name: new RegExp(host.replaceAll('.', '\\.')) })
  await row.getByRole('button', { name: 'Acceso SSH' }).click()
  const ssh = page.getByRole('dialog', { name: /Acceso SSH/ })
  await expect(ssh.getByLabel('Código de tu app autenticadora')).toHaveCount(0)
  await ssh.getByLabel('Tu contraseña de GestivaPro').fill('una-equivocada')
  await ssh.getByRole('button', { name: 'Guardar acceso' }).click()
  await expect(ssh.getByText('La contraseña de tu cuenta no es correcta.').first()).toBeVisible()
  expect(sent.account_password).toBe('una-equivocada')
  expect(sent).not.toHaveProperty('code')
  await page.screenshot({ path: test.info().outputPath('ssh-sin-app.png') })
  await ssh.getByRole('button', { name: 'Cerrar' }).click()
  page.once('dialog', (d) => void d.accept())
  await row.getByRole('button', { name: 'Retirar' }).click()
})
