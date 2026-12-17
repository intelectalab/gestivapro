import { describe, expect, it } from 'vitest'
import { ARTICLES } from './articles'
import { rankArticles } from './rank'

describe('artículos que más se parecen a una pregunta (S48, AYU-01)', () => {
  it('«¿cómo importo un kit?» trae primero «Importar el backlog de un kit»', () => {
    expect(rankArticles(ARTICLES, '¿Cómo importo un kit de Jira?')[0]?.slug).toBe('importar-un-kit')
  })
  it('una pregunta sin palabras útiles no trae nada', () => {
    expect(rankArticles(ARTICLES, '¿cómo?')).toEqual([])
  })
})
