import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'componentes y licencias se prueban en escritorio; el celular se revisa con capturas')

test('la líder ve el inventario de PCL y descarga el SBOM en CycloneDX', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/componentes')
  await expect(page.getByRole('heading', { name: 'Componentes y licencias' })).toBeVisible({ timeout: 15000 })
  await expect(page.getByRole('cell', { name: /lodash/ })).toBeVisible({ timeout: 15000 })
  await expect(page.getByRole('cell', { name: /^laravel\/framework/ })).toBeVisible()
  await expect(page.getByText(/componentes · pcl\/portal-pagos/)).toBeVisible()

  // Filtro de licencias a revisar o prohibidas (la muestra no declara licencias: quedan «a revisar»).
  await page.getByRole('button', { name: /Con licencia a revisar o prohibida/ }).click()
  await expect(page).toHaveURL(/license=atencion/)
  await expect(page.getByRole('cell', { name: /lodash/ })).toBeVisible()

  const download = page.waitForEvent('download')
  await page.getByRole('link', { name: 'Exportar CycloneDX' }).click()
  const file = await (await download).path()
  const json = JSON.parse(await (await import('node:fs/promises')).readFile(file, 'utf8'))
  expect(json.bomFormat).toBe('CycloneDX')
  expect(json.components.map((c: { name: string }) => c.name)).toContain('lodash')

  // La líder de proyectos no administra la organización: la política se ve, pero no se cambia.
  await expect(page.getByRole('heading', { name: 'Política de licencias' })).toBeVisible()
})

test('un desarrollador ve la política de licencias en solo lectura', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/componentes')
  await expect(page.getByRole('heading', { name: 'Política de licencias' })).toBeVisible({ timeout: 15000 })
  await expect(page.getByText('Solo quien administra la organización puede cambiarla.')).toBeVisible()
  const gpl = page.getByRole('radiogroup', { name: 'Estado de Copyleft fuerte' })
  await expect(gpl.getByRole('radio', { name: 'Prohibida' })).toHaveAttribute('aria-checked', 'true')
  await expect(gpl.getByRole('radio', { name: 'Permitida' })).toBeDisabled()
  await expect(page.getByRole('button', { name: 'Guardar política' })).toHaveCount(0)
})
