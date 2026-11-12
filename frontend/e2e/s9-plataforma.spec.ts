import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'la plataforma se prueba en escritorio; el celular se revisa con capturas')

test('actividad: el superadministrador ve el uso de las dos organizaciones', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/actividad')
  await expect(page.getByRole('heading', { level: 1, name: 'Actividad' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'GRUPO DE SOLUCIONES CREATIVAS' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('cell', { name: /Comercial Andina/ })).toBeVisible()
  await expect(page.getByText('Solo números: el contenido de los proyectos')).toBeVisible()
})

test('incidentes: bloquea una IP por 24 h, la ve en la lista y la desbloquea; no se bloquea a sí mismo', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/incidentes')
  await expect(page.getByRole('heading', { level: 1, name: 'Incidentes' })).toBeVisible()
  const hint = page.getByText(/^Tu IP: /)
  await expect(hint).toBeVisible({ timeout: 20000 })
  const myIp = ((await hint.textContent()) ?? '').replace('Tu IP: ', '').trim()

  // Su propia IP: error claro.
  await page.getByLabel('IP o rango').fill(myIp)
  await page.getByLabel('Motivo').fill('Prueba de bloqueo propio')
  await page.getByRole('button', { name: 'Bloquear', exact: true }).click()
  await expect(page.getByText('Ese bloqueo incluye tu propia IP: te dejaría fuera.').first()).toBeVisible()

  // Una IP de documentación por 24 h.
  await page.getByLabel('IP o rango').fill('203.0.113.7')
  await page.getByLabel('Duración').selectOption('24h')
  await page.getByLabel('Motivo').fill('Intentos de ingreso automatizados')
  await page.getByRole('button', { name: 'Bloquear', exact: true }).click()
  await expect(page.getByText('203.0.113.7 quedó bloqueada.')).toBeVisible()
  // Fila de la lista de IP bloqueadas (la del incidente que deja el bloqueo no tiene botón).
  const blocks = page.getByRole('row').filter({ hasText: '203.0.113.7' }).filter({ has: page.getByRole('button', { name: 'Desbloquear' }) })
  await expect(blocks.first()).toBeVisible()
  // Se desbloquean todas (por si una corrida anterior dejó alguna).
  page.on('dialog', (d) => void d.accept())
  while ((await blocks.count()) > 0) {
    const before = await blocks.count()
    await blocks.first().getByRole('button', { name: 'Desbloquear' }).click()
    await expect(page.getByText('203.0.113.7 ya no está bloqueada.').first()).toBeVisible()
    await expect(blocks).toHaveCount(before - 1)
  }
})

test('auditoría global: filtra por organización y ve filas', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/plataforma/auditoria')
  await expect(page.getByRole('heading', { level: 1, name: 'Auditoría global' })).toBeVisible()
  const org = page.getByLabel('Organización')
  await expect(org.locator('option', { hasText: 'GRUPO DE SOLUCIONES CREATIVAS' })).toHaveCount(1, { timeout: 20000 })

  // GSC tiene acciones registradas: todas las filas son de GSC.
  await org.selectOption({ label: 'GRUPO DE SOLUCIONES CREATIVAS' })
  await page.getByRole('button', { name: 'Filtrar' }).click()
  await expect(page.getByText(/[1-9]\d* registros · página 1/)).toBeVisible()
  await expect(page.getByRole('cell', { name: 'GRUPO DE SOLUCIONES CREATIVAS' }).first()).toBeVisible()
  await expect(page.getByRole('cell', { name: /Comercial Andina/ })).toHaveCount(0)

  // Comercial Andina no tiene acciones en la demostración: el filtro lo dice.
  await org.selectOption({ label: (await org.locator('option', { hasText: 'Comercial Andina' }).textContent()) ?? '' })
  await page.getByRole('button', { name: 'Filtrar' }).click()
  // Desde S26 cada organización tiene el registro de inicio de su bitácora encadenada: no se ven filas de GSC.
  await expect(page.getByText(/registros · página 1 de 1/)).toBeVisible()
  await expect(page.getByRole('cell', { name: 'GRUPO DE SOLUCIONES CREATIVAS' })).toHaveCount(0)
  await expect(page.getByText('Cada consulta a esta bitácora queda registrada.')).toBeVisible()
})

test('quien no es superadministrador no abre la plataforma', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/plataforma/incidentes')
  await expect(page.getByRole('heading', { level: 1, name: 'Incidentes' })).toHaveCount(0)
  await expect(page.getByText('Bloquear IP o rango')).toHaveCount(0)
  await expect(page.getByText(/no existe|No encontramos esta página|No tienes permiso para ver esta sección/).first()).toBeVisible()
})
