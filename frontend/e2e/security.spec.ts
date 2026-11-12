import { expect, test } from '@playwright/test'
import { fileURLToPath } from 'node:url'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el flujo de seguridad se prueba en escritorio; el celular se revisa con capturas')

const ZAP = fileURLToPath(new URL('../../backend/tests/fixtures/security/zap.json', import.meta.url))
const SITE = `https://qa-${Date.now()}.pagos-pcl.pe`

test('la líder registra un sitio web, ZAP queda bloqueado sin carta, sube resultados y crea el token del CI', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page, 'carla@gsc.test')

  // Activo nuevo de tipo dirección web
  await page.goto('/proyectos/PCL/seguridad/activos')
  await page.getByRole('button', { name: '+ Nuevo activo' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Tipo').selectOption('url')
  await dialog.getByRole('textbox', { name: 'Dirección web' }).fill(SITE)
  await dialog.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Activo registrado. Para usar ZAP sube la carta de autorización y verifica el dominio.')).toBeVisible()
  const row = page.getByRole('row', { name: new RegExp(SITE.replace(/[.]/g, '\\.')) }).first()
  await expect(row).toContainText('Falta la carta')

  // Sin carta, «Escanear ahora» se niega y explica por qué
  await row.getByRole('link', { name: 'Perfil' }).click()
  await expect(page.getByRole('heading', { name: 'Perfil de escaneo' })).toBeVisible()
  await page.getByRole('button', { name: 'Escanear ahora' }).click()
  await expect(page.getByText('Falta la carta de autorización del dueño del sitio: sin ella no se usa ZAP.').first()).toBeVisible()

  // Resultados de ZAP subidos a mano
  await page.getByRole('button', { name: 'Subir archivo de resultados' }).click()
  const upload = page.getByRole('dialog')
  await upload.getByLabel('Activo').selectOption({ label: SITE })
  await upload.locator('input[type=file]').setInputFiles(ZAP)
  await upload.getByRole('button', { name: 'Subir' }).click()
  await expect(page.getByText('Archivos recibidos. Se procesan en unos segundos.')).toBeVisible()
  await expect.poll(async () => {
    await page.reload()
    return page.getByRole('row', { name: new RegExp(`Subido.*${SITE.replace(/[.]/g, '\\.')}`) }).first().textContent()
  }, { timeout: 30_000 }).toContain('2 nuevos')

  // Token del CI: se muestra una sola vez
  await page.goto('/proyectos/PCL/seguridad/ci')
  await page.getByLabel('Nombre del token').fill(`CI ${Date.now()}`)
  await page.getByRole('button', { name: 'Crear token' }).click()
  await expect(page.getByText(/Token \(cópialo ahora, no se vuelve a mostrar\): tfc_/)).toBeVisible()
  await expect(page.getByText('.github/workflows/gestivapro.yml')).toBeVisible()
})

test('un desarrollador ve la seguridad de PCL pero no administra activos ni tokens', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/seguridad')
  await expect(page.getByRole('heading', { name: 'Hallazgos abiertos por prioridad' })).toBeVisible()
  await page.goto('/proyectos/PCL/seguridad/activos')
  await expect(page.getByRole('cell', { name: /pcl\/portal-pagos/ }).first()).toBeVisible()
  await expect(page.getByRole('button', { name: '+ Nuevo activo' })).toHaveCount(0)
  await page.goto('/proyectos/PCL/seguridad/ci')
  await expect(page.getByText('Pídele el token a quien administra la seguridad del proyecto.')).toBeVisible()
})
