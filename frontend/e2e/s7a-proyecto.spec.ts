import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial', timeout: 180_000 })
test.skip(({ isMobile }) => isMobile, 'la colaboración se prueba en escritorio; el celular se revisa con capturas')

/** Cabeceras para usar la API con la sesión del navegador (Sanctum pide el origen de la aplicación). */
async function headers(page: Page): Promise<Record<string, string>> {
  const origin = new URL(page.url()).origin
  const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? ''
  return { Accept: 'application/json', Origin: origin, Referer: `${origin}/`, 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
}

/** Pedido a la API con la sesión del navegador (para dejar la demostración como estaba). */
async function apiDelete(page: Page, url: string): Promise<void> {
  await page.request.delete(url, { headers: await headers(page) })
}

/** Borra los archivos de prueba que hayan quedado de una corrida anterior. */
async function cleanFiles(page: Page, name: string): Promise<void> {
  const res = await page.request.get('/api/proyectos/PCL/archivos', { headers: await headers(page) })
  if (!res.ok()) throw new Error(`archivos: ${res.status()} ${(await res.text()).slice(0, 200)}`)
  for (const f of (await res.json()).data.files as { id: number; name: string }[]) if (f.name === name) await apiDelete(page, `/api/proyectos/PCL/archivos/${f.id}`)
}

/** Números de las incidencias de PCL cuyo título contiene el texto (para borrarlas al terminar). */
async function issuesWith(page: Page, text: string): Promise<number[]> {
  const res = await page.request.get('/api/proyectos/PCL/incidencias', { headers: await headers(page) })
  const rows = (await res.json()).data.issues as { number: number; title: string }[]
  return rows.filter((r) => r.title.includes(text)).map((r) => r.number)
}

test('la líder sube un PDF que pasa el antivirus y un PDF falso se rechaza', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/archivos')
  await expect(page.getByText('pagos-flujo.pdf')).toBeVisible({ timeout: 45_000 })
  await cleanFiles(page, 'prueba-e2e.pdf')
  await page.reload()
  await expect(page.getByText('pagos-flujo.pdf')).toBeVisible({ timeout: 45_000 })

  await page.getByRole('button', { name: '+ Subir archivo' }).click()
  await page.getByLabel('Archivo', { exact: true }).setInputFiles({ name: 'prueba-e2e.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% prueba e2e\n%%EOF\n') })
  await page.getByRole('button', { name: 'Subir', exact: true }).click()
  await expect(page.getByText('Archivo subido.')).toBeVisible({ timeout: 30_000 })
  const row = page.locator('tr', { hasText: 'prueba-e2e.pdf' })
  await expect(row.getByText('Revisado')).toBeVisible()
  await expect(row.getByRole('link', { name: 'Descargar' })).toBeVisible()

  await page.getByRole('button', { name: '+ Subir archivo' }).click()
  await page.getByLabel('Archivo', { exact: true }).setInputFiles({ name: 'informe.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<?php system($_GET[1]);') })
  await page.getByRole('button', { name: 'Subir', exact: true }).click()
  await expect(page.getByRole('dialog', { name: 'Subir archivo' }).getByRole('alert')).toContainText('no se acepta')
  await page.getByRole('button', { name: 'Cancelar' }).click()

  page.once('dialog', (d) => void d.accept())
  await row.getByRole('button', { name: 'Borrar' }).click()
  await expect(page.locator('tr', { hasText: 'prueba-e2e.pdf' })).toHaveCount(0)
})

test('documentación: crea desde plantilla, edita, ve el historial y recupera', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/documentacion')
  await expect(page.getByText('Arquitectura de la solución')).toBeVisible({ timeout: 45_000 })
  await page.getByRole('button', { name: '+ Nueva página' }).click()
  await page.getByLabel('Empezar desde').selectOption({ label: 'Plantilla: Plan de pruebas' })
  await page.getByLabel('Título').fill('Plan de pruebas e2e')
  await page.getByRole('button', { name: 'Crear' }).click()

  const editor = page.getByLabel('Contenido de la página')
  await expect(editor).toBeVisible({ timeout: 30_000 })
  await editor.fill('## Versión editada\n\nTexto nuevo de la prueba.')
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Página guardada.')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Versión editada' })).toBeVisible()

  await page.getByRole('button', { name: /Versión 1/ }).click()
  await expect(page.getByText('Estás viendo la versión 1.')).toBeVisible()
  page.once('dialog', (d) => void d.accept())
  await page.getByRole('button', { name: 'Recuperar esta versión' }).click()
  await expect(page.getByText(/Se recuperó la versión 1/)).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Flujos críticos' })).toBeVisible()

  page.once('dialog', (d) => void d.accept())
  await page.getByRole('button', { name: 'Borrar' }).click()
  await expect(page).toHaveURL(/\/documentacion$/)
})

test('el formulario público se envía sin sesión y crea la incidencia', async ({ page, browser }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/formularios')
  const row = page.locator('tr', { hasText: 'Reporte de errores del portal' })
  await expect(row).toBeVisible({ timeout: 45_000 })
  const url = (await row.getByRole('link', { name: 'Ver enlace' }).getAttribute('href'))!
  const path = new URL(url).pathname

  const guest = await browser.newContext()
  const g = await guest.newPage()
  await g.goto(path)
  await expect(g.getByRole('heading', { name: 'Reporte de errores del portal' })).toBeVisible({ timeout: 30_000 })
  await g.getByLabel('Qué pasó').fill('El botón de pagar no responde (prueba e2e)')
  await g.getByLabel('Pantalla').selectOption('Pagos')
  await g.getByLabel('Correo de contacto').fill('cliente@example.com')
  await g.waitForTimeout(3500) // tiempo mínimo de llenado contra robots
  await g.getByRole('button', { name: 'Enviar' }).click()
  await expect(g.getByText('Gracias, recibimos tu envío.')).toBeVisible({ timeout: 30_000 })
  await guest.close()

  await page.goto('/proyectos/PCL/lista')
  await expect(page.getByText(/Reporte de errores del portal: El botón de pagar/).first()).toBeVisible({ timeout: 30_000 })
  for (const n of await issuesWith(page, '(prueba e2e)')) await apiDelete(page, `/api/proyectos/PCL/incidencias/${n}`)
})

test('importa un CSV de 2 filas con vista previa', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/importar')
  const csv = 'Código;Tipo;Título;Prioridad\n;Tarea;Importada e2e uno;Media\n;Tarea;Importada e2e dos;Baja\n'
  await page.getByLabel('Archivo a importar').setInputFiles({ name: 'importar.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) })
  await page.getByRole('button', { name: 'Ver vista previa' }).click()
  await expect(page.getByText('Importada e2e uno')).toBeVisible({ timeout: 30_000 })
  await page.getByRole('button', { name: 'Importar 2 filas' }).click()
  await expect(page.getByText('Listo: 2 nuevas y 0 actualizadas.')).toBeVisible()
  for (const n of await issuesWith(page, 'Importada e2e')) await apiDelete(page, `/api/proyectos/PCL/incidencias/${n}`)
})
