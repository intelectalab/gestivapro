/**
 * Acceso a las personas de demostración (php artisan tfa:demo) para el manual y las pruebas.
 * La contraseña y la clave 2FA se leen de backend/.env: nunca se escriben en el código.
 */
import { createHmac } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const ENV_FILE = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'backend', '.env')

function readEnv() {
  const text = readFileSync(ENV_FILE, 'utf8')
  return Object.fromEntries(
    text
      .split(/\r?\n/)
      .filter((l) => /^[A-Z_]+=/.test(l))
      .map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]),
  )
}

const env = readEnv()
export const DEMO_PASSWORD = env.DEMO_PASSWORD ?? ''
const SECRET = (env.DEMO_TOTP_SECRET ?? '').toUpperCase()

export const PEOPLE = {
  superadmin: 'maximo@gsc.test',
  usuario: 'carla@gsc.test',
  revision: 'ricardo@gsc.test',
  adminAndina: 'admin@andina.test',
  lider: 'carla@gsc.test',
  dev: 'luis@gsc.test',
  qa: 'rocio@gsc.test',
  auditor: 'rosa@gsc.test',
  revisor: 'pedro@gsc.test',
  clienteAuditado: 'elena@gsc.test',
}

function base32(secret) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
  let bits = ''
  for (const c of secret) bits += alphabet.indexOf(c).toString(2).padStart(5, '0')
  return Buffer.from((bits.match(/.{8}/g) ?? []).map((b) => parseInt(b, 2)))
}

export const currentStep = () => Math.floor(Date.now() / 1000 / 30)

/** Código de la app autenticadora (RFC 6238) para la clave de demostración. */
export function totp(step = currentStep()) {
  const msg = Buffer.alloc(8)
  msg.writeBigUInt64BE(BigInt(step))
  const hash = createHmac('sha1', base32(SECRET)).update(msg).digest()
  const o = hash[19] & 0x0f
  const value = ((hash[o] & 0x7f) << 24) | (hash[o + 1] << 16) | (hash[o + 2] << 8) | hash[o + 3]
  return String(value % 1_000_000).padStart(6, '0')
}

const usedSteps = new Map()

/**
 * Ingresa con una persona de demostración en una página de Playwright. El sistema no acepta
 * dos veces el mismo código: si ya se usó, espera al siguiente.
 */
export async function demoLogin(page, email) {
  await page.goto('/ingresar')
  await page.getByLabel('Correo').fill(email)
  await page.getByLabel('Contraseña').fill(DEMO_PASSWORD)
  await page.getByRole('button', { name: 'Ingresar' }).click()
  await page.getByRole('heading', { name: 'Segundo factor' }).waitFor()

  const dashboard = page.getByRole('heading', { name: 'Dashboard' })
  for (let attempt = 0; attempt < 3; attempt++) {
    const last = usedSteps.get(email) ?? -1
    if (currentStep() <= last) await page.waitForTimeout((last + 1) * 30_000 - Date.now() + 500)
    usedSteps.set(email, currentStep())
    await page.getByLabel('Código de la app autenticadora').fill(totp())
    await page.getByRole('button', { name: 'Verificar' }).click()
    const result = await Promise.race([
      dashboard.waitFor({ timeout: 10_000 }).then(() => 'ok'),
      page.getByText('El código no es correcto').waitFor({ timeout: 10_000 }).then(() => 'reused'),
    ])
    if (result === 'ok') return
  }
  await dashboard.waitFor()
}
