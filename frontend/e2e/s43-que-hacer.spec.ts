import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'componentes se prueban en escritorio; el celular se revisa con capturas')

// S43: cada tecnología dice qué hacer (mínimo seguro, recomendada, prioridad y plazo).
test('la líder ve la columna «Qué hacer» en Tecnologías y versiones', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/componentes')
  const card = page.locator('section.card', { has: page.getByRole('heading', { name: 'Tecnologías y versiones' }) })
  await expect(card).toBeVisible({ timeout: 20000 })
  await expect(card.getByRole('columnheader', { name: 'Qué hacer' })).toBeVisible({ timeout: 20000 })
  await expect(card.getByText(/Actualizar cuanto antes/).first()).toBeVisible({ timeout: 20000 })
  await expect(card.getByText('Urgente').first()).toBeVisible()
  await card.screenshot({ path: test.info().outputPath('que-hacer.png') })
})
