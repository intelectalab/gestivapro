import { fireEvent, render, screen } from '@testing-library/react'
import { ThemeToggle } from './ThemeToggle'
import { storedTheme } from '../lib/theme'

describe('botón de modo claro y oscuro', () => {
  it('sin sesión cambia el tema y lo recuerda en el navegador', () => {
    document.documentElement.dataset.theme = 'light'
    render(<ThemeToggle />)

    fireEvent.click(screen.getByRole('button', { name: 'Cambiar a modo oscuro' }))
    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(storedTheme()).toBe('oscuro')

    fireEvent.click(screen.getByRole('button', { name: 'Cambiar a modo claro' }))
    expect(document.documentElement.dataset.theme).toBe('light')
    expect(storedTheme()).toBe('claro')
  })
})
