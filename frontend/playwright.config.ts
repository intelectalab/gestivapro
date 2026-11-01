import { defineConfig, devices } from '@playwright/test'

/**
 * Pruebas en navegador. Si el backend (8000) y el frontend (5173) ya están corriendo, se usan;
 * si no, Playwright los levanta.
 */
export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1,
  reporter: [['list']],
  timeout: 90_000,
  use: {
    baseURL: 'http://localhost:5173',
    locale: 'es-PE',
    timezoneId: 'America/Lima',
  },
  projects: [
    { name: 'escritorio', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 820 } } },
    { name: 'celular', use: { ...devices['Pixel 7'] } },
  ],
  webServer: [
    { command: 'php ../backend/artisan serve --host=127.0.0.1 --port=8000', url: 'http://127.0.0.1:8000/api/estado', reuseExistingServer: true },
    { command: 'npm run dev', url: 'http://localhost:5173', reuseExistingServer: true },
  ],
})
