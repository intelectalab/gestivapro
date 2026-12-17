import { expect, test, type Page } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/**
 * S47 (IAJ-01, KIT-04, KIT-05) · La IA del programador se marca con casillas y el avance del kit de la demostración (CRM,
 * kit de muestra) muestra el % hecho, cada historia con su evidencia y el informe en Excel y PDF. Solo lectura: no cambia
 * los datos de demostración (correr, «De acuerdo» y la exclusión se prueban en el backend, KitProgressTest).
 */
test.skip(({ isMobile }) => isMobile, 'el análisis con IA se prueba en escritorio; el celular se revisa con capturas')

const statusOf = (page: Page, url: string) => page.evaluate((u) => fetch(u, { credentials: 'include' }).then((r) => r.status), url)

test('avance del kit: % hecho, historias con evidencia, informe y pendientes', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/proyectos/CRM/verificacion-ia?tab=kit')
  await expect(page.getByRole('heading', { name: 'Avance del kit' }).first()).toBeVisible({ timeout: 20000 })
  await page.getByRole('button', { name: 'Ver resultado' }).first().click()
  await expect(page.getByLabel('40 % de las historias hechas')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('.kit-missing').filter({ hasText: 'No se ve el registro de runners con su token' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Copiar pendientes para el programador' })).toBeVisible()
  await page.getByRole('group', { name: 'Filtrar historias' }).getByRole('button', { name: 'No hechas' }).click()
  await expect(page.locator('.vf-item')).toHaveCount(3)

  const href = await page.getByRole('link', { name: 'Descargar Excel' }).getAttribute('href')
  expect(await statusOf(page, href!)).toBe(200)
  expect(await statusOf(page, href!.replace('.xlsx', '.pdf'))).toBe(200)
})

test('la política de entregas marca con casillas la IA del programador', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/proyectos/CRM/entregas?ia=anthropic')
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByText('Con qué IA programa el equipo')).toBeVisible({ timeout: 20000 })
  await expect(dialog.getByLabel('Anthropic (Claude)')).toBeVisible()
  await expect(dialog.getByRole('button', { name: 'Agregar Anthropic (Claude)' })).toBeVisible()
  await dialog.getByRole('button', { name: 'Cerrar' }).click()
})
