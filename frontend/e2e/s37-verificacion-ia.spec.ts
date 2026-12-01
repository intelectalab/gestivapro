import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'S37 se prueba en escritorio; el celular se revisa con capturas')

test('la líder ve el análisis con IA: las pestañas, el aviso de IA y el resultado de ejemplo', async ({ page }) => {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  // S39: pestañas Código, Ciberseguridad, Pantallas y Avance; la líder empieza en Código.
  await expect(page.getByRole('heading', { name: 'Revisión del código' })).toBeVisible({ timeout: 20000 })
  await page.getByRole('tab', { name: 'Pantallas' }).click()
  await expect(page.getByRole('heading', { name: 'Revisión de pantallas' })).toBeVisible()
  await expect(page.getByText('No hay IA revisoras.')).toBeVisible()
  await page.getByRole('tab', { name: 'Avance' }).click()
  await expect(page.getByRole('heading', { name: 'Verificar avance' })).toBeVisible()
  // En la demo la IA del supervisor no está activa: se avisa y no se puede calcular.
  await expect(page.getByText('La IA del supervisor no está activa')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Calcular costo' }).first()).toBeDisabled()

  // La corrida de ejemplo: cada incidencia con su veredicto y sus criterios.
  await page.getByRole('button', { name: 'Ver resultado' }).first().click()
  await expect(page.getByText('Cumple en parte').first()).toBeVisible()
  await expect(page.getByText('Sin código vinculado').first()).toBeVisible()
  await expect(page.getByText('No hay ninguna ruta ni botón para exportar a Excel.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Revisado, está bien' }).first()).toBeVisible()

  // La ayuda de la pantalla abre su guía.
  await page.getByRole('link', { name: 'Ayuda de esta pantalla' }).click()
  await expect(page.getByRole('heading', { name: 'Análisis con IA: código, ciberseguridad, pantallas y avance' })).toBeVisible({ timeout: 20000 })
  expect(errors).toEqual([])
})

test('el desarrollador ve el resultado pero no puede correr verificaciones', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  await page.getByRole('tab', { name: 'Avance' }).click({ timeout: 20000 })
  await expect(page.getByRole('heading', { name: 'Verificar avance' })).toBeVisible()
  await expect(page.getByText('La corren el líder, QA, Seguridad o quien aprueba entregas.')).toBeVisible()
  await page.getByRole('tab', { name: 'Código' }).click()
  await expect(page.getByText('La pide solo quien lidera el proyecto, porque es la que más cuesta.')).toBeVisible()
  await page.getByRole('button', { name: 'Ver resultado' }).first().click()
  await expect(page.getByText('Cumple en parte').first()).toBeVisible()
  await expect(page.getByRole('button', { name: 'Revisado, está bien' })).toHaveCount(0)
})
