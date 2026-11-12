import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type ChipTone, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject, when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from '../projects/ProjectRoute'

/**
 * S29 · Proyecto › Pruebas (kit 1.8, PRU-01 y PRU-02): casos de prueba ligados a los criterios de aceptación,
 * los resultados JUnit que envía el CI y la clasificación de cada fallo (producto, entorno o inestable).
 */

type Case = { id: number; title: string; kind: 'automatica' | 'manual'; match_name: string | null; status: string; origin: string; steps: string | null; expected: string | null; issue: { number: number; key: string; title: string } | null; criterion: { id: number; text: string } | null }
type Run = { id: number; source: string; suite: string | null; environment: string | null; commit: string | null; totals: Record<string, number> | null; delivery_id: number | null; at: string | null }
type Result = { id: number; name: string; status: string; classification: string | null; retried_pass: boolean; message: string | null; duration_ms: number | null }

const STATUS: Record<string, [string, ChipTone]> = { pass: ['Pasó', 'ok'], fail: ['Falló', 'crit'], error: ['Error', 'crit'], skipped: ['Omitida', 'gris'] }

export function TestingPage() {
  const { project } = useProject()
  const page = useApi<{ cases: Case[]; runs: Run[]; can: { manage: boolean } }>(`/proyectos/${project.key}/pruebas`)
  const [creating, setCreating] = useState(false)
  const [openRun, setOpenRun] = useState<number | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const can = page.data?.can.manage

  const caseCols: Column<Case>[] = [
    { key: 't', title: 'Caso', render: (c) => <><b>{c.title}</b>{c.match_name && <div className="muted" style={{ fontSize: 12 }}><code>{c.match_name}</code></div>}{c.status === 'borrador' && <Chip tone="media">Borrador{c.origin === 'ia' ? ' (IA)' : ''}</Chip>}</> },
    { key: 'k', title: 'Tipo', render: (c) => (c.kind === 'automatica' ? 'Automático (JUnit)' : 'Manual (QA)') },
    { key: 'i', title: 'Incidencia y criterio', render: (c) => (c.issue ? <><Link to={`/proyectos/${project.key}/incidencias/${c.issue.number}`}>{c.issue.key}</Link> {c.issue.title}{c.criterion && <div className="muted" style={{ fontSize: 12 }}>Criterio: {c.criterion.text}</div>}</> : <span className="muted">Sin incidencia</span>) },
    {
      key: 'x', title: '', render: (c) => can && (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
          {c.status === 'borrador' && <Button small onClick={async () => { try { setToast((await api.post<{ message: string }>(`/proyectos/${project.key}/pruebas/casos/${c.id}/aprobar`)).data.message); await page.reload() } catch (e) { setToast(readError(e).message) } }}>Aprobar</Button>}
          <Button small onClick={async () => { if (!window.confirm(`¿Eliminar el caso «${c.title}»? Sus resultados anteriores se conservan.`)) return; try { setToast((await api.delete<{ message: string }>(`/proyectos/${project.key}/pruebas/casos/${c.id}`)).data.message); await page.reload() } catch (e) { setToast(readError(e).message) } }}>Eliminar</Button>
        </div>
      ),
    },
  ]
  const runCols: Column<Run>[] = [
    { key: 's', title: 'Ejecución', render: (r) => <><b>{r.suite ?? (r.source === 'manual' ? 'Manual (QA)' : 'Pruebas')}</b><div className="muted" style={{ fontSize: 12 }}>{r.source === 'ci' ? 'Desde el CI' : 'Manual'}{r.environment ? ` · ${r.environment}` : ''}{r.commit ? ` · commit ${r.commit}` : ''}</div></> },
    { key: 'r', title: 'Resultado', render: (r) => r.totals ? `${r.totals.pass ?? 0} pasaron · ${(r.totals.fail ?? 0) + (r.totals.error ?? 0)} fallaron${r.totals.retried ? ` · ${r.totals.retried} al reintentar` : ''}` : '—' },
    { key: 'e', title: 'Expediente', render: (r) => (r.delivery_id ? <Link to={`/proyectos/${project.key}/entregas/${r.delivery_id}`}>Ver</Link> : '—') },
    { key: 'a', title: 'Cuándo', render: (r) => when(r.at) },
    { key: 'x', title: '', render: (r) => <Button small onClick={() => setOpenRun(r.id)}>Detalle</Button> },
  ]

  return (
    <ProjectShell title="Pruebas" actions={can ? <Button variant="accent" onClick={() => setCreating(true)}>+ Caso de prueba</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Cada caso se liga a un criterio de aceptación. Los automáticos se reconocen en el JUnit que envía el CI por su nombre (clase::nombre); los manuales los ejecuta QA dentro del expediente, con evidencia. La cobertura del expediente cuenta los criterios con un caso que pasó en su commit.
      </p>
      <Card title="Casos de prueba">
        <Table columns={caseCols} rows={page.data?.cases ?? []} rowKey={(c) => c.id} empty="Todavía no hay casos de prueba." state={page} />
      </Card>
      {can && <ProposeCard onDone={(m) => { setToast(m); void page.reload() }} />}
      <ImpactMapCard />
      <Card title="Ejecuciones recientes">
        <Table columns={runCols} rows={page.data?.runs ?? []} rowKey={(r) => r.id} empty="Todavía no llegaron resultados. El CI los envía con POST /api/v1/pruebas (JUnit XML)." />
      </Card>
      {creating && <CaseModal onClose={() => setCreating(false)} onDone={(m) => { setCreating(false); setToast(m); void page.reload() }} />}
      {openRun && <RunModal id={openRun} canClassify={!!can} onClose={() => setOpenRun(null)} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function CaseModal({ onClose, onDone }: { onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ issue_number: '', criterion_id: '', title: '', kind: 'manual', match_name: '', steps: '', expected: '' })
  const [criteria, setCriteria] = useState<{ id: number; text: string }[]>([])
  const form = useSubmit()

  useEffect(() => {
    if (!/^\d+$/.test(v.issue_number)) return
    let alive = true
    api.get<{ data: { criteria: { id: number; text: string }[] } }>(`/proyectos/${project.key}/incidencias/${v.issue_number}/criterios`)
      .then(({ data }) => alive && setCriteria(data.data.criteria))
      .catch(() => alive && setCriteria([]))
    return () => {
      alive = false
    }
  }, [v.issue_number, project.key])

  return (
    <Modal title="Caso de prueba" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={form.busy || v.title.trim().length < 3} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/pruebas/casos`, { ...v, issue_number: v.issue_number ? Number(v.issue_number) : null, criterion_id: v.criterion_id ? Number(v.criterion_id) : null, match_name: v.kind === 'automatica' ? v.match_name : null })).data.message; onDone(m); return m })}>Crear</Button></>}>
      <TextField label="Título" value={v.title} onChange={(e) => setV({ ...v, title: e.target.value })} error={form.field('title')} />
      <div className="grid-form">
        <TextField label={`Incidencia (${project.key}-…)`} inputMode="numeric" value={v.issue_number} onChange={(e) => { setV({ ...v, issue_number: e.target.value.replace(/\D/g, ''), criterion_id: '' }); setCriteria([]) }} error={form.field('issue_number')} />
        <SelectField label="Criterio de aceptación" value={v.criterion_id} onChange={(e) => setV({ ...v, criterion_id: e.target.value })} error={form.field('criterion_id')}>
          <option value="">{criteria.length ? 'Elige un criterio' : 'Sin criterios'}</option>
          {criteria.map((c) => <option key={c.id} value={c.id}>{c.text}</option>)}
        </SelectField>
      </div>
      <SelectField label="Tipo" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value })}>
        <option value="manual">Manual: lo ejecuta QA con evidencia</option>
        <option value="automatica">Automático: llega en el JUnit del CI</option>
      </SelectField>
      {v.kind === 'automatica'
        ? <TextField label="Nombre en el JUnit (clase::nombre)" placeholder="PagosTest::lista_los_pagos" value={v.match_name} onChange={(e) => setV({ ...v, match_name: e.target.value })} error={form.field('match_name')} />
        : <><TextField label="Pasos" value={v.steps} onChange={(e) => setV({ ...v, steps: e.target.value })} /><TextField label="Resultado esperado" value={v.expected} onChange={(e) => setV({ ...v, expected: e.target.value })} /></>}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

function RunModal({ id, canClassify, onClose }: { id: number; canClassify: boolean; onClose: () => void }) {
  const { project } = useProject()
  const page = useApi<{ run: { suite: string | null; commit: string | null; tested: string | null }; results: Result[] }>(`/proyectos/${project.key}/pruebas/ejecuciones/${id}`)
  const [msg, setMsg] = useState<string | null>(null)
  const classify = async (r: Result, classification: string) => {
    try {
      setMsg((await api.post<{ message: string }>(`/proyectos/${project.key}/pruebas/resultados/${r.id}/clasificar`, { classification })).data.message)
      await page.reload()
    } catch (e) {
      setMsg(readError(e).message)
    }
  }
  const cols: Column<Result>[] = [
    { key: 'n', title: 'Prueba', render: (r) => <><code style={{ overflowWrap: 'anywhere' }}>{r.name}</code>{r.message && <div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{r.message}</div>}</> },
    { key: 's', title: 'Resultado', render: (r) => <><Chip tone={STATUS[r.status]?.[1] ?? 'gris'}>{STATUS[r.status]?.[0] ?? r.status}</Chip>{r.retried_pass && <div className="muted" style={{ fontSize: 12 }}>pasó al reintentar (el primer fallo queda guardado)</div>}</> },
    {
      key: 'c', title: 'Clasificación', render: (r) => ['fail', 'error'].includes(r.status) ? (canClassify
        ? <select className="in" aria-label={`Clasificar ${r.name}`} value={r.classification ?? ''} onChange={(e) => void classify(r, e.target.value)}><option value="" disabled>Sin clasificar (cuenta como producto)</option><option value="producto">Producto</option><option value="entorno">Entorno</option><option value="inestable">Inestable</option></select>
        : (r.classification ?? 'Sin clasificar')) : '—',
    },
  ]
  return (
    <Modal title={`Ejecución · ${page.data?.run.suite ?? ''}`} open onClose={onClose}>
      {page.data?.run.commit && <span className="muted" style={{ fontSize: 13 }}>Commit {page.data.run.commit.slice(0, 7)}{page.data.run.tested && page.data.run.tested !== page.data.run.commit ? ` · probado en ${page.data.run.tested.slice(0, 7)}` : ''}</span>}
      <Table columns={cols} rows={page.data?.results ?? []} rowKey={(r) => r.id} state={page} />
      <Notice tone="info">{msg}</Notice>
    </Modal>
  )
}

/** S30 (PRU-03): la IA propone casos para una incidencia; quedan en borrador hasta que alguien los aprueba. */
function ProposeCard({ onDone }: { onDone: (m: string) => void }) {
  const { project } = useProject()
  const [n, setN] = useState('')
  const form = useSubmit()
  return (
    <Card title="Proponer casos con IA">
      <span className="muted" style={{ fontSize: 13.5 }}>Envía la historia y sus criterios (sin claves ni datos personales) al proveedor de «Propuestas de casos» de Configuración › IA. Propone camino feliz, límites, errores, roles y aislamiento entre empresas.</span>
      <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap' }}>
        <div style={{ flex: '0 1 220px' }}><TextField label={`Incidencia (${project.key}-…)`} inputMode="numeric" value={n} onChange={(e) => setN(e.target.value.replace(/\D/g, ''))} /></div>
        <Button disabled={form.busy || !n} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/incidencias/${n}/proponer-casos`)).data.message; onDone(m); return m })}>{form.busy ? 'Pensando…' : 'Proponer casos'}</Button>
      </div>
      <Notice>{form.error?.message ?? null}</Notice>
    </Card>
  )
}

