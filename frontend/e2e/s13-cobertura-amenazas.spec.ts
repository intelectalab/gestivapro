import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'cobertura y modelo de amenazas se prueban en escritorio; el celular se revisa con capturas')

test('la líder ve la cobertura ampliada de PCL con API1 con hallazgo y los datos personales enmascarados', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/cobertura')
  await expect(page.getByRole('heading', { name: 'API · OWASP API Security Top 10' })).toBeVisible({ timeout: 20000 })
  const api1 = page.locator('.cv-rows li', { hasText: 'API1 · Acceso a objetos de otro usuario' })
  await expect(api1).toContainText('1 hallazgo')
  await expect(page.getByText('API de pagos (QA)')).toBeVisible()
  await page.getByRole('tab', { name: 'App móvil' }).click()
  await expect(page.getByRole('heading', { name: 'App móvil · OWASP MASVS' })).toBeVisible()
  await page.getByRole('tab', { name: 'Nube' }).click()
  await expect(page.getByText('El bucket S3 tiene acceso público')).toBeVisible()
  await page.getByRole('tab', { name: 'Datos personales' }).click()
  const datos = page.locator('section', { has: page.getByRole('heading', { name: 'Datos personales · Ley 29733' }) })
  await expect(datos.getByText('Número de tarjeta (válido) en el código')).toBeVisible()
  await expect(datos).toContainText('4111••••')
  await expect(datos).toContainText('Interpretación técnica de la ley')
  // Nunca el valor completo.
  const text = (await page.locator('main').innerText()).replace(/\s/g, '')
  expect(text).not.toContain('4111111111111111')
  expect(text).not.toContain('45873210')
})

test('la líder ve el modelo de amenazas aprobado con sus amenazas STRIDE', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/modelo-amenazas')
  await expect(page.getByRole('heading', { name: 'Amenazas por categoría (STRIDE)' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(/Aprobado por Carla Mendoza/)).toBeVisible()
  await expect(page.getByText('Ver pagos de otra persona cambiando el número en la dirección')).toBeVisible()
  await expect(page.getByText(/S suplantación · T manipulación/)).toBeVisible()
  await expect(page.getByRole('button', { name: '+ Agregar amenaza' })).toBeVisible()
})

test('el desarrollador ve el modelo pero no puede aprobarlo ni editarlo', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/modelo-amenazas')
  await expect(page.getByRole('heading', { name: 'Amenazas por categoría (STRIDE)' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('button', { name: 'Aprobar modelo' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: '+ Agregar amenaza' })).toHaveCount(0)
})
