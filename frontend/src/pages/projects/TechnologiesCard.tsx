import { useState } from 'react'
import { Button, Card, Chip, Table, type ChipTone } from '../../components/ui'
import { Notice } from '../../components/feedback'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'

/**
 * S40 · Seguridad › Componentes › Tecnologías y versiones: lenguajes y frameworks del proyecto con la versión que se
 * usa, la última, el fin de soporte (endoflife.date) y su estado. Las que no tienen soporte abren un hallazgo.
 */

type Status = 'sin_soporte' | 'por_vencer' | 'desactualizada' | 'al_dia' | 'sin_informacion'
type Priority = 'urgente' | 'antes' | 'planificar' | 'revisar' | 'ninguna'
type Row = {
  product: string; name: string; kind: string; version: string; source: string; status: Status; cycle: string | null; latest: string | null; eol: string | null; note: string
  /** S43: qué hacer, con la versión mínima segura, la recomendada, la prioridad y el plazo. */
  action?: string; priority?: Priority; deadline?: string | null; min_version?: string | null; recommended_version?: string | null
}
type Data = { rows: Row[]; statuses: Record<Status, string>; priorities?: Record<Priority, string>; can: { refresh: boolean } }

const TONE: Record<Status, ChipTone> = { sin_soporte: 'crit', por_vencer: 'media', desactualizada: 'media', al_dia: 'ok', sin_informacion: 'gris' }
const PRIORITY_TONE: Record<Priority, ChipTone> = { urgente: 'crit', antes: 'media', planificar: 'lila', revisar: 'gris', ninguna: 'ok' }

function fecha(value: string | null): string {
  if (!value) return '—'
  if (value === 'vencido') return 'Vencido'
  return new Date(`${value}T12:00:00`).toLocaleDateString('es-PE')
}

export function TechnologiesCard({ onMessage }: { onMessage: (m: string) => void }) {
  const { project } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/seguridad/tecnologias`)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const rows = page.data?.rows ?? []
  const unsupported = rows.filter((r) => r.status === 'sin_soporte').length
  const expiring = rows.filter((r) => r.status === 'por_vencer').length

  const refresh = async () => {
    setBusy(true)
    setError(null)
    try {
      const r = await api.post<{ message: string }>(`/proyectos/${project.key}/seguridad/tecnologias/revisar`)
      onMessage(r.data.message)
      await page.reload()
    } catch (e) {
      setError(readError(e).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card title="Tecnologías y versiones">
      <p className="muted" style={{ margin: 0 }}>
        Lenguajes y frameworks que usa el proyecto, con su fin de soporte según endoflife.date. Una versión sin soporte ya no recibe parches de seguridad: se abre un hallazgo que se cierra solo cuando se actualiza. Se revisa cada día.
      </p>
      {unsupported + expiring > 0 && (
        <Notice tone="error">
          {unsupported > 0 && <>{unsupported === 1 ? '1 tecnología ya no tiene' : `${unsupported} tecnologías ya no tienen`} soporte de seguridad. </>}
          {expiring > 0 && <>{expiring === 1 ? '1 tiene' : `${expiring} tienen`} el soporte por vencer en menos de 6 meses. </>}
          Conviene planificar la actualización.
        </Notice>
      )}
      {error && <Notice>{error}</Notice>}
      <Table<Row>
        rowKey={(r) => `${r.product}-${r.source}-${r.version}`}
        rows={rows}
        state={page}
        empty="No se detectaron lenguajes ni frameworks conocidos: hace falta un escaneo con inventario o conectar el repositorio."
        columns={[
          { key: 'name', title: 'Tecnología', render: (r) => <div><b>{r.name}</b> <small className="muted">({r.kind})</small></div> },
          { key: 'version', title: 'Versión usada', render: (r) => <div>{r.version}<br /><small className="muted">{r.source}</small></div> },
          { key: 'latest', title: 'Última', render: (r) => r.latest ?? '—' },
          { key: 'eol', title: 'Fin de soporte', render: (r) => fecha(r.eol) },
          { key: 'status', title: 'Estado', render: (r) => <div><Chip tone={TONE[r.status]}>{page.data?.statuses[r.status] ?? r.status}</Chip><br /><small className="muted">{r.note}</small></div> },
          {
            key: 'action',
            title: 'Qué hacer',
            render: (r) => r.priority ? (
              <div style={{ maxWidth: 320 }}>
                <Chip tone={PRIORITY_TONE[r.priority]}>{page.data?.priorities?.[r.priority] ?? r.priority}</Chip>
                {r.deadline && <small className="muted"> · plazo {fecha(r.deadline)}</small>}
                {r.priority !== 'ninguna' && <><br /><small>{r.action}</small></>}
              </div>
            ) : '—',
          },
        ]}
      />
      {page.data?.can.refresh && (
        <div><Button disabled={busy} onClick={() => void refresh()}>{busy ? 'Revisando…' : 'Revisar ahora'}</Button></div>
      )}
    </Card>
  )
}
