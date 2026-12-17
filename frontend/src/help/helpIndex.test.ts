import { readFileSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { helpIndexJson } from './helpIndex'

const FILE = resolve(__dirname, '../../../backend/resources/help/articles.json')

describe('índice de ayuda del servidor (S48, AYU-01)', () => {
  it('está al día con los artículos (si falla: npm run help:index)', () => {
    const json = helpIndexJson()
    if (process.env.HELP_INDEX_WRITE === '1') writeFileSync(FILE, json)
    expect(readFileSync(FILE, 'utf8').replace(/\r\n/g, '\n')).toBe(json)
  })
})
