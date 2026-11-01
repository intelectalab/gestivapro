import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el flujo de proyectos se prueba en escritorio; el celular se revisa en shell y access')

// Clave distinta en cada ejecución (solo letras), para no chocar con proyectos anteriores.
const KEY = 'E' + Array.from({ length: 5 }, () => String.fromCharCode(65 + Math.floor(Math.random() * 26))).join('')

async function dragTo(page: Page, card: string, column: string) {
  const from = page.locator('.kb-card', { hasText: card })
  const to = page.locator('.kb-col', { has: page.locator('.kb-head', { hasText: column }) })
  const a = (await from.boundingBox())!
  const b = (await to.boundingBox())!
  await page.mouse.move(a.x + a.width / 2, a.y + 12)
  await page.mouse.down()
  await page.mouse.move(a.x + a.width / 2 + 10, a.y + 20, { steps: 4 })
  await page.mouse.move(b.x + b.width / 2, b.y + 60, { steps: 12 })
  await page.mouse.up()
}

test('la líder crea un proyecto, una incidencia y la mueve en el tablero respetando las reglas', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page, 'carla@gsc.test')

  // Nuevo proyecto desde la plantilla Kanban
  await page.goto('/proyectos')
  await page.getByRole('button', { name: '+ Nuevo proyecto' }).click()
  await page.getByRole('dialog').getByLabel('Nombre').fill(`Prueba ${KEY}`)
  await page.getByRole('dialog').getByLabel('Clave').fill(KEY)
  await page.getByRole('dialog').getByLabel('Plantilla').selectOption('kanban')
  await page.getByRole('button', { name: 'Crear proyecto' }).click()
  await expect(page).toHaveURL(new RegExp(`/proyectos/${KEY}/resumen$`))
  await expect(page.getByRole('heading', { name: 'Resumen' })).toBeVisible()

  // Nueva incidencia con un criterio de aceptación pendiente
  await page.getByRole('button', { name: '+ Nueva incidencia' }).click()
  await page.getByRole('dialog').getByLabel('Título').fill('Validar el formulario de pago')
  await page.getByRole('button', { name: 'Crear y abrir' }).click()
  await expect(page.getByRole('heading', { name: `${KEY}-1 · Validar el formulario de pago` })).toBeVisible()
  await page.getByLabel('Nuevo criterio de aceptación').fill('Rechaza montos negativos')
  // Desde S6 la ficha tiene otro «Agregar» (dependencias): se usa el del formulario de criterios.
  await page.locator('form').filter({ has: page.getByLabel('Nuevo criterio de aceptación') }).getByRole('button', { name: 'Agregar' }).click()
  await expect(page.getByText('Rechaza montos negativos')).toBeVisible()

  // Comentario con texto «peligroso»: se muestra como texto
  await page.getByLabel('Comentario').fill('<img src=x onerror=alert(1)> **revisado**')
  await page.getByRole('button', { name: 'Comentar' }).click()
  await expect(page.locator('.md strong', { hasText: 'revisado' })).toBeVisible()
  await expect(page.locator('.md img')).toHaveCount(0)

  // Tablero: arrastrar a «En progreso» funciona; a «Hecho» lo frena la regla de criterios
  await page.goto(`/proyectos/${KEY}/tablero`)
  await dragTo(page, 'Validar el formulario de pago', 'En progreso')
  await expect(page.getByText(`${KEY}-1 pasó a «En progreso».`)).toBeVisible()
  await dragTo(page, 'Validar el formulario de pago', 'Hecho')
  await expect(page.getByText('Marca todos los criterios de aceptación antes de pasarla a «Hecho».')).toBeVisible()
  await expect(page.locator('.kb-col', { has: page.locator('.kb-head', { hasText: 'En progreso' }) })).toContainText('Validar el formulario de pago')

  // La actividad registró todo
  await page.goto(`/proyectos/${KEY}/actividad`)
  await expect(page.getByRole('cell', { name: `Movió ${KEY}-1 de «Por hacer» a «En progreso»` })).toBeVisible()
})

test('un desarrollador no ve la configuración del proyecto ni proyectos ajenos', async ({ page }) => {
  await login(page, 'luis@gsc.test')

  await page.goto(`/proyectos/${KEY}/resumen`)
  await expect(page.getByRole('heading', { name: 'No encontramos ese proyecto.' })).toBeVisible()

  await page.goto('/proyectos/PCL/configuracion/flujo')
  await expect(page.getByRole('heading', { name: 'Solo quien administra el proyecto puede cambiar su configuración' })).toBeVisible()
})

test('Mi trabajo muestra las incidencias asignadas', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/mi-trabajo')

  await expect(page.getByRole('link', { name: 'PCL-87' })).toBeVisible()
})
