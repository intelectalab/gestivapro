import { ARTICLES, type HelpArticle } from './articles'

/**
 * S48 (AYU-01, decisión S48-5) · Índice de los artículos del Centro de ayuda para el servidor: el asistente de ayuda solo
 * responde con este texto (RN-239), nunca con texto que llegue desde el navegador. Se guarda en
 * backend/resources/help/articles.json con `npm run help:index` y una prueba avisa si quedó desactualizado.
 */
export type IndexedArticle = { slug: string; title: string; cat: string; aud: string; text: string }

export function articleText(a: HelpArticle): string {
  return [a.intro, ...a.steps.map((s, i) => `${i + 1}. ${s}`), `Si algo falla: ${a.fail}`].join('\n')
}

export function buildHelpIndex(list: HelpArticle[] = ARTICLES): IndexedArticle[] {
  return list.map((a) => ({ slug: a.slug, title: a.title, cat: a.cat, aud: a.aud, text: articleText(a) }))
}

export function helpIndexJson(): string {
  return `${JSON.stringify(buildHelpIndex(), null, 1)}\n`
}
