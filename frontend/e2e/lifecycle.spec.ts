import { expect, test } from '@playwright/test'
import { login } from './helpers'

test.describe.configure({ mode: 'serial' })
test.skip(({ isMobile }) => isMobile, 'el flujo de ciclo de vida se prueba en escritorio; el celular se revisa con capturas')

const KEY = 'C' + Array.from({ length: 5 }, () => String.fromCharCode(65 + Math.floor(Math.random() * 26))).join('')

test('la líder arma versión y requisito, aprueba la fase, registra un despliegue y lo ve en la trazabilidad', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page, 'carla@gsc.test')

  // Proyecto nuevo: nace con entornos y fases
  await page.goto('/proyectos')
  await page.getByRole('button', { name: '+ Nuevo proyecto' }).click()
  await page.getByRole('dialog').getByLabel('Nombre').fill(`Ciclo ${KEY}`)
  await page.getByRole('dialog').getByLabel('Clave').fill(KEY)
  await page.getByRole('dialog').getByLabel('Plantilla').selectOption('kanban')
  await page.getByRole('button', { name: 'Crear proyecto' }).click()
  await expect(page).toHaveURL(new RegExp(`/proyectos/${KEY}/resumen$`))

  // Versión en curso
  await page.goto(`/proyectos/${KEY}/versiones`)
  await page.getByRole('button', { name: '+ Nueva versión' }).click()
  await page.getByRole('dialog').getByLabel('Nombre').fill('1.0')
  await page.getByRole('dialog').getByLabel('Estado').selectOption('en_curso')
  await page.getByRole('dialog').getByRole('button', { name: 'Guardar' }).click()
  await expect(page.getByRole('cell', { name: '1.0', exact: true })).toBeVisible()

  // Requisito y una tarea que lo cubre, en la versión 1.0
  await page.goto(`/proyectos/${KEY}/resumen`)
  for (const [type, title] of [['Requisito', 'Consulta de saldos'], ['Tarea', 'Pantalla de saldos']]) {
    await page.getByRole('button', { name: '+ Nueva incidencia' }).click()
    await page.getByRole('dialog').getByLabel('Tipo').selectOption({ label: type })
    await page.getByRole('dialog').getByLabel('Título').fill(title)
    await page.getByRole('button', { name: 'Crear y abrir' }).click()
    await expect(page.getByRole('heading', { name: new RegExp(title) })).toBeVisible()
  }
  await page.getByLabel('Versión', { exact: true }).selectOption({ label: '1.0' })
  await page.getByRole('button', { name: `${KEY}-1` }).click()
  await expect(page.getByRole('button', { name: `${KEY}-1` })).toHaveAttribute('aria-pressed', 'true')

  // Ciclo: la puerta manual se aprueba y la fase avanza
  await page.goto(`/proyectos/${KEY}/ciclo`)
  const first = page.getByRole('region', { name: 'Fase Descubrimiento y requisitos' })
  await expect(first.getByText('pendiente')).toBeVisible()
  await first.getByRole('button', { name: 'Aprobar', exact: true }).click()
  await expect(first.getByText('cumple')).toBeVisible()
  page.once('dialog', (d) => void d.accept())
  await first.getByRole('button', { name: 'Aprobar fase y avanzar' }).click()
  await expect(page.getByRole('region', { name: 'Fase Construcción' }).getByText('Bloqueada')).toBeVisible()

  // Despliegue en Staging de la versión 1.0
  await page.goto(`/proyectos/${KEY}/ciclo/entornos`)
  await page.getByRole('button', { name: 'Registrar despliegue' }).click()
  await page.getByRole('dialog').getByLabel('Entorno').selectOption({ label: 'Staging' })
  await page.getByRole('dialog').getByLabel('Versión del proyecto').selectOption({ label: '1.0' })
  await page.getByRole('dialog').getByRole('button', { name: 'Registrar' }).click()
  await expect(page.getByText('Despliegue de 1.0 en Staging registrado.')).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Íntegra' })).toBeVisible()

  // Trazabilidad: requisito → tarea → Staging
  await page.goto(`/proyectos/${KEY}/ciclo/trazabilidad`)
  const row = page.getByRole('row', { name: new RegExp(`${KEY}-1`) })
  await expect(row).toContainText(`${KEY}-2`)
  await expect(row).toContainText('Staging')

  // La bitácora del ciclo lo registró
  await page.goto(`/proyectos/${KEY}/ciclo/bitacora`)
  await expect(page.getByText('Fase «Descubrimiento y requisitos» aprobada; empieza «Construcción»')).toBeVisible()
  await expect(page.getByText(/Desplegó 1.0 en Staging/)).toBeVisible()
})

test('QA ve el código de PCL, pero no la conexión ni puede registrar en Producción', async ({ page }) => {
  await login(page, 'rocio@gsc.test')
  await page.goto('/proyectos/PCL/codigo/pr')
  await expect(page.getByRole('cell', { name: '#212' })).toBeVisible()
  await page.goto('/proyectos/PCL/codigo/conexion')
  await expect(page.getByText('Solo quien administra el proyecto conecta el repositorio')).toBeVisible()
  await page.goto('/proyectos/PCL/ciclo/entornos')
  await expect(page.getByRole('cell', { name: '2.3.0', exact: true }).first()).toBeVisible()
  await expect(page.getByRole('button', { name: 'Registrar despliegue' })).toHaveCount(0)
})
