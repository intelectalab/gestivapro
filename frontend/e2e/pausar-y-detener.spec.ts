import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'
import { login } from './helpers'

test.skip(({ isMobile }) => isMobile, 'se prueba en escritorio')

// D-TAR · La demo no tiene IA activa: se simula un análisis en curso y lo que responde el servidor a cada botón.
type State = { status: string; calls: string[]; findings: Record<string, number> }

async function fakeRun(page: Page): Promise<State> {
  const state: State = { status: 'corriendo', calls: [], findings: {} }
  await page.route(/\/api\/proyectos\/PCL\/verificacion-ia(\/9914.*)?$/, async (route) => {
    const request = route.request()
    const path = new URL(request.url()).pathname
    if (request.method() === 'GET' && !path.includes('/9914')) {
      const response = await route.fetch()
      const json = await response.json()
      const base = json.data.runs[0]
      json.data.runs = state.status === 'eliminado' ? [] : [{
        ...base, id: 9914, kind: 'completa', status: state.status, scope: { focus: 'codigo' }, parts_total: 101, parts_done: 40, tokens_used: 980000, spent_usd: 3.2, sending: 10, error: null,
        summary: { ...base.summary, verdicts: {}, opinions: {}, consensus: {}, findings: state.findings, part_errors: [] },
      }]
      return route.fulfill({ response, json })
    }
    const action = request.method() === 'DELETE' ? 'eliminar' : path.split('/').pop()!
    state.calls.push(action)
    if (action === 'detener') state.findings = { alta: 12 }
    state.status = ({ pausar: 'pausado', reanudar: 'corriendo', detener: 'cancelado', eliminar: 'eliminado' } as Record<string, string>)[action]
    return route.fulfill({ json: { message: `Hecho: ${action}` } })
  })
  return state
}

async function walk(page: Page, state: State, shot: string) {
  const row = page.getByRole('row').filter({ has: page.getByRole('button', { name: /el análisis 9914/ }).first() })
  await expect(row.getByText('Revisando')).toBeVisible({ timeout: 20000 })
  await row.getByRole('button', { name: 'Pausar el análisis 9914' }).click()
  await expect(row.getByText('En pausa')).toBeVisible()
  await row.screenshot({ path: test.info().outputPath(`${shot}.png`) })
  await row.getByRole('button', { name: 'Reanudar el análisis 9914' }).click()
  await expect(row.getByText('Revisando')).toBeVisible()

  // Detener dice cuánto va gastado; si se cancela el aviso, no pasa nada.
  let text = ''
  page.once('dialog', (d) => { text = d.message(); void d.dismiss() })
  await row.getByRole('button', { name: 'Detener el análisis 9914' }).click()
  await expect.poll(() => text).toContain('US$ 3.20')
  expect(text).toContain('10 partes ya enviadas')
  expect(state.calls).toEqual(['pausar', 'reanudar'])
  page.once('dialog', (d) => void d.accept())
  await row.getByRole('button', { name: 'Detener el análisis 9914' }).click()
  await expect(row.getByText('Detenida')).toBeVisible()
  await expect(row.getByRole('link', { name: 'Descargar el PDF del análisis 9914' })).toBeVisible() // quedó con observaciones
  await expect(row.getByRole('button', { name: 'Pausar el análisis 9914' })).toBeHidden()

  page.once('dialog', (d) => { text = d.message(); void d.accept() })
  await row.getByRole('button', { name: 'Eliminar el análisis 9914' }).click()
  await expect(page.getByRole('button', { name: /el análisis 9914/ })).toHaveCount(0)
  expect(text).toContain('No se puede deshacer')
  expect(state.calls).toEqual(['pausar', 'reanudar', 'detener', 'eliminar'])
}

test('en Análisis con IA se pausa, reanuda, detiene y elimina desde la fila', async ({ page }) => {
  const state = await fakeRun(page)
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  await walk(page, state, 'analisis')
})

test('en Perfiles y escaneos están los mismos botones', async ({ page }) => {
  const state = await fakeRun(page)
  await login(page, 'carla@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/escaneos')
  await walk(page, state, 'escaneos')
})

test('quien no puede correr análisis no ve los botones', async ({ page }) => {
  await fakeRun(page)
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/verificacion-ia')
  await expect(page.getByText('Revisando').first()).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('button', { name: /(Pausar|Detener|Eliminar) el análisis/ })).toHaveCount(0)
})
