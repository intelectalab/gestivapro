/// <reference types="vitest/config" />
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// En desarrollo, /api y /sanctum se pasan al backend de Laravel: así la aplicación y la API
// comparten origen y la sesión viaja en una cookie protegida (sin tokens en el navegador).
// Si otro proyecto ocupa los puertos de siempre: VITE_PORT y BACKEND_URL (por ejemplo 5180 y http://127.0.0.1:8010).
const backend = process.env.BACKEND_URL ?? 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: Number(process.env.VITE_PORT ?? 5173),
    strictPort: true,
    proxy: {
      '/api': backend,
      '/sanctum': backend,
    },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
  },
})
