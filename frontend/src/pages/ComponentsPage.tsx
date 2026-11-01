import { useState } from 'react'
import { Button, Card, Chip, Field, Kpi, KpiGrid, ProgressBar, Table, Tabs, type ChipTone, type Column } from '../components/ui'
import { AppShell } from '../layout/AppShell'
import { applyAppearance, DEFAULT_APPEARANCE } from '../lib/appearance'
import { useAppearance } from '../lib/useAppearance'

type SampleIssue = { key: string; title: string; project: string; priority: [ChipTone, string]; due: string; status: string }

/** Datos de ejemplo, los mismos de la pantalla «Mi trabajo» del prototipo, para comparar el diseño. */
const SAMPLE: SampleIssue[] = [
  { key: 'PCL-87', title: 'Parametrizar búsqueda de pagos', project: 'Portal de Pagos PCL', priority: ['alta', 'Alta'], due: '28/10', status: 'En progreso' },
  { key: 'ERP-112', title: 'Reporte de inventario valorizado', project: 'ERP SAAS - gestión de control', priority: ['media', 'Media'], due: '30/10', status: 'Por hacer' },
  { key: 'NE-08', title: 'Matrícula masiva de participantes', project: 'NATIONAL EDUCA', priority: ['crit', 'Crítica'], due: '27/10', status: 'Bloqueado' },
]

const COLUMNS: Column<SampleIssue>[] = [
  { key: 'key', title: 'Clave', render: (r) => <b>{r.key}</b> },
  { key: 'title', title: 'Título', render: (r) => r.title },
  { key: 'project', title: 'Proyecto', render: (r) => r.project },
  { key: 'priority', title: 'Prioridad', render: (r) => <Chip tone={r.priority[0]}>{r.priority[1]}</Chip> },
  { key: 'due', title: 'Vence', render: (r) => r.due },
  { key: 'status', title: 'Estado', render: (r) => r.status },
]

/** Catálogo de componentes de S0: sirve para compararlos con el prototipo y probar la apariencia por organización. */
export function ComponentsPage() {
  const appearance = useAppearance()
  const [tab, setTab] = useState('base')
  const [primary, setPrimary] = useState(appearance.primary)
  const [accent, setAccent] = useState(appearance.accent)

  const preview = (p: string, a: string) => {
    setPrimary(p)
    setAccent(a)
    applyAppearance({ ...appearance, primary: p, accent: a })
  }

  return (
    <AppShell crumb="Proyectos · S0" title="Componentes" actions={<Button variant="accent">+ Nuevo proyecto</Button>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Piezas con las que se arman todas las pantallas. Los datos son de ejemplo (los de «Mi trabajo» del prototipo).
      </p>

      <KpiGrid>
        <Kpi value={6} label="Asignadas" color="var(--info)" />
        <Kpi value={1} label="Vencen hoy" color="var(--danger)" />
        <Kpi value={3} label="Esta semana" color="var(--accent)" />
        <Kpi value={3} label="Hallazgos de seguridad asignados" color="var(--warning)" />
      </KpiGrid>

      <Card title="Incidencias">
        <Table columns={COLUMNS} rows={SAMPLE} rowKey={(r) => r.key} />
      </Card>

      <Card title="Pestañas, botones y chips">
        <Tabs
          items={[
            { key: 'base', label: 'General' },
            { key: 'seg', label: 'Seguridad y entrega', isNew: true },
          ]}
          current={tab}
          onChange={setTab}
        />
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Button variant="primary">Guardar cambios</Button>
          <Button variant="accent">+ Nuevo proyecto</Button>
          <Button>Cancelar</Button>
          <Button small>Pequeño</Button>
          <Button disabled>Deshabilitado</Button>
        </div>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Chip tone="crit">Crítica</Chip>
          <Chip tone="alta">Alta</Chip>
          <Chip tone="media">Media</Chip>
          <Chip tone="baja">Baja</Chip>
          <Chip tone="ok">Cumple</Chip>
          <Chip tone="gris">Pendiente</Chip>
          <Chip tone="lila">Auditoría</Chip>
        </div>
        <div style={{ maxWidth: 320 }}>
          <ProgressBar value={71} />
          <small className="muted">15 de 21 puntos del Estándar mínimo</small>
        </div>
      </Card>

      <Card title="Apariencia de la organización" isNew>
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
          Vista previa: cada organización elige sus colores, su logo y los nombres del menú. Aquí solo se prueba en tu pantalla; no se guarda.
        </p>
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(200px, 100%), 1fr))', gap: 12 }}>
          <Field label="Color principal">
            <input className="in" type="color" value={primary} onChange={(e) => preview(e.target.value, accent)} aria-label="Color principal" />
          </Field>
          <Field label="Color de acento">
            <input className="in" type="color" value={accent} onChange={(e) => preview(primary, e.target.value)} aria-label="Color de acento" />
          </Field>
        </div>
        <Button onClick={() => preview(DEFAULT_APPEARANCE.primary, DEFAULT_APPEARANCE.accent)}>Volver a los colores de fábrica</Button>
      </Card>
    </AppShell>
  )
}
