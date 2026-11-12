import { Link } from 'react-router'
import { LoadState } from '../../components/feedback'
import { Card, Chip } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { useApi } from '../../lib/useApi'

/**
 * S31 · Centro de calidad (kit 1.8, CAL-01 y QA-04): una bandeja por rol, según los permisos de cada persona en los
 * proyectos que ve, y los indicadores de calidad del desarrollo. Toda cifra lleva a su lista.
 */

type Ref = { key: string; name: string } | null
type Item = { id: number; label: string; title?: string | null; project: Ref }
type Data = {
  trays: {
    director?: { risky_projects: { project: Ref; failing: number }[]; merged_unapproved: Item[]; exceptions_due: { control: string; expires_on: string; project: Ref }[]; supervisor_precision: number | null }
    qa?: { in_qa: Item[]; unclassified: number; draft_cases: number }
    seguridad?: { in_security: Item[]; serious_findings: { project: Ref; critica: number; alta: number }[]; not_evaluated: { project: Ref; count: number }[]; running_scans: { id: number; asset: string | null; active: boolean; project: Ref }[] }
    programador: { my_corrections: Item[]; my_observations: number; my_findings: number; github_login: boolean }
  }
  indicators: { escaped_defects: number; bugs: number; escape_rate: number | null; reopened_findings: number; merged: number; merged_unapproved: number }
}

function DeliveryLinks({ items, empty }: { items: Item[]; empty: string }) {
  if (!items.length) return <span className="muted" style={{ fontSize: 13.5 }}>{empty}</span>
  return (
    <ul style={{ margin: 0, paddingLeft: 18, display: 'grid', gap: 4, fontSize: 14 }}>
      {items.map((d) => <li key={d.id}><Link to={`/proyectos/${d.project?.key}/entregas/${d.id}`}>{d.project?.name} · {d.label}</Link>{d.title ? <span className="muted"> {d.title}</span> : null}</li>)}
    </ul>
  )
}

