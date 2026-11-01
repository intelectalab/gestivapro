import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/** En el celular el menú está plegado: se abre para revisar sus opciones. */
async function openMenu(page: Page, isMobile: boolean) {
  if (isMobile) await page.getByRole('button', { name: 'Abrir menú' }).click()
}

// Las pruebas con sesión van en serie: comparten las personas de demostración y sus códigos 2FA.
test.describe.configure({ mode: 'serial' })

test('el superadministrador ingresa con segundo factor y ve la Plataforma', async ({ page, isMobile }) => {
  await login(page, PEOPLE.superadmin)
  await openMenu(page, isMobile)

  await expect(page.getByRole('link', { name: 'Plataforma', exact: true })).toHaveCount(1)
  await page.goto('/plataforma')
  await expect(page.getByRole('heading', { level: 1, name: 'Organizaciones' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'GRUPO DE SOLUCIONES CREATIVAS' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Comercial Andina SAC' })).toBeVisible()
})

test('un usuario común no ve Configuración ni Plataforma', async ({ page, isMobile }) => {
  await login(page, PEOPLE.usuario)
  await openMenu(page, isMobile)

  await expect(page.getByRole('link', { name: 'Mi trabajo' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Configuración', exact: true })).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Plataforma', exact: true })).toHaveCount(0)

  // Aunque escriba la dirección, la API lo rechaza.
  const status = await page.evaluate(async () => (await fetch('/api/org/usuarios', { headers: { Accept: 'application/json' } })).status)
  expect(status).toBe(403)
})

test('cada organización ve su propia marca', async ({ page, isMobile }) => {
  await login(page, PEOPLE.adminAndina)
  await openMenu(page, isMobile)

  await expect(page.getByRole('link', { name: 'Inicio de Andina Proyectos' })).toHaveCount(1)
  const brand = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--brand').trim())
  expect(brand.toLowerCase()).toBe('#1d6b3a')
})

test('el administrador ve la matriz de roles en dos niveles', async ({ page }) => {
  await login(page, PEOPLE.superadmin)
  await page.goto('/configuracion/roles')

  await expect(page.getByRole('heading', { name: 'Roles de proyecto' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Roles de la organización' })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: /Revisor de auditoría/ })).toBeVisible()
})

test('en el celular el menú se abre con un botón', async ({ page, isMobile }) => {
  test.skip(!isMobile, 'solo en celular')
  await login(page, PEOPLE.usuario)

  await expect(page.getByRole('link', { name: 'Mi trabajo' })).toBeHidden()
  await page.getByRole('button', { name: 'Abrir menú' }).click()
  await expect(page.getByRole('link', { name: 'Mi trabajo' })).toBeVisible()
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(0)
})
