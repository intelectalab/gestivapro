import { Component, type ReactNode } from 'react'

/**
 * S36 · D-36-5: si una sección que se carga a pedido no llega ni después de recargar (por ejemplo, sin
 * conexión), se muestra este aviso en lugar de dejar la pantalla en blanco.
 */
export class PageErrorBoundary extends Component<{ children: ReactNode }, { failed: boolean }> {
  state = { failed: false }

  static getDerivedStateFromError(): { failed: boolean } {
    return { failed: true }
  }

  render(): ReactNode {
    if (!this.state.failed) return this.props.children
    return (
      <div role="alert" style={{ minHeight: '100vh', display: 'grid', placeItems: 'center', padding: 16, textAlign: 'center' }}>
        <div>
          <p style={{ fontWeight: 600, marginBottom: 6 }}>No pudimos abrir esta pantalla.</p>
          <p className="muted" style={{ marginBottom: 14 }}>Puede haber una versión nueva de GestivaPro o un problema de conexión.</p>
          <button type="button" className="btn p" onClick={() => window.location.reload()}>Recargar</button>
        </div>
      </div>
    )
  }
}
