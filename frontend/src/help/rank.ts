import type { HelpArticle } from './articles'

/**
 * S48 (AYU-01) · Los artículos que más se parecen a una pregunta escrita como se habla («¿cómo importo un kit?»): compara la
 * raíz de cada palabra (importo e importar comparten «impor»), sin las palabras que no dicen nada. Funciona sin IA.
 */
const STOP = new Set(['como', 'que', 'donde', 'cual', 'cuales', 'para', 'por', 'con', 'una', 'uno', 'los', 'las', 'del', 'mis', 'tus', 'sus', 'esta', 'este', 'esto', 'hay', 'puedo', 'quiero', 'hago', 'veo', 'sistema', 'gestivapro', 'pantalla'])
const norm = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()

export function rankArticles(list: HelpArticle[], question: string, limit = 3): HelpArticle[] {
  const words = [...new Set(norm(question).split(/[^a-z0-9ñ]+/).filter((w) => w.length >= 3 && !STOP.has(w)).map((w) => w.slice(0, Math.max(3, Math.min(6, w.length - 1)))))]
  if (words.length === 0) return []
  return list
    .map((a) => {
      const title = norm(a.title)
      const text = norm([a.intro, ...a.steps, a.fail].join(' '))
      const score = words.reduce((sum, w) => sum + (title.includes(w) ? 4 : 0) + Math.min(3, text.split(w).length - 1), 0)
      return { a, score }
    })
    .filter((x) => x.score > 0)
    .sort((x, y) => y.score - x.score)
    .slice(0, limit)
    .map((x) => x.a)
}
