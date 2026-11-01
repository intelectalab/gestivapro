import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'los hallazgos se prueban en escritorio; el celular se revisa con capturas')

test('la líder filtra los críticos, abre la inyección SQL, la reasigna y ve la incidencia vinculada', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page, 'carla@gsc.test')

  // Desde el Resumen de Seguridad, los críticos llevan a la lista filtrada
  await page.goto('/proyectos/PCL/seguridad')
  await page.getByRole('link', { name: /Críticos abiertos/ }).click()
  await expect(page).toHaveURL(/hallazgos\?priority=critica/)
  await expect(page.getByRole('combobox', { name: 'Prioridad' })).toHaveValue('critica')
  const rows = page.locator('table.t tbody tr')
  await expect(rows.first()).toContainText('Crítica')
  await expect(page.locator('table.t tbody')).not.toContainText('Alta')

  // Ficha: explicación en español, punto que bloquea e incidencia vinculada
  await page.getByRole('link', { name: 'Consulta SQL armada con datos del usuario' }).click()
  await expect(page.getByText('CWE-89 Inyección SQL')).toBeVisible()
  await expect(page.getByText('Bloquea S4 del Estándar mínimo')).toBeVisible()
  await expect(page.getByRole('link', { name: 'PCL-87' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Pedir sugerencia al asistente' })).toBeVisible() // S12: la líder puede pedir sugerencia (sale el aviso si el asistente está apagado)

  // Reasignar y volver a dejarlo como estaba (queda en el historial)
  const owner = page.getByRole('combobox', { name: 'Responsable' })
  await owner.selectOption({ label: 'Carla Mendoza' })
  await expect(page.getByText('Hallazgo guardado.')).toBeVisible()
  await expect(page.getByText('Asignó a Carla Mendoza').first()).toBeVisible()
  await owner.selectOption({ label: 'Luis Paredes' })
  await expect(page.getByText('Asignó a Luis Paredes').first()).toBeVisible()

  // La decisión exige justificación
  await page.getByRole('button', { name: 'Falso positivo o riesgo aceptado' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('button', { name: 'Guardar decisión' }).click()
  await expect(dialog.getByText('La justificación es obligatoria.')).toBeVisible()
  await dialog.getByRole('button', { name: 'Cancelar' }).click()
})

test('el desarrollador atiende hallazgos pero no puede aceptar riesgos', async ({ page }) => {
  await login(page, 'luis@gsc.test')
  await page.goto('/proyectos/PCL/seguridad/hallazgos?sla=vencidos')
  await expect(page.getByRole('combobox', { name: 'Plazo' })).toHaveValue('vencidos')
  await expect(page.locator('table.t tbody tr').first()).toContainText('Venció hace')
  await page.goto('/proyectos/PCL/seguridad/hallazgos')
  await page.getByRole('link', { name: 'Consulta SQL armada con datos del usuario' }).click()
  await expect(page.getByText('CWE-89 Inyección SQL')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Marcar corregido' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Falso positivo o riesgo aceptado' })).toHaveCount(0)
})
