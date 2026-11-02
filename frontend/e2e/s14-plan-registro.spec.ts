import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

test('la administradora de Andina ve su plan Profesional, el uso y sus facturas con PDF', async ({ page, isMobile }) => {
  await login(page, PEOPLE.adminAndina)
  await page.goto('/plan-y-pagos')
  await expect(page.getByRole('heading', { name: 'Profesional', level: 2 })).toBeVisible({ timeout: 20000 })
  await expect(page.locator('.billing-current')).toContainText('Activo')
  await expect(page.locator('.billing-current')).toContainText('Pagado hasta el')
  await expect(page.getByRole('progressbar', { name: 'Usuarios' })).toBeVisible()
  await expect(page.getByText('Al 100 % solo se bloquea crear lo nuevo; lo existente sigue funcionando.')).toBeVisible()

  const payments = page.locator('.billing-payments')
  await expect(payments).toContainText(/F[0-9]{3}-00000232/)
  await expect(payments).toContainText(/F[0-9]{3}-00000231/)
  await expect(payments.getByText('Aceptado').first()).toBeVisible()
  const pdf = payments.getByRole('link', { name: 'PDF' }).first()
  await expect(pdf).toHaveAttribute('href', /\/api\/plan\/comprobantes\/\d+\/pdf$/)
  // Como el clic del navegador: la sesión se reconoce por el origen de la página (Sanctum).
  const res = await page.request.get((await pdf.getAttribute('href')) ?? '', { headers: { Referer: page.url() } })
  expect(res.status()).toBe(200)
  expect(res.headers()['content-type']).toContain('application/pdf')

  // La ventana de pago ofrece las tres formas; sin pasarela configurada, solo la transferencia está disponible.
  if (!isMobile) {
    await page.locator('.billing-offer', { hasText: 'Empresa' }).getByRole('button', { name: 'Elegir' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText('Cobro automático con Mercado Pago')).toBeVisible()
    await expect(dialog.getByText('Pagar este periodo con Mercado Pago')).toBeVisible()
    await expect(dialog.getByText('Transferencia bancaria')).toBeVisible()
    await expect(dialog.getByText(/Factura \(RUC 20601847834\)/)).toBeVisible()
    await expect(dialog.getByText(/TaskFlow nunca ve los datos de la tarjeta/)).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancelar' }).click()
    await expect(dialog).toBeHidden()
  }
  // Sin desplazamiento lateral.
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
})

test('un usuario de GSC (organización interna) no tiene Plan y pagos en el menú', async ({ page, isMobile }) => {
  test.skip(isMobile, 'el menú se revisa en escritorio')
  await login(page, 'carla@gsc.test')
  await expect(page.locator('#tf-menu')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('#tf-menu').getByText('Plan y pagos')).toHaveCount(0)
})

test('el registro público está cerrado en la demostración', async ({ page }) => {
  await page.goto('/registro')
  await expect(page.getByText(/El registro todavía no está abierto/)).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Ingresar' })).toBeVisible()
  await page.goto('/ingresar')
  await expect(page.getByRole('heading', { name: 'Ingresar' })).toBeVisible()
  await expect(page.getByText('¿Tu empresa todavía no tiene cuenta? Prueba gratis')).toHaveCount(0)
})

test('un enlace de confirmación incompleto explica qué hacer', async ({ page }) => {
  await page.goto('/registro/confirmar?token=abc')
  await expect(page.getByText(/El enlace no está completo/)).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Volver al registro' })).toBeVisible()
})
