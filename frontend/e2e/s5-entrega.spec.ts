import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el flujo de entrega se prueba en escritorio; el celular se revisa con capturas')

test('la líder ve la entrega 2.4 de PCL en rojo con S4 fallando, sin «Forzar entrega»', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await expect(page.getByRole('heading', { name: /^Hola, Carla/ })).toBeVisible()
  await expect(page.locator('.home-kpi').first()).toBeVisible()

  await page.goto('/proyectos/PCL/entrega')
  const band = page.getByRole('region', { name: 'Semáforo de la entrega' })
  await expect(band).toContainText('En rojo')
  await expect(band).toContainText('versión 2.4')
  await expect(page.getByTestId('punto-S4')).toContainText('Falla')
  await expect(page.getByTestId('punto-S7')).toContainText('Cumple')
  // La líder marca evidencias, pero «Forzar entrega» es del Área de revisión.
  await expect(page.getByTestId('punto-F3').getByRole('button', { name: 'Marcar con evidencia' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Forzar entrega…' })).toHaveCount(0)
})

test('el desarrollador no ve «Forzar entrega» ni marca evidencias', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/entrega')
  await expect(page.getByRole('region', { name: 'Semáforo de la entrega' })).toContainText('En rojo')
  await expect(page.getByRole('button', { name: 'Forzar entrega…' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Marcar con evidencia' })).toHaveCount(0)
})

test('el Área de revisión ve el semáforo, abre «Forzar entrega» y usa la campana', async ({ page }) => {
  await login(page, 'ricardo@gsc.test')
  await page.goto('/estandar-entrega')
  await expect(page.getByRole('row', { name: /CRM - Saas/ })).toContainText('Verde')
  await expect(page.getByRole('row', { name: /TECSUR/ })).toContainText('Rojo')
  await page.getByRole('button', { name: 'Solo en rojo' }).click()
  await expect(page.getByRole('row', { name: /CRM - Saas/ })).toHaveCount(0)

  // Abre «Forzar entrega» (sin enviarlo): pide motivo de 20 caracteres y el código.
  await page.getByRole('link', { name: 'Portal de Pagos PCL' }).click()
  await page.getByRole('button', { name: 'Forzar entrega…' }).click()
  const dialog = page.getByRole('dialog', { name: 'Forzar la entrega con puntos pendientes' })
  await dialog.getByLabel('Motivo').fill('Muy corto')
  await expect(dialog.getByRole('button', { name: 'Forzar y registrar' })).toBeDisabled()
  await dialog.getByRole('button', { name: 'Cancelar' }).click()

  // Campana: muestra los avisos (tfa:demo deja uno de la entrega de ERP) y «Marcar todas como leídas» la deja en cero.
  const bell = page.locator('.tf-bell')
  await expect(bell).toBeEnabled()
  await bell.click()
  const pop = page.getByRole('dialog', { name: 'Avisos recientes' })
  await expect(pop).toContainText('ERP SAAS')
  await pop.getByRole('button', { name: 'Ver todos' }).click()
  await expect(page.getByRole('heading', { name: 'Notificaciones' })).toBeVisible()
  // Si una corrida anterior ya los leyó, no hay botón: la campana igual queda sin número.
  const markAll = page.getByRole('button', { name: 'Marcar todas como leídas' })
  if (await markAll.isVisible()) await markAll.click()
  await expect(bell).toHaveAccessibleName('Notificaciones')
})
