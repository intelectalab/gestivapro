import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la planificación se prueba en escritorio; el celular se revisa con capturas')

test('la líder ve la hoja de ruta, los objetivos con su avance calculado y los portafolios', async ({ page }) => {
  await login(page, 'carla@gsc.test')

  await page.goto('/hoja-de-ruta')
  await expect(page.getByRole('heading', { name: 'Hoja de ruta' })).toBeVisible()
  const v24 = page.getByRole('link', { name: /^v2\.4 · / })
  await expect(v24).toBeVisible()
  await v24.click()
  await expect(page).toHaveURL(/\/proyectos\/PCL\/entrega\?version_id=\d+/)

  await page.goto('/objetivos')
  const obj = page.getByRole('region', { name: 'Entregar sin observaciones de seguridad' })
  await expect(obj).toContainText('Se calcula solo')
  await expect(obj.getByRole('progressbar', { name: 'Versiones con el Estándar mínimo en verde' })).toBeVisible()
  await expect(obj.locator('.pl-kr-pct').first()).toHaveText(/^\d+%$/)

  // Actualiza un resultado manual y lo deja como estaba.
  const pilot = page.getByRole('region', { name: 'Lanzar Sello de Software a clientes' })
  const input = pilot.getByLabel('Valor de Piloto con 3 clientes')
  const before = await input.inputValue()
  await input.fill('2')
  await pilot.getByRole('button', { name: 'Actualizar' }).first().click()
  await expect(page.getByText('Avance guardado.')).toBeVisible()
  await expect(pilot).toContainText('2 de 3 clientes')
  await input.fill(before)
  await pilot.getByRole('button', { name: 'Actualizar' }).first().click()
  await expect(pilot).toContainText(`${before} de 3 clientes`)

  await page.goto('/portafolios')
  const saas = page.getByRole('region', { name: 'SaaS propios' })
  await expect(saas).toContainText('% de avance')
  await saas.getByRole('button', { name: 'Ver proyectos' }).click()
  await expect(saas.getByRole('link', { name: 'CRM - Saas' })).toBeVisible()

  await page.goto('/carga-de-trabajo')
  await expect(page.getByRole('progressbar', { name: 'Carga de Luis Paredes' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Cambiar capacidad de Luis Paredes' })).toHaveCount(0) // la capacidad la cambia el Administrador
})

test('el desarrollador registra una hora en Tiempo y la borra', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/tiempo')
  await expect(page.getByRole('heading', { name: 'Mis horas' })).toBeVisible()
  const form = page.getByRole('form', { name: 'Registrar horas' })
  await form.getByLabel('Proyecto').selectOption({ label: 'Portal de Pagos PCL' })
  await form.getByLabel('Número de incidencia (opcional)').fill('87')
  await form.getByLabel('Horas').fill('1')
  const note = `Prueba e2e ${Date.now()}`
  await form.getByLabel('Nota').fill(note)
  await form.getByRole('button', { name: 'Registrar' }).click()
  await expect(page.getByText('Horas registradas.')).toBeVisible()
  const row = page.getByRole('row', { name: new RegExp(note) })
  await expect(row).toContainText('PCL-87')

  await row.getByRole('button', { name: 'Corregir' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Sí, borrar' }).click()
  await expect(page.getByText('Registro borrado.')).toBeVisible()
  await expect(page.getByRole('row', { name: new RegExp(note) })).toHaveCount(0)
})
