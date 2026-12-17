// S48 (AYU-01): vuelve a generar backend/resources/help/articles.json desde src/help/articles.ts.
import { spawnSync } from 'node:child_process'
const r = spawnSync('npx', ['vitest', 'run', 'src/help/helpIndex.test.ts'], { stdio: 'inherit', shell: true, env: { ...process.env, HELP_INDEX_WRITE: '1' } })
process.exit(r.status ?? 1)
