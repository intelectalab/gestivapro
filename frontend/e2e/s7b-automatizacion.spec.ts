import { expect, test, type Page } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'automatización y plantillas se prueban en escritorio; el celular se revisa con capturas')

/** Llama a la API con la sesión del navegador (cookie y token CSRF), como lo hace la aplicación. */
async function apiCall<T = unknown>(page: Page, method: string, url: string, body?: unknown): Promise<{ status: number; json: T }> {
  return page.evaluate(
    async ([m, u, b]) => {
      const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
      const r = await fetch(`/api${u}`, { method: m as string, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token }, body: b ? JSON.stringify(b) : undefined })
      return { status: r.status, json: await r.json().catch(() => null) }
    },
    [method, url, body] as const,
  ) as Promise<{ status: number; json: T }>
}

test('regla «bug crítico → asignar al líder»: se crea un bug crítico y queda asignado a la líder', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/configuracion/automatizacion')
  await expect(page.getByRole('heading', { name: 'Automatización' }).first()).toBeVisible()
  await expect(page.getByText('Asignar bugs críticos')).toBeVisible() // la regla de la demostración

  const name = `Prueba bug crítico ${Date.now() % 100000}`
  await page.getByRole('button', { name: 'Nueva regla' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nombre').fill(name)
  await dialog.getByLabel('Cuando').selectOption({ label: 'Se crea una incidencia' })
  await dialog.getByLabel('Tipo').selectOption({ label: 'Bug' })
  await dialog.getByLabel('Prioridad').selectOption({ label: 'Crítica' })
  await dialog.getByLabel('Acción 1').selectOption({ label: 'Asignar al líder del proyecto' })
  await dialog.getByRole('button', { name: 'Guardar regla' }).click()
  await expect(page.getByText('Regla creada.')).toBeVisible()
  await expect(page.getByRole('cell', { name, exact: true })).toBeVisible()

  // Se crea el bug crítico sin responsable: la regla lo asigna a la líder (Carla).
  const types = await apiCall<{ data: { id: number; key: string }[] }>(page, 'GET', '/org/tipos')
  const bug = types.json.data.find((t) => t.key === 'bug')!.id
  const created = await apiCall<{ data: { number: number } }>(page, 'POST', '/proyectos/PCL/incidencias', { type_id: bug, title: `Bug crítico de prueba ${name}`, priority: 'critica' })
  expect(created.status).toBe(201)
  const number = created.json.data.number
  await page.goto(`/proyectos/PCL/incidencias/${number}`)
  await page.getByRole('tab', { name: 'Actividad' }).click()
  await expect(page.getByText(/Regla «.*»: asignó PCL-\d+ a Carla Mendoza/).first()).toBeVisible()
  const issue = await apiCall<{ data: { assignee: { name: string } | null } }>(page, 'GET', `/proyectos/PCL/incidencias/${number}`)
  expect(issue.json.data.assignee?.name).toBe('Carla Mendoza')

  // Se deja todo como estaba.
  expect((await apiCall(page, 'DELETE', `/proyectos/PCL/incidencias/${number}`)).status).toBe(200)
  await page.goto('/proyectos/PCL/configuracion/automatizacion')
  page.once('dialog', (d) => void d.accept())
  await page.getByRole('row', { name: new RegExp(name) }).getByRole('button', { name: 'Quitar' }).click()
  await expect(page.getByText('Regla quitada.')).toBeVisible()
  await expect(page.getByRole('cell', { name, exact: true })).toHaveCount(0)
})

test('mencionar a Rocío en un comentario: le llega el aviso «te mencionó»', async ({ page }) => {
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/incidencias/87')
  const box = page.getByLabel('Comentario')
  await box.click()
  await box.pressSequentially('Revisa esto por favor @roc')
  await page.getByRole('listbox', { name: 'Personas para mencionar' }).getByRole('option', { name: 'Rocío Quispe' }).click()
  await expect(box).toHaveValue(/@\[Rocío Quispe\]\(user:\d+\) $/)
  await page.getByRole('button', { name: 'Comentar' }).click()
  const comment = page.locator('.md').filter({ hasText: 'Revisa esto por favor' }).last()
  await expect(comment.locator('.mention')).toHaveText('@Rocío Quispe')

  await page.context().clearCookies()
  await login(page, 'rocio@gsc.test')
  await page.getByRole('button', { name: /^Notificaciones/ }).click()
  await expect(page.getByRole('dialog', { name: 'Avisos recientes' }).getByText(/Carla Mendoza te mencionó en PCL-87/).first()).toBeVisible()

  // Se borra el comentario de prueba.
  await page.context().clearCookies()
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/incidencias/87')
  const mine = page.locator('div').filter({ has: page.locator('.md', { hasText: 'Revisa esto por favor' }) }).filter({ has: page.getByRole('button', { name: 'Borrar' }) }).last()
  await mine.getByRole('button', { name: 'Borrar' }).click()
  await expect(page.locator('.md', { hasText: 'Revisa esto por favor' })).toHaveCount(0)
})

test('seguir y dejar de seguir una incidencia', async ({ page }) => {
  await login(page, 'rocio@gsc.test')
  await page.goto('/proyectos/PCL/incidencias/85')
  const follow = page.getByRole('button', { name: /^(Seguir|Dejar de seguir)$/ })
  await expect(follow).toBeVisible({ timeout: 45_000 })
  if ((await follow.textContent()) === 'Dejar de seguir') {
    await follow.click()
    await expect(page.getByRole('button', { name: 'Seguir', exact: true })).toBeVisible()
  }
  await page.getByRole('button', { name: 'Seguir', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Dejar de seguir' })).toBeVisible()
  await page.getByRole('button', { name: 'Dejar de seguir' }).click()
  await expect(page.getByRole('button', { name: 'Seguir', exact: true })).toBeVisible()
})

test('plantilla «Te asignaron una incidencia»: editar, ver la vista previa y restablecer', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/plantillas-correo')
  await page.getByRole('button', { name: 'Editar Te asignaron una incidencia' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Asunto').fill('Nueva tarea para ti: {clave}')
  await expect(dialog.getByLabel('Vista previa')).toContainText('Nueva tarea para ti: PCL-87')
  await dialog.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Plantilla guardada.')).toBeVisible()
  await expect(page.getByRole('row', { name: /Te asignaron una incidencia/ })).toContainText('Propia')

  await page.getByRole('button', { name: 'Editar Te asignaron una incidencia' }).click()
  page.once('dialog', (d) => void d.accept())
  await page.getByRole('dialog').getByRole('button', { name: 'Restablecer' }).click()
  await expect(page.getByText('Plantilla restablecida.')).toBeVisible()
  await expect(page.getByRole('row', { name: /Te asignaron una incidencia/ })).not.toContainText('Propia')

  // Una plantilla de seguridad avisa que el código lo pone el sistema.
  await page.getByRole('button', { name: 'Editar Código de ingreso' }).click()
  await expect(page.getByRole('dialog').getByText(/el código o el enlace lo agrega siempre el sistema/)).toBeVisible()
})

test('recordatorios de la organización', async ({ page }) => {
  await login(page, 'maximo@gsc.test')
  await page.goto('/configuracion/recordatorios')
  await expect(page.getByLabel('Resumen de mis tareas')).toHaveValue('diario')
  await page.getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByText('Recordatorios guardados.')).toBeVisible()
})
