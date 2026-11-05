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
    expect(screen.getByRole('link', { name: /Entregas/ })).not.toHaveTextContent('NUEVO')
    // S11: «Auditorías» y «Portal del cliente» solo aparecen a quien audita o es cliente auditado.
    expect(screen.queryByRole('link', { name: /Auditorías/ })).not.toBeInTheDocument()
  })

  it('sin logo propio muestra el matraz de IntelectaLab y el nombre de fábrica', () => {
    render(
      <MemoryRouter>
        <AppShell crumb="Proyectos" title="Dashboard">contenido</AppShell>
      </MemoryRouter>,
    )

    const brand = screen.getByRole('link', { name: 'Inicio de Sello de Software' })
    expect(brand).toHaveTextContent('Sello de Software')
    expect(brand.querySelector('svg.default-logo')).not.toBeNull()
    expect(screen.getByRole('button', { name: /Cambiar a modo (oscuro|claro)/ })).toBeInTheDocument()
  })
})
