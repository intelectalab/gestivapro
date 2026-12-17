import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/**
 * S48 (CAR-01, AYU-01, AYU-03, IAJ-03) · Cartera con el proyecto de más riesgo arriba, recuadro en el Dashboard, panel
 * «Consultas» (artículos sin IA y preguntar a una persona) y consumo de IA por proyecto. La ayuda con IA, la bandeja y
 * el tope por proyecto se prueban en el backend (HelpQueriesTest, KitProgressTest).
 */
test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio; el celular se revisa con capturas')

test('cartera: el de más riesgo arriba, el avance del kit y el recuadro del Dashboard', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/cartera')
  const table = page.getByRole('table', { name: 'Cartera de proyectos' })
  await expect(table).toBeVisible({ timeout: 20000 })
  const rows = table.getByRole('row')
  await expect(rows.nth(1)).toContainText('PCL')
  await expect(rows.filter({ hasText: 'CRM' })).toContainText('40 %')
  await expect(rows.filter({ hasText: 'NATIONAL EDUCA' }).first()).toContainText('Sin kit')
  await page.getByLabel('Buscar proyecto').fill('crm')
  await expect(table.getByRole('row')).toHaveCount(2)
  await page.goto('/')
  await expect(page.getByText('Cartera: los de más riesgo')).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Ver la cartera completa' })).toHaveAttribute('href', '/cartera')
})

test('consultas: artículos sin IA y la pregunta a una persona llega a «Mis consultas»', async ({ page }) => {
  await login(page, PEOPLE.dev)
  await page.goto('/')
  await page.getByRole('button', { name: 'Consultas' }).click()
  await page.getByLabel('Tu consulta').fill('¿Cómo importo un kit?')
  await page.getByRole('button', { name: 'Buscar en la ayuda' }).click()
  await expect(page.getByRole('link', { name: 'Importar el backlog de un kit' })).toBeVisible()
  await page.getByRole('button', { name: 'Preguntar a una persona' }).click()
  const subject = `¿Cómo importo un kit? (prueba ${Date.now()})`
  await page.getByLabel(/Tu consulta para una persona/).fill(subject)
  await page.getByRole('button', { name: 'Enviar' }).click()
  await expect(page.getByText(/Consulta enviada/)).toBeVisible()
  await page.getByRole('link', { name: 'Ver la consulta' }).click()
  await expect(page.getByRole('heading', { name: subject })).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('Pendiente').first()).toBeVisible()
})

test('configuración: consumo de IA por proyecto con su tope', async ({ page }) => {
  await login(page, PEOPLE.superadmin)
  await page.goto('/configuracion/asistente-ia')
  await expect(page.getByRole('heading', { name: 'Consumo por proyecto' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByLabel('Tope propio de PCL')).toBeVisible()
})
