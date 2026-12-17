import { useState } from 'react'
import { Notice, Toast } from '../../components/feedback'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { notifyAppearanceChanged } from '../../lib/useAppearance'
import { CodeModal } from './PaymentsPage'
import { PlatformLayout } from './PlatformPages'

/**
 * S46 (OPI-01) · Plataforma › General: modo de la instalación. En «Uso interno» se ocultan el registro, la prueba
 * gratuita, Plan y pagos, Cobros y facturación y Negocio y planes (responden 404), sin borrar sus datos.
 */
type Mode = 'interna' | 'saas'
type General = { mode: Mode; modes: Record<Mode, string> }

const HIDDEN = ['El registro público y la prueba gratuita', 'Plan y pagos de cada organización', 'Negocio y planes', 'Cobros y facturación (Mercado Pago y Mifact)', 'Los textos legales del registro', 'Los cobros programados de cada día']

export function PlatformGeneralPage() {
  const { data, error, reload } = useApi<General>('/plataforma/general')
  const [target, setTarget] = useState<Mode | null>(null)
  const [modalError, setModalError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  const confirm = async (code: string) => {
    if (!target) return
    setBusy(true)
    setModalError(null)
    try {
      const { data: res } = await api.put<{ message: string }>('/plataforma/general', { mode: target, code })
      setToast(res.message)
      setTarget(null)
      await reload()
      notifyAppearanceChanged() // el menú y las pestañas cambian sin recargar
    } catch (e) {
      setModalError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  if (error && !data) {
    return <PlatformLayout title="General" intro=""><Notice>{error}</Notice></PlatformLayout>
  }
  const internal = data?.mode === 'interna'
  const other: Mode = internal ? 'saas' : 'interna'

  return (
    <PlatformLayout title="General" intro="Cómo se usa esta instalación. Solo el superadministrador lo cambia, con su segundo factor, y el cambio queda en la bitácora.">
      <Card title="Modo de la instalación">
        {data ? (
          <div style={{ display: 'grid', gap: 12 }}>
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <span>Modo actual:</span>
              <Chip tone={internal ? 'ok' : 'media'}>{data.modes[data.mode]}</Chip>
            </div>
            <p style={{ margin: 0 }}>
              {internal
                ? 'La empresa usa GestivaPro para supervisar sus propios proyectos. Lo comercial está oculto y sus direcciones responden «no existe»; nada se borró.'
                : 'GestivaPro se ofrece a clientes: registro, prueba gratuita, planes y cobros están disponibles.'}
            </p>
            <div>
              <p style={{ margin: '0 0 6px', fontWeight: 600 }}>{internal ? 'Oculto mientras esté en uso interno:' : 'Al pasar a uso interno se ocultan:'}</p>
              <ul style={{ margin: 0, paddingLeft: 20 }}>
                {HIDDEN.map((h) => <li key={h}>{h}</li>)}
              </ul>
            </div>
            <Notice tone="info">Los planes, pagos y comprobantes que ya existen se conservan y vuelven a verse igual si cambias a SaaS. Ninguna cuenta queda en solo lectura mientras esté en uso interno.</Notice>
            <div>
              <Button variant="primary" disabled={busy} onClick={() => { setModalError(null); setTarget(other) }}>
                {internal ? 'Pasar a SaaS' : 'Pasar a uso interno'}
              </Button>
            </div>
          </div>
        ) : (
          <p className="muted">Cargando…</p>
        )}
      </Card>
      <CodeModal
        title={target === 'interna' ? 'Pasar a uso interno' : 'Pasar a SaaS'}
        note="El modo de la instalación solo se cambia con el segundo factor. El cambio queda en la bitácora."
        open={target !== null} busy={busy} error={modalError} onClose={() => setTarget(null)} onConfirm={(code) => void confirm(code)}
      />
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
