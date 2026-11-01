import type { Page } from '@playwright/test'
// La lógica de ingreso de demostración es la misma que usa el manual.
import { demoLogin, PEOPLE as DEMO_PEOPLE } from '../scripts/demo.mjs'

export const PEOPLE = DEMO_PEOPLE as { superadmin: string; usuario: string; revision: string; adminAndina: string }

/** Ingresa con la persona de demostración, completando el segundo factor. */
export async function login(page: Page, email: string): Promise<void> {
  await demoLogin(page, email)
}
