import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { AppShell } from './AppShell'

describe('armazón de la aplicación', () => {
  it('muestra el menú del prototipo con las opciones nuevas marcadas', () => {
    render(
      <MemoryRouter>
        <AppShell crumb="Proyectos" title="Dashboard">
          contenido
        </AppShell>
      </MemoryRouter>,
    )

    expect(screen.getByRole('heading', { name: 'Dashboard' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Mi trabajo' })).toHaveAttribute('href', '/mi-trabajo')
    expect(screen.getByRole('link', { name: /Entregas/ })).toHaveTextContent('NUEVO')
    expect(screen.getByRole('link', { name: /Auditorías/ })).toHaveTextContent('NUEVO')
  })
})
