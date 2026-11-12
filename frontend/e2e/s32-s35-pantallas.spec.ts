import { expect, test } from '@playwright/test'
import { login } from './helpers'

/**
 * S32 a S35 en el navegador: Dashboard con periodo y «Requiere atención», cambios en lote con vista previa, calendario en
 * agenda, buscador de Configuración y comparar roles, errores recurrentes, apps con IA y sesión de ZAP.
 * Ninguna prueba deja datos cambiados.
 */
test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'en el celular se revisan con capturas')

test('Dashboard: periodo, tendencia y «Requiere atención»', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await expect(page.getByRole('heading', { name: 'Tendencia del periodo' })).toBeVisible({ timeout: 45_000 })
  await page.getByRole('group', { name: 'Periodo' }).getByRole('button', { name: '7 días' }).click()
  await expect(page.getByText('7 días · comparado con el periodo anterior')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Requiere atención' })).toBeVisible()
  await page.getByRole('group', { name: 'Periodo' }).getByRole('button', { name: '30 días' }).click()
})

test('Tabla: cambio en lote con vista previa (se cancela)', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/tabla')
  await page.getByLabel(/^Seleccionar PCL-/).first().check({ timeout: 45_000 })
  await page.getByLabel(/^Seleccionar PCL-/).nth(1).check()
  await expect(page.getByRole('region', { name: 'Acciones en lote' })).toContainText('2 seleccionada(s)')
  await page.getByRole('region', { name: 'Acciones en lote' }).getByRole('button', { name: 'Aplicar…' }).click()
  await expect(page.getByRole('dialog', { name: 'Cambiar en lote' })).toContainText('De 2 seleccionada(s)')
  await page.getByRole('button', { name: 'Cancelar' }).click()
})

test('Calendario en agenda y con feriados', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/calendario')
  await page.getByRole('group', { name: 'Vista' }).getByRole('button', { name: 'Agenda' }).click({ timeout: 45_000 })
  await expect(page.locator('.cal-agenda')).toBeVisible()
  await expect(page.getByText('Feriado o no hábil')).toBeVisible()
})

test('Configuración: buscador de ajustes, comparar roles y bitácora con filtros', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/roles')
  await page.getByLabel('Buscar un ajuste').fill('contraseña', { timeout: 45_000 })
  await expect(page.getByRole('link', { name: 'Largo mínimo de la contraseña' })).toBeVisible()
  await page.getByLabel('Buscar un ajuste').fill('')
  await page.getByLabel('Primer rol').selectOption({ index: 1 })
  await page.getByLabel('Segundo rol').selectOption({ index: 2 })
  await expect(page.locator('.role-compare')).toContainText('Los dos')
  await page.goto('/configuracion/auditoria')
  await expect(page.getByLabel('Módulo')).toBeVisible({ timeout: 45_000 })
  await expect(page.getByRole('columnheader', { name: 'Fecha' })).toBeVisible()
})

test('Errores recurrentes, apps con IA y sesión de ZAP abren con sus estados', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/errores-recurrentes')
  await expect(page.getByRole('button', { name: 'Registrar defecto' })).toBeVisible({ timeout: 45_000 })
  await page.getByText(/Reincidencia/).first().click()
  await expect(page.getByText('apariciones de defectos de la biblioteca')).toBeVisible()

  await page.goto('/proyectos/PCL/seguridad/ia')
  await expect(page.getByText('Casos base de GestivaPro')).toBeVisible({ timeout: 45_000 })

  await page.goto('/proyectos/PCL/seguridad/activos')
  await page.getByRole('button', { name: 'Sesión de ZAP' }).first().click({ timeout: 45_000 })
  await expect(page.getByRole('dialog')).toContainText('Usuarios de prueba (hasta 3, con roles distintos)')
  await page.getByRole('button', { name: 'Cerrar' }).first().click()
})
