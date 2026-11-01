import { toCsv } from '../../lib/csv'

describe('exportar a CSV', () => {
  it('separa con punto y coma y escapa comillas', () => {
    expect(toCsv([['PCL-1', 'Dice "hola"; adiós']])).toBe('﻿PCL-1;"Dice ""hola""; adiós"')
  })

  it('no deja que un título se ejecute como fórmula en Excel', () => {
    expect(toCsv([['=HYPERLINK("http://malo")']])).toContain(`'=HYPERLINK`)
    expect(toCsv([['@SUM(A1)']])).toBe("﻿'@SUM(A1)")
  })
})
