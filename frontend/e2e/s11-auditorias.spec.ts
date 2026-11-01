import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'las auditorías se prueban en escritorio; el celular se revisa con capturas')

test('la lista muestra las 4 auditorías de la demostración y el catálogo de normas', async ({ page }) => {
  await login(page, 'rosa@gsc.test')
  await page.goto('/auditorias')
  await expect(page.getByRole('heading', { name: 'Auditorías', exact: true })).toBeVisible({ timeout: 15000 })
  for (const code of ['AUD-2026-004', 'AUD-2026-005', 'AUD-2026-006', 'AUD-2026-007']) {
    await expect(page.getByRole('link', { name: code })).toBeVisible()
  }
  await expect(page.getByRole('row', { name: /AUD-2026-004/ }).getByText('Revocada')).toBeVisible()
  await page.getByRole('tab', { name: 'Normas' }).click()
  await expect(page.getByText('OWASP Application Security Verification Standard', { exact: true })).toBeVisible()
  await expect(page.getByText(/CC BY-SA 4\.0/)).toBeVisible()
})

test('la auditora crea una auditoría en PCL, la inicia, evalúa un control con evidencia y agrega un pentest', async ({ page }) => {
  await login(page, 'rosa@gsc.test')
  await page.goto('/auditorias')
  await page.getByRole('button', { name: '+ Nueva auditoría' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Título').fill(`Prueba E2E ${Date.now() % 100000}`)
  await dialog.getByLabel('Cliente', { exact: true }).fill('Comercial Andina SAC')
  await dialog.getByLabel('Proyecto').selectOption({ label: 'Portal de Pagos PCL' })
  await expect(dialog.getByLabel('Revisor (no puede ser el auditor)')).toContainText('Pedro Quiroz')
  await dialog.getByLabel('Revisor (no puede ser el auditor)').selectOption({ label: 'Pedro Quiroz' })
  await dialog.getByRole('checkbox', { name: 'OWASP Top 10 2021', exact: true }).check()
  await dialog.getByRole('button', { name: 'Crear y planificar' }).click()
  await expect(page).toHaveURL(/\/auditorias\/\d+$/, { timeout: 15000 })
  const url = page.url()

  await expect(page.getByText('1 · Planificada')).toBeVisible()
  await page.getByRole('button', { name: 'Iniciar auditoría' }).click()
  await expect(page.getByText('Auditoría en ejecución.')).toBeVisible()

  await page.getByRole('tab', { name: 'Controles y puntaje' }).click()
  const select = page.getByLabel('Resultado de A01')
  await select.selectOption('no_cumple')
  const ev = page.getByRole('dialog', { name: 'Evidencia · A01' })
  await ev.getByLabel(/Evidencia \(obligatoria/).fill('Pentest: IDOR en /pagos/{id}')
  await ev.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByRole('cell', { name: /IDOR en \/pagos/ })).toBeVisible()
  await expect(page.getByText(/1 de 10 evaluados/)).toBeVisible()

  await page.getByRole('tab', { name: 'Pentest' }).click()
  await page.getByLabel('Desde la biblioteca').selectOption({ label: 'Falta de límite de peticiones en la API' })
  await page.getByRole('button', { name: 'Agregar', exact: true }).click()
  await expect(page.getByRole('link', { name: 'Falta de límite de peticiones en la API' })).toBeVisible()

  // El revisor ve la auditoría pero no evalúa controles.
  await page.context().clearCookies()
  await login(page, 'pedro@gsc.test')
  await page.goto(`${url}/controles`)
  await expect(page.getByText('Solo el equipo auditor evalúa los controles; el revisor los revisa.')).toBeVisible({ timeout: 15000 })
  await expect(page.getByLabel('Resultado de A01')).toHaveCount(0)
})

test('quien no audita no ve la entrada del menú', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/')
  await expect(page.getByRole('link', { name: 'Mi trabajo' })).toBeVisible({ timeout: 15000 })
  await expect(page.getByRole('navigation').getByRole('link', { name: /^Auditorías/ })).toHaveCount(0)
  await expect(page.locator('#tf-menu').getByRole('link', { name: /^Auditorías/ })).toHaveCount(0)
})
