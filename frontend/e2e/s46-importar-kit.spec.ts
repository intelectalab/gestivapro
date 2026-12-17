import { resolve } from 'node:path'
import { expect, test } from '@playwright/test'
import { login, PEOPLE } from './helpers'

/**
 * S46 (KIT-01, KIT-02) · Importar kit: la vista previa del CSV de Jira de un kit muestra épicas, historias, criterios,
 * dependencias y errores por fila. Solo se revisa la vista previa (no se importa) para no cambiar los datos de
 * demostración; importar y reimportar se prueban en el backend (KitImportTest).
 */
test.skip(({ isMobile }) => isMobile, 'la importación se prueba en escritorio; el celular se revisa con capturas')

const fixture = (name: string) => resolve(process.cwd(), '../backend/tests/fixtures/kits', name)

test('importar kit: vista previa de la muestra y errores de un archivo incompleto', async ({ page }) => {
  await login(page, PEOPLE.lider)
  await page.goto('/proyectos/PCL/importar-kit')
  await expect(page.getByRole('heading', { level: 1, name: 'Importar kit' })).toBeVisible({ timeout: 20000 })
  await expect(page.getByRole('link', { name: 'Importar kit' })).toBeVisible()

  await page.getByLabel('Versión del kit').fill('1.9')
  await page.getByLabel('CSV del kit').setInputFiles(fixture('kit-jira-muestra.csv'))
  await page.getByRole('button', { name: 'Ver vista previa' }).click()
  const summary = page.getByRole('group', { name: 'Resumen de la vista previa' })
  await expect(summary.getByText('6 nuevas')).toBeVisible({ timeout: 20000 })
  await expect(summary.getByText('Sin errores')).toBeVisible()
  await expect(page.getByText(/1 épica y 5 historias \(5 con código\)/)).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'TEC-01' })).toContainText('Nueva')
  await expect(page.getByRole('button', { name: 'Importar el kit' })).toBeEnabled()

  // Un archivo con dependencias que no están: errores por fila y no se puede importar.
  await page.getByLabel('CSV del kit').setInputFiles(fixture('kit-jira-con-error.csv'))
  await page.getByRole('button', { name: 'Ver vista previa' }).click()
  await expect(summary.getByText(/errores?$/)).toBeVisible({ timeout: 20000 })
  await page.getByRole('group', { name: 'Filtrar filas' }).getByRole('button', { name: 'Con errores' }).click()
  await expect(page.getByRole('row').filter({ hasText: 'SEC-03' })).toContainText('no están en el archivo')
  await expect(page.getByRole('button', { name: 'Importar el kit' })).toBeDisabled()
  await expect(page.getByText('Corrige los errores en el archivo y vuelve a subirlo.')).toBeVisible()
})
