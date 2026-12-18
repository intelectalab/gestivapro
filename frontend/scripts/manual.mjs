/**
 * Genera el manual de uso por rol en Word (docs/manual/*.docx) con capturas reales.
 * Uso: con el backend y el frontend corriendo y los datos de demostración cargados
 * (php artisan tfa:demo), `npm run manual` desde la raíz o desde frontend/.
 * Para repetir solo algunas capturas y volver a armar los Word con las demás: MANUAL_ONLY=codigo,filtros npm run manual
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'
import { AlignmentType, Document, HeadingLevel, ImageRun, Packer, Paragraph, TableOfContents, TextRun } from 'docx'
import { DEMO_PASSWORD, demoLogin, PEOPLE } from './demo.mjs'
import { COMMON, ROLES, SCREENS, VERSION } from './manual-content.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const OUT = join(ROOT, 'docs', 'manual')
const SHOTS = join(OUT, 'capturas')
const BASE = process.env.MANUAL_URL ?? 'http://localhost:5173'
const ONLY = (process.env.MANUAL_ONLY ?? '').split(',').filter(Boolean)
const WIDTH = 1366
const HEIGHT = 820

/** Acciones que dejan la pantalla lista antes de la captura (nunca muestran claves). */
const PREPARE = {
  // S48 (AYU-01): el panel «Consultas» con los artículos que encuentra para una pregunta.
  async helpDrawer(page) {
    await page.getByRole('button', { name: 'Consultas' }).click()
    await page.getByLabel('Tu consulta').fill('¿Cómo importo un kit?')
    await page.getByRole('button', { name: 'Buscar en la ayuda' }).click()
    await page.getByText('Artículos que pueden servir').waitFor()
  },
  // Ventana «Agregar otra IA» con el botón «Guardar y agregar otra» (no se guarda nada).
  async addReviewer(page) {
    await page.getByRole('button', { name: 'Agregar otra IA' }).click()
    const modal = page.getByRole('dialog', { name: 'Agregar otra IA' })
    await modal.getByLabel('Nombre').fill('IA de otro proveedor')
    await modal.getByRole('combobox', { name: /^Proveedor/ }).selectOption('deepseek')
    await modal.getByRole('button', { name: 'Guardar y agregar otra' }).waitFor()
  },
  // Ventana «Acceso SSH» de un servidor de ejemplo (se registra solo si falta; no se guarda ningún acceso).
  async sshAccess(page) {
    const row = page.getByRole('row', { name: /servidor\.pagos-pcl\.pe/ })
    if ((await row.count()) === 0) {
      await page.getByRole('button', { name: '+ Nuevo activo' }).click()
      const modal = page.getByRole('dialog')
      await modal.getByRole('combobox', { name: /^Tipo/ }).selectOption('servidor')
      await modal.getByLabel('Nombre o IP pública del servidor').fill('servidor.pagos-pcl.pe')
      await modal.getByRole('button', { name: 'Guardar' }).click()
      await page.getByText('Servidor registrado').waitFor({ state: 'visible' })
      await page.getByText('Servidor registrado').waitFor({ state: 'hidden' })
    }
    await row.getByRole('button', { name: 'Acceso SSH' }).click()
    await page.getByRole('dialog', { name: /Acceso SSH/ }).waitFor()
  },
  async usageCard(page) {
    await page.getByText('Consumo por proyecto').scrollIntoViewIfNeeded()
  },
  // S47 (KIT-04): abre el resultado del avance del kit de la demostración (CRM).
  async kitResult(page) {
    await page.getByRole('button', { name: 'Ver resultado' }).first().click()
    await page.getByText('Copiar pendientes para el programador').waitFor()
  },
  // S46 (KIT-01): vista previa de la muestra del kit (no se importa: la demo queda igual).
  async kitPreview(page) {
    await page.getByLabel('Versión del kit').fill('1.9')
    await page.getByLabel('CSV del kit').setInputFiles(join(dirname(fileURLToPath(import.meta.url)), '../../backend/tests/fixtures/kits/kit-jira-muestra.csv'))
    await page.getByRole('button', { name: 'Ver vista previa' }).click()
    await page.getByText('Sin errores').waitFor()
  },
  async mfaStep(page) {
    await page.getByLabel('Correo').fill(PEOPLE.usuario)
    await page.getByLabel('Contraseña').fill(DEMO_PASSWORD)
    await page.getByRole('button', { name: 'Ingresar' }).click()
    await page.getByRole('heading', { name: 'Segundo factor' }).waitFor()
  },
  async userMenu(page) {
    await page.getByRole('button', { name: 'Mi cuenta' }).click()
  },
  async newProject(page) {
    await page.getByRole('button', { name: '+ Nuevo proyecto' }).click()
    await page.getByRole('dialog').getByLabel('Nombre').fill('Portal de Reclamos')
  },
  async newIssue(page) {
    await page.getByRole('button', { name: '+ Nueva incidencia' }).click()
    await page.getByRole('dialog').getByLabel('Título').fill('Exportar reclamos a Excel')
  },
  async openVerification(page) {
    await page.getByRole('button', { name: 'Ver resultado' }).first().click()
    await page.getByText('Cumple en parte').first().waitFor()
  },
  // D-GRA: la tarjeta «Revisión del código» con las opciones de «Cómo revisar» (no se corre nada).
  async bigProject(page) {
    await page.getByRole('heading', { name: 'Revisión del código' }).evaluate((el) => el.scrollIntoView({ block: 'start' }))
    await page.getByRole('group', { name: 'Cómo revisar' }).scrollIntoViewIfNeeded()
  },
  async inviteModal(page) {
    await page.getByRole('button', { name: '+ Invitar usuario' }).click()
    await page.getByRole('dialog').waitFor()
  },
}

