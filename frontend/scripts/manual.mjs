/**
 * Genera el manual de uso por rol en Word (docs/manual/*.docx) con capturas reales.
 * Uso: con el backend y el frontend corriendo, `npm run manual` (desde la raíz o desde frontend/).
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'
import { AlignmentType, Document, HeadingLevel, ImageRun, Packer, Paragraph, TableOfContents, TextRun } from 'docx'
import { COMMON, ROLES, SCREENS, VERSION } from './manual-content.mjs'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const OUT = join(ROOT, 'docs', 'manual')
const SHOTS = join(OUT, 'capturas')
const BASE = process.env.MANUAL_URL ?? 'http://localhost:5173'
const WIDTH = 1366
const HEIGHT = 820

async function captureScreens() {
  await mkdir(SHOTS, { recursive: true })
  const browser = await chromium.launch()
  const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT }, locale: 'es-PE' })
  const files = {}
  try {
    for (const [key, screen] of Object.entries(SCREENS)) {
      await page.goto(BASE + screen.path, { waitUntil: 'networkidle' })
      const file = join(SHOTS, `${key}.png`)
      await page.screenshot({ path: file })
      files[key] = file
      console.log(`Captura: ${screen.title}`)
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

async function buildManual(role, shots, today) {
  const children = [
    new Paragraph({ text: `Manual de uso · ${role.name}`, heading: HeadingLevel.TITLE }),
    p(`TaskFlow Audit · versión ${VERSION} · generado el ${today}`, { italics: true }),
    p('Las capturas se toman del sistema real con datos de ejemplo. Los nombres de menús y colores pueden ser otros en tu organización.', { italics: true }),
    new TableOfContents('Contenido', { hyperlink: true, headingStyleRange: '1-2' }),
    new Paragraph({ text: '1. Tu rol', heading: HeadingLevel.HEADING_1 }),
    p(role.intro),
    new Paragraph({ text: '2. Cómo se usa el sistema', heading: HeadingLevel.HEADING_1 }),
  ]

  for (const [i, section] of COMMON.entries()) {
    children.push(new Paragraph({ text: `2.${i + 1} ${section.heading}`, heading: HeadingLevel.HEADING_2 }))
    section.paragraphs.forEach((t) => children.push(p(t)))
    if (section.screen) children.push(await image(shots[section.screen]))
  }

  children.push(new Paragraph({ text: '3. Lo que harás en el sistema', heading: HeadingLevel.HEADING_1 }))
  children.push(p('Estas funciones se agregan al manual, con sus pasos y capturas, a medida que se terminan:'))
  role.coming.forEach(([what, sprint]) => children.push(new Paragraph({ text: `${what} (sprint ${sprint})`, bullet: { level: 0 } })))

  const doc = new Document({
    creator: 'TaskFlow Audit',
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
