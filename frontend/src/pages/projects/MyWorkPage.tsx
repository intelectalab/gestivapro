import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { Toast } from '../../components/feedback'
import { Card, Chip, Kpi, KpiGrid, NewBadge } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { shortDate, type Priority } from '../../lib/projects'
import { ConfigLayout } from '../config/ConfigLayout'
import { PriorityChip } from './shared'

type Row = { project_key: string; project: string; number: number; key: string; title: string; priority: Priority; status: string; status_category: string; due_on: string | null; type: string }
type Data = { issues: Row[]; counts: { assigned: number; due_today: number; this_week: number; overdue: number } }

/** Mi trabajo: mis incidencias abiertas en todos mis proyectos. */
export function MyWorkPage() {
  const [data, setData] = useState<Data | null>(null)
  const [q, setQ] = useState('')

  useEffect(() => {
    let alive = true
    api.get<{ data: Data }>('/mi-trabajo').then(({ data }) => alive && setData(data.data))
    return () => {
      alive = false
    }
  }, [])

  const [today] = useState(() => new Date().toISOString().slice(0, 10))
  const rows = (data?.issues ?? []).filter((r) => !q || `${r.key} ${r.title} ${r.project}`.toLowerCase().includes(q.toLowerCase()))

  return (
    <AppShell crumb="Proyectos" title="Mi trabajo">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Tus incidencias asignadas en todos los proyectos, de la que vence antes a la que vence después.</p>
      <KpiGrid>
        <Kpi value={data?.counts.assigned ?? '—'} label="Asignadas" color="var(--info)" />
        <Kpi value={data?.counts.due_today ?? '—'} label="Vencen hoy" color="var(--danger)" />
        <Kpi value={data?.counts.this_week ?? '—'} label="Esta semana" color="var(--accent)" />
        <Kpi value="—" label="Hallazgos de seguridad asignados (S5)" color="var(--warning)" />
      </KpiGrid>
      <Card title="Incidencias">
        <input className="in" placeholder="Filtrar por texto…" aria-label="Filtrar" value={q} onChange={(e) => setQ(e.target.value)} />
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Clave</th><th>Título</th><th>Proyecto</th><th>Prioridad</th><th>Vence</th><th>Estado</th></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.key}>
                  <td><Link to={`/proyectos/${r.project_key}/incidencias/${r.number}`}><b>{r.key}</b></Link></td>
                  <td>{r.title}</td>
                  <td>{r.project}</td>
                  <td><PriorityChip value={r.priority} /></td>
                  <td>{r.due_on ? <span style={{ color: r.due_on < today ? 'var(--danger)' : undefined, fontWeight: r.due_on <= today ? 600 : undefined }}>{shortDate(r.due_on)}</span> : '—'}</td>
                  <td>{r.status}</td>
                </tr>
              ))}
              {data && rows.length === 0 && <tr><td colSpan={6} className="muted">No tienes incidencias abiertas asignadas.</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>
      <Card title="Hallazgos de seguridad asignados" isNew>
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Los hallazgos con plazo de corrección aparecerán aquí desde S5.</p>
      </Card>
    </AppShell>
  )
}

type Type = { id: number; key: string; name: string; color: string; active: boolean }

/** Configuración · Tipos de incidencia: nombre, color y si está activo. */
export function TypesPage() {
  const [types, setTypes] = useState<Type[] | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  const load = () => api.get<{ data: Type[] }>('/org/tipos').then(({ data }) => setTypes(data.data))
  useEffect(() => void load(), [])

  const save = async (t: Type, patch: Partial<Type>) => {
    try {
      setToast((await api.patch<{ message: string }>(`/org/tipos/${t.id}`, patch)).data.message)
      await load()
    } catch (e) {
      setToast(readError(e).message)
    }
  }

  return (
    <ConfigLayout title="Tipos de incidencia" intro="Tipos disponibles en los proyectos de la organización, su color y si están activos. Uno desactivado no se ofrece al crear, pero las incidencias que ya lo usan no cambian.">
      <Card title="Tipos">
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Tipo</th><th>Color</th><th>Activo</th></tr></thead>
            <tbody>
              {(types ?? []).map((t) => (
                <tr key={t.id}>
                  <td><input className="cell-edit" defaultValue={t.name} aria-label={`Nombre del tipo ${t.name}`} maxLength={40} onBlur={(e) => e.target.value.trim() && e.target.value.trim() !== t.name && void save(t, { name: e.target.value.trim() })} /></td>
                  <td><input type="color" className="in" style={{ width: 70 }} aria-label={`Color de ${t.name}`} defaultValue={t.color} onBlur={(e) => e.target.value !== t.color && void save(t, { color: e.target.value })} /></td>
                  <td><label className="check"><input type="checkbox" checked={t.active} onChange={(e) => void save(t, { active: e.target.checked })} /> {t.active ? <Chip tone="ok">Activo</Chip> : <Chip tone="gris">Inactivo</Chip>}</label></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Los tipos de hallazgo de seguridad se agregan en S5 <NewBadge /></p>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ConfigLayout>
  )
}
