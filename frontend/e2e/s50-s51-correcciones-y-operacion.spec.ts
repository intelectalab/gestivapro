import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/**
 * S50 y S51 (COR-01, COR-02, OPI-02, HLP-09) · Seguridad › Correcciones IA con su casilla del repositorio, la columna de la
 * Cartera, Plataforma › Operación y el «?» de las pantallas nuevas. Solo de lectura sobre la demo: pedir una corrección
 * (GitHub e IA) se prueba en el backend (AiFixesTest) y las colas en OperationTest.
 */
test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio; el celular se revisa con capturas')

test('correcciones con IA: la pestaña de Seguridad, la Cartera y su artículo de ayuda', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/proyectos/CRM/seguridad/correcciones')
  await expect(page.getByRole('heading', { name: 'Repositorio' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Correcciones IA' })).toBeVisible()
  await expect(page.getByText(/Nunca toca migraciones/).or(page.getByText(/no tiene GitHub conectado/))).toBeVisible()
  await expect(page.getByLabel('Ayuda de esta pantalla')).toHaveAttribute('href', /\/ayuda\/correccion-con-ia/)

  await page.goto('/cartera')
  await expect(page.getByRole('columnheader', { name: 'Correcciones IA' })).toBeVisible({ timeout: 20000 })
})

test('plataforma: operación con las colas y las tareas de IA a la vez', async ({ page }) => {
  await login(page, PEOPLE.superadmin)
  await page.goto('/plataforma/operacion')
  await expect(page.getByRole('heading', { name: 'Tareas de IA a la vez' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('cell', { name: /IA \(análisis/ })).toBeVisible()
  await expect(page.getByLabel('Tareas de IA a la vez')).toHaveValue('2')
  await expect(page.getByLabel('Ayuda de esta pantalla')).toHaveAttribute('href', /\/ayuda\/operacion/)
})
