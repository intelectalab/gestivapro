import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { expect, test, type Page } from '@playwright/test'
import { currentStep, totp } from '../scripts/demo.mjs'
import { login, PEOPLE } from './helpers'

/**
 * S46 (OPI-01) · Modo interno: el superadministrador lo enciende con su segundo factor; el menú ya no tiene enlaces
 * comerciales y una petición directa a las direcciones de cobros responde 404. Al final se deja en SaaS desde la
 * consola, aunque la prueba falle, para no afectar a las demás.
 */
test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la plataforma se prueba en escritorio; el celular se revisa con capturas')

const backToSaas = () => execFileSync('php', ['artisan', 'tfa:modo-plataforma', 'saas'], { cwd: resolve(process.cwd(), '../backend'), stdio: 'pipe' })

/** Pide una dirección de la API desde la página, con la sesión de la persona (como lo haría la aplicación). */
const statusOf = (page: Page, url: string) => page.evaluate((u) => fetch(u, { credentials: 'include', headers: { Accept: 'application/json' } }).then((r) => r.status), url)

test.afterAll(() => {
  backToSaas()
})

test('modo interno: sin enlaces comerciales y las direcciones de cobros responden 404', async ({ page, browser }) => {
  await login(page, PEOPLE.superadmin)
  await page.goto('/plataforma/general')
  await expect(page.getByRole('heading', { level: 1, name: 'General' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Negocio y planes' })).toBeVisible()

  await page.getByRole('button', { name: 'Pasar a uso interno' }).click()
  const dialog = page.getByRole('dialog')
  // El código del siguiente periodo: el del ingreso ya se usó.
  await dialog.getByLabel('Código de tu app autenticadora').fill(totp(currentStep() + 1))
  await dialog.getByRole('button', { name: 'Confirmar' }).click()
  await expect(page.getByText(/la instalación quedó en uso interno/)).toBeVisible()

  // Las pestañas comerciales desaparecen sin recargar.
  const tabs = page.getByRole('navigation', { name: 'Secciones de la plataforma' })
  await expect(tabs.getByRole('link', { name: 'Negocio y planes' })).toHaveCount(0)
  await expect(tabs.getByRole('link', { name: 'Cobros y facturación' })).toHaveCount(0)
  expect(await statusOf(page, '/api/plataforma/cobros')).toBe(404)
  expect(await statusOf(page, '/api/plataforma/negocio')).toBe(404)
  expect(await statusOf(page, '/api/registro')).toBe(404)

  // La administradora de una organización SaaS ya no tiene «Plan y pagos».
  const other = await browser.newPage()
  await login(other, PEOPLE.adminAndina)
  await expect(other.locator('#tf-menu').getByText('Mi trabajo')).toBeVisible({ timeout: 20000 })
  await expect(other.locator('#tf-menu').getByText('Plan y pagos')).toHaveCount(0)
  expect(await statusOf(other, '/api/plan')).toBe(404)
  await other.close()
})
