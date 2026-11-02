import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la plataforma se prueba en escritorio; el celular se revisa con capturas')

test('negocio: métricas, situaciones que requieren atención, transferencia por confirmar y planes', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/negocio')
  await expect(page.getByRole('heading', { level: 1, name: 'Negocio y planes' })).toBeVisible()
  await expect(page.getByText('Organizaciones pagando')).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('Con pago atrasado')).toBeVisible()
  await expect(page.getByText('Ingreso del mes')).toBeVisible()
  // La facturación electrónica viene apagada: aviso arriba y estado «Apagada».
  await expect(page.getByText('Facturación electrónica apagada: hay que activarla antes de cobrar a clientes reales.')).toBeVisible()
  await expect(page.getByRole('link', { name: 'Ir a Cobros y facturación' })).toHaveAttribute('href', '/plataforma/cobros')
  const service = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Estado del servicio' }) })
  await expect(service.getByRole('listitem').filter({ hasText: 'Facturación electrónica (Mifact)' }).getByText('Apagada')).toBeVisible()

  // Una organización por situación (datos de tfa:demo).
  const attention = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Requieren atención' }) })
  await expect(attention.getByRole('row').filter({ hasText: 'Moda Lima SAC' }).getByText('Pago atrasado')).toBeVisible()
  await expect(attention.getByRole('row').filter({ hasText: 'Hoteles del Sur SAC' }).getByText('Prueba por vencer')).toBeVisible()
  await expect(attention.getByRole('row').filter({ hasText: 'Taller Sur EIRL' }).getByText('Solo lectura')).toBeVisible()

  const transfers = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Transferencias por confirmar' }) })
  await expect(transfers.getByRole('row').filter({ hasText: 'Hoteles del Sur SAC' }).getByText('Transferencia BCP, operación 0045871')).toBeVisible()

  const plans = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Planes y límites' }) })
  for (const name of ['Básico', 'Profesional', 'Empresa']) {
    await expect(plans.getByRole('cell', { name, exact: true })).toBeVisible()
  }
  await expect(page.getByText('Precios de prueba hasta que la empresa defina los reales (D-05)')).toBeVisible()
  await expect(page.getByText('Cerrado', { exact: true })).toBeVisible()
})

test('negocio: editar el nombre de un plan y dejarlo como estaba', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/negocio')
  const plans = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Planes y límites' }) })
  const row = (name: string) => plans.getByRole('row').filter({ has: page.getByRole('cell', { name, exact: true }) })

  await row('Básico').getByRole('button', { name: 'Editar' }).click({ timeout: 20000 })
  await page.getByLabel('Nombre', { exact: true }).fill('Básico Plus')
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText(/Plan Básico Plus guardado/)).toBeVisible()
  await expect(row('Básico Plus')).toBeVisible()

  await row('Básico Plus').getByRole('button', { name: 'Editar' }).click()
  await page.getByLabel('Nombre', { exact: true }).fill('Básico')
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(row('Básico')).toBeVisible()

  // La prueba gratuita no se puede ofrecer al público.
  await row('Prueba gratuita').getByRole('button', { name: 'Editar' }).click()
  await expect(page.getByLabel('Se ofrece en «Elige tu plan»')).toBeDisabled()
  await page.getByRole('button', { name: 'Cancelar' }).click()
})

test('organizaciones: cada SaaS muestra su plan y su situación de cobro', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/organizaciones')
  const andina = page.getByRole('row').filter({ hasText: 'Comercial Andina SAC' })
  await expect(andina.getByText('Profesional')).toBeVisible({ timeout: 20000 })
  await expect(andina.getByText(/Activo hasta/)).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'GRUPO DE SOLUCIONES CREATIVAS' }).getByText('Uso interno')).toBeVisible()
  await expect(page.getByText('Llega en S14')).toHaveCount(0)
})