export function QualityCenterPage() {
  const page = useApi<Data>('/calidad')
  const d = page.data
  const t = d?.trays
  return (
    <AppShell crumb="Proyectos › Organización" title="Centro de calidad" actions={<></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Lo que te toca revisar según tu rol en cada proyecto. Las cifras son de los proyectos que ves.</p>
      {!d || !t ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <div className="grid-kpi">
            <div className="card" style={{ padding: 14 }}><div className="muted" style={{ fontSize: 13 }}>Defectos escapados a Producción (90 días)</div><div style={{ fontSize: 22, fontWeight: 700 }}>{d.indicators.escape_rate === null ? '—' : `${d.indicators.escape_rate} %`}</div><div className="muted" style={{ fontSize: 12 }}>{d.indicators.escaped_defects} de {d.indicators.bugs} errores con la etiqueta «defecto-produccion»</div></div>
            <div className="card" style={{ padding: 14 }}><div className="muted" style={{ fontSize: 13 }}>Hallazgos reabiertos</div><div style={{ fontSize: 22, fontWeight: 700 }}>{d.indicators.reopened_findings}</div></div>
            <div className="card" style={{ padding: 14 }}><div className="muted" style={{ fontSize: 13 }}>Fusionados sin aprobación</div><div style={{ fontSize: 22, fontWeight: 700 }}><Link to="/entregas">{d.indicators.merged_unapproved}</Link></div><div className="muted" style={{ fontSize: 12 }}>de {d.indicators.merged} fusionados</div></div>
          </div>

          {t.director && (
            <Card title="Dirección técnica">
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(280px, 100%), 1fr))', gap: 16 }}>
                <div><b>Proyectos con compuerta cerrada</b>{t.director.risky_projects.length ? <ul style={{ margin: 0, paddingLeft: 18 }}>{t.director.risky_projects.map((r) => <li key={r.project?.key}><Link to={`/proyectos/${r.project?.key}/entregas`}>{r.project?.name}</Link> · {r.failing} expediente(s)</li>)}</ul> : <div className="muted">Ninguno.</div>}</div>
                <div><b>Fusionados sin aprobación</b><DeliveryLinks items={t.director.merged_unapproved} empty="Ninguno." /></div>
                <div><b>Excepciones que vencen en 7 días</b>{t.director.exceptions_due.length ? <ul style={{ margin: 0, paddingLeft: 18 }}>{t.director.exceptions_due.map((e, i) => <li key={i}>{e.project?.name} · {e.control} · {new Date(e.expires_on + 'T12:00:00').toLocaleDateString('es-PE')}</li>)}</ul> : <div className="muted">Ninguna.</div>}</div>
                <div><b>Precisión del supervisor IA</b><div style={{ fontSize: 20 }}>{t.director.supervisor_precision === null ? '—' : `${t.director.supervisor_precision} %`}</div><div className="muted" style={{ fontSize: 12 }}>Confirmadas ÷ (confirmadas + descartadas), 90 días</div></div>
              </div>
            </Card>
          )}

          {t.qa && (
            <Card title="QA">
              <b>Expedientes esperando QA</b>
              <DeliveryLinks items={t.qa.in_qa} empty="Ninguno." />
              <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', fontSize: 14 }}>
                <span>Fallos de pruebas sin clasificar (30 días): <Chip tone={t.qa.unclassified ? 'media' : 'ok'}>{t.qa.unclassified}</Chip></span>
                <span>Propuestas de casos por aprobar: <Chip tone={t.qa.draft_cases ? 'media' : 'ok'}>{t.qa.draft_cases}</Chip></span>
              </div>
            </Card>
          )}

          {t.seguridad && (
            <Card title="Seguridad">
              <b>Expedientes esperando validación de seguridad</b>
              <DeliveryLinks items={t.seguridad.in_security} empty="Ninguno." />
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(280px, 100%), 1fr))', gap: 16 }}>
                <div><b>Hallazgos críticos y altos abiertos</b>{t.seguridad.serious_findings.length ? <ul style={{ margin: 0, paddingLeft: 18 }}>{t.seguridad.serious_findings.map((f) => <li key={f.project?.key}><Link to={`/proyectos/${f.project?.key}/seguridad/hallazgos`}>{f.project?.name}</Link> · {f.critica} críticos · {f.alta} altos</li>)}</ul> : <div className="muted">Ninguno.</div>}</div>
                <div><b>Controles de la matriz sin evaluar</b>{t.seguridad.not_evaluated.length ? <ul style={{ margin: 0, paddingLeft: 18 }}>{t.seguridad.not_evaluated.map((n) => <li key={n.project?.key}><Link to={`/proyectos/${n.project?.key}/seguridad/matriz`}>{n.project?.name}</Link> · {n.count}</li>)}</ul> : <div className="muted">Ninguno.</div>}</div>
                <div><b>Escaneos en curso</b>{t.seguridad.running_scans.length ? <ul style={{ margin: 0, paddingLeft: 18 }}>{t.seguridad.running_scans.map((s) => <li key={s.id}><Link to={`/proyectos/${s.project?.key}/seguridad/escaneos`}>{s.project?.name}</Link> · {s.asset}{s.active ? ' · activo' : ''}</li>)}</ul> : <div className="muted">Ninguno.</div>}</div>
              </div>
            </Card>
          )}

          <Card title="Lo mío">
            {!t.programador.github_login && <span className="muted" style={{ fontSize: 13.5 }}>Agrega tu usuario de GitHub en tu ficha (Personas) para ver tus pull requests aquí.</span>}
            <b>Mis expedientes en corrección</b>
            <DeliveryLinks items={t.programador.my_corrections} empty="Ninguno." />
            <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap', fontSize: 14 }}>
              <span>Observaciones del supervisor en mis PR: <Chip tone={t.programador.my_observations ? 'media' : 'ok'}>{t.programador.my_observations}</Chip></span>
              <span>Hallazgos asignados a mí: <Chip tone={t.programador.my_findings ? 'media' : 'ok'}>{t.programador.my_findings}</Chip></span>
            </div>
          </Card>
        </>
      )}
    </AppShell>
  )
}
