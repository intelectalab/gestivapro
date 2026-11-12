import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'se revisa en escritorio')

// Pruebas en producción del 02/11/2026: ya no se ven textos de desarrollo («llega en S5») y quien no tiene
// permiso ve un aviso claro en lugar de «esta pantalla todavía no existe».
test('Proyectos muestra el semáforo real de la entrega y el resumen lo enlaza', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos')
  await expect(page.getByText('Todos los proyectos que puedes ver, con su avance y el semáforo de su próxima entrega.')).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('columnheader', { name: 'Entrega', exact: true })).toBeVisible()
  await expect(page.locator('table').getByRole('link', { name: 'Rojo' }).first()).toBeVisible({ timeout: 15000 })
  await expect(page.getByText(/llega en S\d/i)).toHaveCount(0)

  await page.goto('/proyectos/PCL/resumen')
  await expect(page.getByText('Hallazgos que bloquean la entrega')).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Ver el Estándar mínimo' })).toBeVisible()

  await page.goto('/mi-trabajo')
  await expect(page.getByRole('heading', { name: 'Hallazgos de seguridad asignados' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(/\(S\d+\)/)).toHaveCount(0)
})

test('quien no es superadministrador ve que no tiene permiso para Plataforma', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/plataforma/organizaciones')
  await expect(page.getByText('No tienes permiso para ver esta sección')).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('Esta pantalla todavía no existe')).toHaveCount(0)
})
