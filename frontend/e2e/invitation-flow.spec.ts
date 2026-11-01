import { createHmac } from 'node:crypto'
import { expect, test, type APIRequestContext } from '@playwright/test'
import { login, PEOPLE } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el flujo completo se prueba una vez, en escritorio')

const email = `nuevo-${Date.now()}@gsc.test`
const password = `Laguna-de-Paca-${Date.now() % 10_000}!`

/** Busca en Mailpit (buzón de pruebas) el último correo enviado a la dirección. */
async function lastMail(request: APIRequestContext, to: string): Promise<string> {
  for (let i = 0; i < 20; i++) {
    const list = await (await request.get(`http://localhost:8025/api/v1/search?query=${encodeURIComponent(`to:"${to}"`)}`)).json()
    if (list.messages?.length) {
      const msg = await (await request.get(`http://localhost:8025/api/v1/message/${list.messages[0].ID}`)).json()
      return msg.HTML as string
    }
    await new Promise((r) => setTimeout(r, 500))
  }
  throw new Error(`No llegó el correo a ${to}`)
}

function totpFrom(secret: string): string {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
  let bits = ''
  for (const c of secret.replace(/\s/g, '')) bits += alphabet.indexOf(c).toString(2).padStart(5, '0')
  const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((b) => parseInt(b, 2)))
  const msg = Buffer.alloc(8)
  msg.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)))
  const h = createHmac('sha1', key).update(msg).digest()
  const o = h[19] & 0x0f
  return String((((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3]) % 1_000_000).padStart(6, '0')
}

test('invitar, aceptar, ingresar, activar el segundo factor y cambiar el tema', async ({ page, request, browser }) => {
  // Puede esperar hasta dos códigos 2FA nuevos (30 s cada uno) si otra prueba acaba de usar el actual.
  test.setTimeout(180_000)
  // 1. El administrador invita
  await login(page, PEOPLE.superadmin)
  await page.goto('/configuracion/usuarios')
  await page.getByRole('button', { name: '+ Invitar usuario' }).click()
  await page.getByRole('dialog').getByLabel('Correo').fill(email)
  await page.getByRole('button', { name: 'Enviar invitación' }).click()
  await expect(page.getByText(`Invitación enviada a ${email}.`)).toBeVisible()
  await expect(page.getByRole('cell', { name: email })).toBeVisible()

  // 2. La persona abre el enlace del correo y crea su cuenta
  const html = await lastMail(request, email)
  const link = html.match(/href="([^"]*\/invitacion\/[A-Za-z0-9]{48})"/)?.[1]
  expect(link).toBeTruthy()
  const guest = await browser.newPage()
  await guest.goto(link!.replace(/^https?:\/\/[^/]+/, ''))
  await expect(guest.getByText('te invitó a')).toBeVisible()
  await guest.getByLabel('Nombre').fill('Nadia Flores')
  await guest.getByLabel('Contraseña', { exact: true }).fill(password)
  await guest.getByLabel('Repetir contraseña').fill(password)
  await guest.getByRole('button', { name: 'Crear cuenta y unirme' }).click()
  await expect(guest.getByText(/ya eres parte de/)).toBeVisible()

  // El mismo enlace ya no sirve
  await guest.goto(link!.replace(/^https?:\/\/[^/]+/, ''))
  await expect(guest.getByText(/ya se usó o venció/)).toBeVisible()

  // 3. Ingresa (sin segundo factor todavía: su rol no lo exige)
  await guest.goto('/ingresar')
  await guest.getByLabel('Correo').fill(email)
  await guest.getByLabel('Contraseña').fill(password)
  await guest.getByRole('button', { name: 'Ingresar' }).click()
  await expect(guest.getByRole('heading', { name: 'Hola, Nadia' })).toBeVisible()

  // 4. Activa el segundo factor escaneando el código (aquí, leyendo la clave escrita)
  await guest.goto('/mi-cuenta/segundo-factor')
  await guest.getByRole('button', { name: 'Activar segundo factor' }).click()
  await expect(guest.getByRole('img', { name: 'Código QR para la app autenticadora' })).toBeVisible()
  const secret = (await guest.locator('code').textContent()) ?? ''
  await guest.getByLabel('Código de 6 dígitos').fill(totpFrom(secret))
  await guest.getByRole('button', { name: 'Activar' }).click()
  await expect(guest.getByText('Segundo factor activo.')).toBeVisible()
  await expect(guest.locator('.codes span')).toHaveCount(8)

  // 5. Cambia a modo oscuro
  await guest.goto('/mi-cuenta')
  await guest.getByLabel('Tema').selectOption('oscuro')
  await guest.getByRole('button', { name: 'Guardar', exact: true }).click()
  await expect(guest.getByText('Datos guardados.')).toBeVisible()
  await guest.reload()
  await expect(guest.locator('html')).toHaveAttribute('data-theme', 'dark')

  // 6. La bitácora registró la invitación
  await page.goto('/configuracion/auditoria')
  await expect(page.getByRole('cell', { name: `Invitó a ${email} como Usuario` })).toBeVisible()
  await guest.close()
})