async function captureScreens() {
  await mkdir(SHOTS, { recursive: true })
  const browser = await chromium.launch()
  const files = {}
  const groups = new Map()
  for (const [key, screen] of Object.entries(SCREENS)) {
    if (ONLY.length && !ONLY.includes(key)) {
      files[key] = join(SHOTS, `${key}.png`)
      continue
    }
    const who = screen.as ?? ''
    groups.set(who, [...(groups.get(who) ?? []), [key, screen]])
  }

  try {
    for (const [who, screens] of groups) {
      // Una sesión por persona; las capturas sin persona se toman cada una con una sesión limpia.
      const context = who ? await browser.newContext({ baseURL: BASE, viewport: { width: WIDTH, height: HEIGHT }, locale: 'es-PE' }) : null
      if (context) await demoLogin(await context.newPage(), PEOPLE[who])

      for (const [key, screen] of screens) {
        const ctx = context ?? (await browser.newContext({ baseURL: BASE, viewport: { width: WIDTH, height: HEIGHT }, locale: 'es-PE' }))
        const page = context ? context.pages()[0] : await ctx.newPage()
        await page.goto(screen.path, { waitUntil: 'networkidle' })
        if (screen.wait) await page.getByText(screen.wait).first().waitFor({ timeout: 15_000 }).catch(() => console.warn(`No apareció «${screen.wait}» en ${screen.path}`))
        if (screen.prepare) await PREPARE[screen.prepare](page)
        await page.waitForTimeout(300)
        const file = join(SHOTS, `${key}.png`)
        await page.screenshot({ path: file })
        files[key] = file
        if (!context) await ctx.close()
        console.log(`Captura: ${screen.title}`)
      }
      await context?.close()
    }
  } finally {
    await browser.close()
  }
  return files
}

const p = (text, opts = {}) => new Paragraph({ children: [new TextRun({ text, ...opts })], spacing: { after: 120 } })

async function image(file) {
  const width = 600
  return new Paragraph({
    alignment: AlignmentType.CENTER,
    spacing: { after: 200 },
    children: [new ImageRun({ type: 'png', data: await readFile(file), transformation: { width, height: Math.round((width * HEIGHT) / WIDTH) } })],
  })
}

async function addSections(children, number, sections, shots) {
  for (const [i, section] of sections.entries()) {
    children.push(new Paragraph({ text: `${number}.${i + 1} ${section.heading}`, heading: HeadingLevel.HEADING_2 }))
    section.paragraphs.forEach((t) => children.push(p(t)))
    if (section.screen && shots[section.screen]) children.push(await image(shots[section.screen]))
  }
}

async function buildManual(role, shots, today) {
  const children = [
    new Paragraph({ text: `Manual de uso · ${role.name}`, heading: HeadingLevel.TITLE }),
    p(`GestivaPro · versión ${VERSION} · generado el ${today}`, { italics: true }),
    p('Las capturas se toman del sistema real con personas y organizaciones de demostración. Los nombres de menús y colores pueden ser otros en tu organización.', { italics: true }),
    new TableOfContents('Contenido', { hyperlink: true, headingStyleRange: '1-2' }),
    new Paragraph({ text: '1. Tu rol', heading: HeadingLevel.HEADING_1 }),
    p(role.intro),
    new Paragraph({ text: '2. Cómo se usa el sistema', heading: HeadingLevel.HEADING_1 }),
  ]
  await addSections(children, 2, COMMON, shots)

  let next = 3
  if (role.sections.length) {
    children.push(new Paragraph({ text: `${next}. Lo que haces con tu rol`, heading: HeadingLevel.HEADING_1 }))
    await addSections(children, next, role.sections, shots)
    next++
  }

  children.push(new Paragraph({ text: `${next}. Lo que llega en los próximos sprints`, heading: HeadingLevel.HEADING_1 }))
  children.push(p('Estas funciones se agregan al manual, con sus pasos y capturas, a medida que se terminan:'))
  role.coming.forEach(([what, sprint]) => children.push(new Paragraph({ text: `${what} (sprint ${sprint})`, bullet: { level: 0 } })))

  const doc = new Document({
    creator: 'GestivaPro',
    title: `Manual de uso · ${role.name}`,
    features: { updateFields: true },
    styles: { default: { document: { run: { font: 'Calibri', size: 22 } } } },
    sections: [{ children }],
  })
  const file = join(OUT, `${role.file}.docx`)
  await writeFile(file, await Packer.toBuffer(doc))
  console.log(`Manual: ${file}`)
}

const today = new Date().toLocaleDateString('es-PE', { timeZone: 'America/Lima' })
const shots = await captureScreens()
for (const role of ROLES) await buildManual(role, shots, today)