/** S30 (PRU-04): rutas → módulo → suites, y la suite base que siempre debe correr. */
function ImpactMapCard() {
  const { project } = useProject()
  const map = useApi<{ rules: { id: number; path_glob: string; module: string; suites: string[] }[]; base_suite: string | null; can: { manage: boolean } }>(`/proyectos/${project.key}/pruebas/mapa`)
  const [v, setV] = useState({ path_glob: '', module: '', suites: '' })
  const [base, setBase] = useState<string | null>(null)
  const form = useSubmit()
  const can = map.data?.can.manage
  const cols: Column<{ id: number; path_glob: string; module: string; suites: string[] }>[] = [
    { key: 'p', title: 'Si el PR toca', render: (r) => <code>{r.path_glob}</code> },
    { key: 'm', title: 'Módulo', render: (r) => r.module },
    { key: 's', title: 'Deben correr', render: (r) => r.suites.join(', ') },
    { key: 'x', title: '', render: (r) => can && <Button small onClick={() => void form.run(async () => { const m = (await api.delete<{ message: string }>(`/proyectos/${project.key}/pruebas/mapa/${r.id}`)).data.message; await map.reload(); return m })}>Quitar</Button> },
  ]
  return (
    <Card title="Mapa de suites">
      <span className="muted" style={{ fontSize: 13.5 }}>Con los archivos de cada PR se calculan las suites que deben correr (control «Suites afectadas»). La suite base corre siempre. Los nombres son los que envía el CI en «suite».</span>
      <Table columns={cols} rows={map.data?.rules ?? []} rowKey={(r) => r.id} empty="Sin reglas todavía." state={map} />
      {can && (
        <>
          <div className="grid-form">
            <TextField label="Ruta (con comodines)" placeholder="app/Pagos/*" value={v.path_glob} onChange={(e) => setV({ ...v, path_glob: e.target.value })} error={form.field('path_glob')} />
            <TextField label="Módulo" value={v.module} onChange={(e) => setV({ ...v, module: e.target.value })} />
            <TextField label="Suites (separadas por coma)" placeholder="pagos, api" value={v.suites} onChange={(e) => setV({ ...v, suites: e.target.value })} />
          </div>
          <div><Button small disabled={form.busy || !v.path_glob || !v.module || !v.suites.trim()} onClick={() => void form.run(async () => { const m = (await api.post<{ message: string }>(`/proyectos/${project.key}/pruebas/mapa`, { path_glob: v.path_glob, module: v.module, suites: v.suites.split(',').map((s) => s.trim()).filter(Boolean) })).data.message; setV({ path_glob: '', module: '', suites: '' }); await map.reload(); return m })}>Agregar regla</Button></div>
          <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap' }}>
            <div style={{ flex: '0 1 260px' }}><TextField label="Suite base" value={base ?? map.data?.base_suite ?? ''} onChange={(e) => setBase(e.target.value)} hint="por ejemplo: humo" /></div>
            <Button small disabled={form.busy} onClick={() => void form.run(async () => { const m = (await api.put<{ message: string }>(`/proyectos/${project.key}/pruebas/suite-base`, { base_suite: (base ?? map.data?.base_suite ?? '').trim() || null })).data.message; await map.reload(); return m })}>Guardar suite base</Button>
          </div>
        </>
      )}
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Card>
  )
}
