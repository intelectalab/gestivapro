import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'reportes y dashboards se prueban en escritorio; el celular se revisa con capturas')

test('la líder ve el avance de proyectos y descarga el PDF y el Excel', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/reportes')
  await expect(page.getByRole('heading', { name: 'Avance de proyectos' })).toBeVisible()
  await expect(page.getByText('Llega en S11')).toHaveCount(0) // S11 ya está: la plantilla Auditorías solo la ve quien audita

  const card = page.locator('.rp-card', { has: page.getByRole('heading', { name: 'Avance de proyectos' }) })
  const [pdf] = await Promise.all([page.waitForEvent('download'), card.getByRole('link', { name: 'PDF' }).click()])
  const pdfBytes = await pdf.createReadStream().then(async (s) => {
    const chunks: Buffer[] = []
    for await (const c of s) chunks.push(c as Buffer)
    return Buffer.concat(chunks)
  })
  expect(pdfBytes.subarray(0, 5).toString()).toBe('%PDF-')
  const [xlsx] = await Promise.all([page.waitForEvent('download'), card.getByRole('link', { name: 'Excel' }).click()])
  expect(xlsx.suggestedFilename()).toMatch(/\.xlsx$/)

  await card.getByRole('link', { name: 'Ver' }).click()
  await expect(page).toHaveURL(/\/reportes\/avance$/)
  await expect(page.getByRole('img', { name: /Avance de proyectos: .*Portal de Pagos PCL/ })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'PCL', exact: true })).toBeVisible()
})

test('en Mi dashboard agrega el semáforo de entregas, lo ve y lo quita', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/dashboards')
  await page.getByRole('button', { name: '+ Agregar widget' }).click()
  const dialog = page.getByRole('dialog', { name: 'Agregar widget' })
  await dialog.getByLabel('Widget').selectOption({ label: 'Semáforo de entregas' })
  // S12: el widget de riesgo IA ya está disponible.
  await expect(dialog.getByRole('option', { name: 'Riesgo del código hecho con IA' })).not.toHaveAttribute('disabled', '')
  await dialog.getByRole('button', { name: 'Agregar' }).click()
  const widget = page.locator('.rp-widget', { has: page.getByRole('heading', { name: 'Semáforo de entregas' }) }).last()
  await expect(widget.getByText('en rojo')).toBeVisible({ timeout: 15_000 })
  await expect(widget.getByText('en verde')).toBeVisible()
  await widget.getByRole('button', { name: 'Quitar' }).click()
  await expect(page.getByText('Widget quitado.')).toBeVisible()
})

test('en Informes de PCL se ven el burndown del sprint y la velocidad', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/informes')
  await expect(page.getByRole('heading', { name: /Burndown · / })).toBeVisible()
  await expect(page.getByRole('img', { name: /Burndown .*empieza con/ })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Velocidad por sprint' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Por tipo' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Ver seguridad' })).toBeVisible()
})

test('quien no ve la seguridad de ningún proyecto no ve el reporte de hallazgos', async ({ page }) => {
  await login(page, PEOPLE.adminAndina)
  await page.goto('/reportes')
  await expect(page.getByRole('heading', { name: 'Avance de proyectos' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Hallazgos de seguridad' })).toHaveCount(0)
})
