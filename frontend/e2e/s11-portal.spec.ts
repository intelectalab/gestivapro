import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el portal y la verificación se prueban en escritorio; el celular se revisa con capturas')

let verifyPath = ''

test('la cliente auditada ve sus 2 auditorías, descarga el informe y no entra a las auditorías internas', async ({ page }) => {
  await login(page, 'elena@gsc.test')
  await page.goto('/portal')
  await expect(page.getByTestId('portal-AUD-2026-005')).toBeVisible({ timeout: 15000 })
  await expect(page.getByTestId('portal-AUD-2026-007')).toBeVisible()
  await expect(page.locator('[data-testid^="portal-AUD-"]')).toHaveCount(2)
  await expect(page.getByTestId('portal-AUD-2026-007').getByText('El informe estará disponible cuando el revisor lo emita.')).toBeVisible()

  // Hallazgos abiertos de la intranet, sin detalles de código, y los comentarios con la auditora.
  await expect(page.getByRole('heading', { name: /Hallazgos abiertos · Intranet de RR. HH./ })).toBeVisible()
  await expect(page.getByRole('cell', { name: /Acceso a fichas de otros empleados/ })).toBeVisible()
  await expect(page.getByText(/Vencido hace \d+ días/).first()).toBeVisible()
  await expect(page.getByText('Cuenta desde que se reportó el hallazgo', { exact: false })).toBeVisible()

  const download = page.waitForEvent('download')
  await page.getByTestId('portal-AUD-2026-005').getByRole('button', { name: 'Descargar informe' }).click()
  expect((await download).suggestedFilename()).toBe('AUD-2026-005-v1.pdf')

  // Con fetch de la página: la sesión de Sanctum necesita el origen del frontend.
  const getJson = (url: string) => page.evaluate(async (u) => { const r = await fetch(u, { headers: { Accept: 'application/json' } }); return { status: r.status, body: await r.json() } }, url)
  const audits = (await getJson('/api/portal')).body.data.audits as { code: string; report: { verify_url: string } | null }[]
  verifyPath = new URL(audits.find((a) => a.code === 'AUD-2026-005')!.report!.verify_url).pathname

  // La auditoría revocada de otro proyecto no es suya: ni en el portal ni por la API interna.
  expect((await getJson('/api/auditorias')).body.data.audits).toHaveLength(0)
  // AUD-2026-004 (la primera de la demo, en CRM, revocada y no visible para el cliente).
  const other = await getJson('/api/portal/1')
  expect(other.status).toBe(404)
  expect(other.body.message).toBe('No encontramos esa auditoría.')
  expect((await getJson('/api/auditorias/1')).status).toBe(404)
  await page.goto('/portal/999999')
  await expect(page.getByText(/No encontramos/)).toBeVisible({ timeout: 15000 })
})

test('la cliente comenta en su auditoría en ejecución', async ({ page }) => {
  await login(page, 'elena@gsc.test')
  await page.goto('/portal')
  await page.getByTestId('portal-AUD-2026-007').getByRole('link', { name: 'Comentarios con el auditor' }).click()
  await expect(page.getByRole('heading', { name: 'Comentarios con el auditor' })).toBeVisible({ timeout: 15000 })
  const text = `Prueba de portal ${Date.now()}`
  await page.getByPlaceholder('Escribe un comentario').fill(text)
  await page.getByRole('button', { name: 'Enviar' }).click()
  await expect(page.getByText(text)).toBeVisible()
})

test('la verificación pública funciona sin sesión y un código inventado no existe', async ({ browser }) => {
  expect(verifyPath).toMatch(/^\/verificar\/[A-Za-z0-9]{48}$/)
  const context = await browser.newContext()
  const page = await context.newPage()
  await page.goto(verifyPath)
  await expect(page.getByTestId('estado-informe')).toContainText('Vigente', { timeout: 15000 })
  await expect(page.getByRole('heading', { name: 'Informe AUD-2026-005' })).toBeVisible()
  await expect(page.getByText('Comercial Andina SAC')).toBeVisible()
  await expect(page.getByRole('definition').filter({ hasText: 'Con observaciones' })).toBeVisible()
  await expect(page.getByText(/Compara la huella con la del PDF/)).toBeVisible()
  await expect(page.getByText(/Acceso a fichas/)).toHaveCount(0)

  await page.goto(`/verificar/${'x'.repeat(48)}`)
  await expect(page.getByText('Informe no encontrado')).toBeVisible({ timeout: 15000 })
  await context.close()
})
