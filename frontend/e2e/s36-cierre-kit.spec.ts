import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'S36 se prueba en escritorio; el celular se revisa con capturas')

test('Cobertura › App con IA muestra la lista manual y las pruebas automáticas con su enlace', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/cobertura?area=llm')
  await expect(page.getByRole('heading', { name: 'App con IA dentro · OWASP Top 10 para LLM' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('heading', { name: 'Pruebas automáticas' })).toBeVisible()
  await expect(page.getByText('La lista de arriba es manual.')).toBeVisible()
  await page.getByRole('link', { name: 'Ir a Apps con IA' }).click()
  await expect(page).toHaveURL(/\/proyectos\/PCL\/seguridad\/ia$/)
})

test('las guías de la 4.6 y 4.7 abren, y el botón de ayuda de Cobertura abre la suya', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  for (const [slug, title] of [
    ['evaluar-apis-movil-y-llm', 'Evaluar APIs, apps móviles y apps con IA'],
    ['modelado-de-amenazas', 'Modelo de amenazas paso a paso'],
    ['nube-y-datos-personales', 'Nube y datos personales'],
    ['segundo-factor-y-firma', 'Segundo factor y firma de entregas'],
    ['registro-y-prueba', 'Registro de la empresa y prueba gratuita'],
  ]) {
    await page.goto(`/ayuda/${slug}`)
    await expect(page.getByRole('heading', { name: title })).toBeVisible({ timeout: 20000 })
  }
  // El botón de ayuda de Cobertura abre su guía.
  await page.goto('/proyectos/PCL/seguridad/cobertura')
  await expect(page.getByRole('heading', { name: 'API · OWASP API Security Top 10' })).toBeVisible({ timeout: 20000 })
  await page.getByRole('link', { name: 'Ayuda de esta pantalla' }).click()
  await expect(page.getByRole('heading', { name: 'Evaluar APIs, apps móviles y apps con IA' })).toBeVisible({ timeout: 20000 })
})

test('las secciones que se cargan a pedido abren bien (Gantt, Auditorías, Reportes, Ciclo de vida)', async ({ page }) => {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/gantt')
  await expect(page.locator('main')).toContainText(/Cronograma|Gantt/, { timeout: 20000 })
  await page.goto('/auditorias')
  await expect(page.locator('main')).toContainText('Encargos formales con alcance', { timeout: 20000 })
  await page.goto('/reportes')
  await expect(page.locator('main')).toContainText('Centro de reportes', { timeout: 20000 })
  await page.goto('/ciclo-de-vida')
  await expect(page.locator('main')).toContainText('PCL', { timeout: 20000 })
  expect(errors).toEqual([])
})
