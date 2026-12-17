import { useState } from 'react'
import { LoadState, Notice, Toast } from '../../components/feedback'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { PlatformLayout } from './PlatformPages'

/**
 * S51 (OPI-02) · Plataforma › Operación: por cola, lo que está en cola, en curso, atrasado (más de 1 hora) y fallido hoy, y
 * cuántas tareas de IA corren a la vez (1 a 4). Si hay atrasos, el superadministrador recibe un aviso una vez por día.
 */
type Queue = { key: string; label: string; waiting: number; running: number; late: number; failed_today: number }
type Data = { queues: Queue[]; workers: number; max_workers: number; late_minutes: number }

export function OperationPage() {
  const page = useApi<Data>('/plataforma/operacion')
  const [toast, setToast] = useState<string | null>(null)
  const d = page.data
  return (
    <PlatformLayout title="Operación" intro="Cómo van las colas de trabajo de toda la instalación. Se actualiza al abrir la pantalla.">
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <Card title="Colas">
            <div className="t-wrap">
              <table className="t">
                <thead><tr><th>Cola</th><th>En cola</th><th>En curso</th><th>Atrasados (más de {d.late_minutes / 60} h)</th><th>Fallidos hoy</th></tr></thead>
                <tbody>
                  {d.queues.map((q) => (
                    <tr key={q.key}>
                      <td>{q.label}</td>
                      <td>{q.waiting}</td>
                      <td>{q.running}</td>
                      <td>{q.late > 0 ? <Chip tone="alta">{q.late}</Chip> : 0}</td>
                      <td>{q.failed_today > 0 ? <Chip tone="crit">{q.failed_today}</Chip> : 0}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <span className="muted" style={{ fontSize: 13 }}>Si hay trabajos atrasados, te llega un aviso una vez por día. Los escaneos esperan a que haya un runner libre: para atender más a la vez, agrega runners en Plataforma › Runners.</span>
            <div><Button small onClick={() => void page.reload()}>Actualizar</Button></div>
          </Card>
          <WorkersCard key={d.workers} data={d} onSaved={(m) => { setToast(m); void page.reload() }} />
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}

function WorkersCard({ data, onSaved }: { data: Data; onSaved: (m: string) => void }) {
  const [workers, setWorkers] = useState(data.workers)
  const [error, setError] = useState<string | null>(null)
  async function save() {
    setError(null)
    try {
      const r = await api.put<{ message: string }>('/plataforma/operacion', { workers })
      onSaved(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  return (
    <Card title="Tareas de IA a la vez">
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
        Cuántos análisis con IA, avances del kit y correcciones corren al mismo tiempo. Más tareas terminan antes, pero usan más memoria del servidor y más cupo del proveedor de IA. Las corridas programadas de los perfiles respetan este número: las que no tienen turno esperan 15 minutos y reintentan hasta las 06:00. Si el proveedor responde que está saturado, la tarea espera 1 y luego 2 minutos.
      </p>
      <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
        <select className="in" aria-label="Tareas de IA a la vez" value={workers} onChange={(e) => setWorkers(Number(e.target.value))} style={{ width: 'auto' }}>
          {Array.from({ length: data.max_workers }, (_, i) => i + 1).map((n) => <option key={n} value={n}>{n}{n === 2 ? ' (de fábrica)' : ''}</option>)}
        </select>
        <Button small variant="primary" disabled={workers === data.workers} onClick={() => void save()}>Guardar</Button>
      </div>
      {error && <Notice>{error}</Notice>}
    </Card>
  )
}
