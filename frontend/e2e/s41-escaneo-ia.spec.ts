import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })

// S41: el escaneo con IA vuelve a Perfiles y escaneos, con el mismo análisis seguro de «Análisis con IA».
test('la líder elige «Escaneo con IA» en el perfil y ve los alcances', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/escaneos')
  const mode = page.getByRole('radiogroup', { name: 'Tipo de escaneo' })
  await expect(mode).toBeVisible({ timeout: 15000 })
  await expect(page.getByRole('button', { name: 'Escanear ahora' })).toBeVisible()

  await mode.getByRole('radio', { name: /Escaneo con IA/ }).click()
  await expect(mode.getByRole('radio', { name: /Escaneo con IA/ })).toHaveAttribute('aria-checked', 'true')
  await expect(page.getByRole('button', { name: 'Escanear ahora' })).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Revisar hallazgos' })).toBeVisible()

  await page.getByRole('tab', { name: 'Código' }).click()
  await expect(page.getByRole('heading', { name: 'Revisión del código' })).toBeVisible()
  await expect(page.getByLabel('Enfoque (opcional)')).toBeVisible()

  await page.getByRole('tab', { name: 'Pantallas' }).click()
  await expect(page.getByRole('heading', { name: 'Revisión de pantallas' })).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('escaneo-ia.png'), fullPage: true })

  await mode.getByRole('radio', { name: /Motores del runner/ }).click()
  await expect(page.getByRole('button', { name: 'Escanear ahora' })).toBeVisible()
})

test('un desarrollador ve el selector, pero no lanza análisis con IA', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/escaneos')
  const mode = page.getByRole('radiogroup', { name: 'Tipo de escaneo' })
  await expect(mode).toBeVisible({ timeout: 15000 })
  await mode.getByRole('radio', { name: /Escaneo con IA/ }).click()
  await expect(page.getByText('Tu rol no lanza análisis con IA.', { exact: false })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Calcular costo' })).toHaveCount(0)
})
