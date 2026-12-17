import { useState } from 'react'
import { Link } from 'react-router'
import { ConflictNotice, Modal, Notice, Toast } from '../../components/feedback'
import { Button, Card, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { toCsv } from '../../lib/csv'
import { CATEGORY_TONE, kitTitleStyle, PRIORITIES, useProject, type IssueRow, type Priority } from '../../lib/projects'
import { ExportButtons } from '../reports/ReportsPages'
import { ProjectShell } from './ProjectRoute'
import { KitTag, PriorityChip, TypeDot } from './shared'
import { notifyIssuesChanged, useMembers } from './projectHooks'
import { useIssues } from './useIssues'

function useStatus() {
  const { project } = useProject()
  return (id: number) => project.states.find((s) => s.id === id)
}

/** Proyecto · Lista: todas las incidencias; la casilla «Hecha» la pasa al estado terminado. */
export function ListPage() {
  const { project, can } = useProject()
  const { issues, setIssues } = useIssues(project.key)
  const [q, setQ] = useState('')
  const [toast, setToast] = useState<string | null>(null)
  const status = useStatus()
  const done = project.states.find((s) => s.category === 'terminado')
  const first = project.states[0]

  const toggle = async (i: IssueRow, checked: boolean) => {
    const target = checked ? done : first
    if (!target) return
    const before = issues
    setIssues((l) => l?.map((x) => (x.id === i.id ? { ...x, status_id: target.id } : x)) ?? null)
    try {
      await api.patch(`/proyectos/${project.key}/incidencias/${i.number}`, { status_id: target.id })
      notifyIssuesChanged()
    } catch (e) {
      setIssues(before)
      setToast(readError(e).message)
    }
  }

  const rows = (issues ?? []).filter((i) => !q || `${i.key} ${i.kit_code ?? ''} ${i.title}`.toLowerCase().includes(q.toLowerCase()))

  return (
    <ProjectShell title="Lista">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Todas las incidencias del proyecto.</p>
      <Card title="Incidencias">
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
          <input className="in" placeholder="Filtrar por texto…" aria-label="Filtrar" value={q} onChange={(e) => setQ(e.target.value)} style={{ flex: '1 1 220px' }} />
          {can('export') && <ExportButtons report="incidencias" filters={{ projects: [project.key], q: q.trim() || undefined }} />}
        </div>
        <div className="t-wrap">
          <table className="t">
            <thead><tr><th>Hecha</th><th>Clave</th><th>Título</th><th>Prioridad</th><th>Responsable</th><th>Estado</th></tr></thead>
            <tbody>
              {rows.map((i) => {
                const s = status(i.status_id)
                const isDone = s?.category === 'terminado'
                return (
                  <tr key={i.id} className={isDone ? 'done' : undefined}>
                    <td><input type="checkbox" checked={isDone} disabled={!can('edit_all') && !can('approve')} aria-label={`Marcar ${i.key} como terminada`} onChange={(e) => void toggle(i, e.target.checked)} /></td>
                    <td><Link to={`/proyectos/${project.key}/incidencias/${i.number}`}><b>{i.key}</b></Link></td>
                    <td><span className="tt" style={{ display: 'inline-flex', gap: 6, alignItems: 'center', flexWrap: 'wrap' }}><TypeDot type={i.type} /><KitTag issue={i} /><span style={kitTitleStyle(i)}>{i.title}</span></span></td>
                    <td><PriorityChip value={i.priority} /></td>
                    <td>{i.assignee?.name ?? '—'}</td>
                    <td>{s && <Chip tone={CATEGORY_TONE[s.category]}>{s.name}</Chip>}</td>
                  </tr>
                )
              })}
              {issues && rows.length === 0 && <tr><td colSpan={6} className="muted">Sin incidencias.</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

const COLUMNS = [
  { key: 'type', label: 'Tipo' },
  { key: 'priority', label: 'Prioridad' },
  { key: 'assignee', label: 'Responsable' },
  { key: 'points', label: 'Puntos' },
  { key: 'due', label: 'Vence' },
  { key: 'labels', label: 'Etiquetas' },
  { key: 'status', label: 'Estado' },
] as const

type ColKey = (typeof COLUMNS)[number]['key']
type BulkAction = 'assign' | 'sprint' | 'status' | 'label'

function savedColumns(): ColKey[] {
  try {
    const v = JSON.parse(localStorage.getItem('tf:tabla:columnas') ?? 'null')
    if (Array.isArray(v)) return v
  } catch {
    /* sin preferencias guardadas */
  }
  return ['type', 'priority', 'assignee', 'points', 'status']
}

/** Proyecto · Tabla: vista de hoja de cálculo con columnas a elección, edición en línea y exportación. */
export function TablePage() {
  const { project, can } = useProject()
  const { issues, setIssues, sprints, reload } = useIssues(project.key)
  const members = useMembers(project.key)
  const [cols, setCols] = useState<ColKey[]>(savedColumns)
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [bulk, setBulk] = useState<{ action: BulkAction; value: string }>({ action: 'assign', value: '' })
  const [preview, setPreview] = useState<{ selected: number; changing: number; keys: string[] } | null>(null)
  const [bulkError, setBulkError] = useState<string | null>(null)
  const [conflict, setConflict] = useState<string | null>(null)
  const [pick, setPick] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const editable = can('edit_all')
  const status = useStatus()

  const show = (c: ColKey) => cols.includes(c)
  const toggleCol = (c: ColKey) => {
    const next = show(c) ? cols.filter((x) => x !== c) : [...cols, c]
    setCols(next)
    try {
      localStorage.setItem('tf:tabla:columnas', JSON.stringify(next))
    } catch {
      /* el navegador no guarda preferencias: no pasa nada */
    }
  }

  const save = async (i: IssueRow, patch: Record<string, unknown>) => {
    const before = issues
    // S32-4: las fechas se guardan con la versión de la fila; si otra persona las cambió, se avisa (409).
    const body = 'due_on' in patch || 'start_on' in patch ? { ...patch, row_version: i.row_version } : patch
    try {
      const { data } = await api.patch<{ data: IssueRow }>(`/proyectos/${project.key}/incidencias/${i.number}`, body)
      setIssues((l) => l?.map((x) => (x.id === i.id ? data.data : x)) ?? null)
      notifyIssuesChanged()
    } catch (e) {
      setIssues(before)
      const err = readError(e)
      if (err.status === 409) setConflict(err.message)
      else setToast(err.message)
    }
  }

  // S33 (UX-02): acciones masivas con vista previa de cuántas cambian.
  const all = issues ?? []
  const allPicked = all.length > 0 && all.every((i) => picked.has(i.number))
  const togglePick = (n: number) => setPicked((p) => { const s = new Set(p); if (s.has(n)) s.delete(n); else s.add(n); return s })
  const bulkBody = (previewOnly: boolean) => ({ numbers: [...picked], action: bulk.action, value: bulk.value === '' ? null : Number(bulk.value), preview: previewOnly })
  const askPreview = async () => {
    setBulkError(null)
    try {
      const { data } = await api.post<{ data: { selected: number; changing: number; keys: string[] } }>(`/proyectos/${project.key}/incidencias/lote`, bulkBody(true))
      setPreview(data.data)
    } catch (e) {
      setBulkError(readError(e).message)
    }
  }
  const applyBulk = async () => {
    try {
      const { data } = await api.post<{ message: string; data: { failed: { key: string; reason: string }[] } }>(`/proyectos/${project.key}/incidencias/lote`, bulkBody(false))
      setPreview(null)
      setPicked(new Set())
      setToast(data.message + (data.data.failed.length ? ` ${data.data.failed.map((f) => `${f.key}: ${f.reason}`).join(' · ')}` : ''))
      await reload()
      notifyIssuesChanged()
    } catch (e) {
      setBulkError(readError(e).message)
      setPreview(null)
    }
  }
  const canBulk = editable || can('approve')

  const exportCsv = () => {
    const head = ['Clave', 'Título', ...COLUMNS.filter((c) => show(c.key)).map((c) => c.label)]
    const body = (issues ?? []).map((i) => [
      i.key,
      i.title,
      ...COLUMNS.filter((c) => show(c.key)).map((c) => {
        switch (c.key) {
          case 'type': return i.type?.name ?? ''
          case 'priority': return PRIORITIES.find((p) => p.key === i.priority)?.label ?? ''
          case 'assignee': return i.assignee?.name ?? ''
          case 'points': return i.points
          case 'due': return i.due_on ?? ''
          case 'labels': return i.labels.map((l) => l.name).join(', ')
          case 'status': return status(i.status_id)?.name ?? ''
        }
      }),
    ])
    const blob = new Blob([toCsv([head, ...body])], { type: 'text/csv;charset=utf-8' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `${project.key}-incidencias.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  }

  return (
    <ProjectShell title="Tabla">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Vista de hoja de cálculo: columnas configurables, edición en línea y cambios en lote.</p>
      <ConflictNotice message={conflict} onReload={() => { setConflict(null); void reload() }} />
      <Card title="Incidencias">
        {canBulk && picked.size > 0 && (
          <div className="bulk-bar" role="region" aria-label="Acciones en lote">
            <b>{picked.size} seleccionada(s)</b>
            <select className="in" aria-label="Acción" value={bulk.action} onChange={(e) => setBulk({ action: e.target.value as BulkAction, value: '' })}>
              {editable && <option value="assign">Asignar a</option>}
              {editable && <option value="sprint">Mover al sprint</option>}
              <option value="status">Cambiar el estado a</option>
              {editable && <option value="label">Agregar la etiqueta</option>}
            </select>
            <select className="in" aria-label="Valor" value={bulk.value} onChange={(e) => setBulk({ ...bulk, value: e.target.value })}>
              {bulk.action === 'assign' && <><option value="">Sin responsable</option>{members.map((m) => <option key={m.user_id} value={m.user_id}>{m.name}</option>)}</>}
              {bulk.action === 'sprint' && <><option value="">Backlog (sin sprint)</option>{(sprints ?? []).filter((s) => s.status !== 'cerrado').map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</>}
              {bulk.action === 'status' && <><option value="">Elige…</option>{project.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</>}
              {bulk.action === 'label' && <><option value="">Elige…</option>{project.labels.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</>}
            </select>
            <Button small variant="primary" onClick={() => void askPreview()}>Aplicar…</Button>
            <Button small onClick={() => setPicked(new Set())}>Quitar selección</Button>
          </div>
        )}
        {bulkError && <Notice>{bulkError}</Notice>}
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Button small onClick={() => setPick((v) => !v)} aria-expanded={pick}>Columnas</Button>
          {can('export') && <Button small onClick={exportCsv}>Exportar CSV</Button>}
          {can('export') && <ExportButtons report="incidencias" filters={{ projects: [project.key] }} />}
        </div>
        {pick && (
          <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap' }}>
            {COLUMNS.map((c) => <label key={c.key} className="check"><input type="checkbox" checked={show(c.key)} onChange={() => toggleCol(c.key)} /> {c.label}</label>)}
          </div>
        )}
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                {canBulk && <th style={{ width: 34 }}><input type="checkbox" aria-label="Seleccionar todas" checked={allPicked} onChange={() => setPicked(allPicked ? new Set() : new Set(all.map((i) => i.number)))} /></th>}
                <th>Clave</th>
                <th>Título</th>
                {COLUMNS.filter((c) => show(c.key)).map((c) => <th key={c.key}>{c.label}</th>)}
              </tr>
            </thead>
            <tbody>
              {(issues ?? []).map((i) => (
                <tr key={i.id} className={picked.has(i.number) ? 'picked' : undefined}>
                  {canBulk && <td><input type="checkbox" aria-label={`Seleccionar ${i.key}`} checked={picked.has(i.number)} onChange={() => togglePick(i.number)} /></td>}
                  <td><Link to={`/proyectos/${project.key}/incidencias/${i.number}`}><b>{i.key}</b></Link></td>
                  <td style={{ minWidth: 220 }}>
                    {editable ? <input className="cell-edit" defaultValue={i.title} aria-label={`Título de ${i.key}`} onBlur={(e) => e.target.value.trim() !== i.title && e.target.value.trim().length >= 2 && void save(i, { title: e.target.value.trim() })} /> : i.title}
                  </td>
                  {show('type') && (
                    <td>{editable ? <select className="cell-edit" value={i.type?.id} aria-label={`Tipo de ${i.key}`} onChange={(e) => void save(i, { type_id: Number(e.target.value) })}>{project.types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select> : i.type?.name}</td>
                  )}
                  {show('priority') && (
                    <td>{editable ? <select className="cell-edit" value={i.priority} aria-label={`Prioridad de ${i.key}`} onChange={(e) => void save(i, { priority: e.target.value as Priority })}>{PRIORITIES.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}</select> : <PriorityChip value={i.priority} />}</td>
                  )}
                  {show('assignee') && (
                    <td>{editable ? <select className="cell-edit" value={i.assignee?.id ?? ''} aria-label={`Responsable de ${i.key}`} onChange={(e) => void save(i, { assignee_id: e.target.value ? Number(e.target.value) : null })}><option value="">—</option>{members.map((m) => <option key={m.user_id} value={m.user_id}>{m.name}</option>)}</select> : (i.assignee?.name ?? '—')}</td>
                  )}
                  {show('points') && (
                    <td style={{ width: 80 }}>{editable ? <input className="cell-edit" type="number" min={0} max={100} defaultValue={i.points ?? ''} aria-label={`Puntos de ${i.key}`} onBlur={(e) => String(i.points ?? '') !== e.target.value && void save(i, { points: e.target.value === '' ? null : Number(e.target.value) })} /> : (i.points ?? '—')}</td>
                  )}
                  {show('due') && (
                    <td>{editable ? <input className="cell-edit" type="date" defaultValue={i.due_on ?? ''} aria-label={`Vencimiento de ${i.key}`} onChange={(e) => void save(i, { due_on: e.target.value || null })} /> : (i.due_on ?? '—')}</td>
                  )}
                  {show('labels') && <td>{i.labels.map((l) => l.name).join(', ') || '—'}</td>}
                  {show('status') && (
                    <td>{editable || can('approve') ? <select className="cell-edit" value={i.status_id} aria-label={`Estado de ${i.key}`} onChange={(e) => void save(i, { status_id: Number(e.target.value) })}>{project.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select> : status(i.status_id)?.name}</td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
      {preview && (
        <Modal title="Cambiar en lote" open onClose={() => setPreview(null)} footer={<><Button onClick={() => setPreview(null)}>Cancelar</Button><Button variant="primary" disabled={preview.changing === 0} onClick={() => void applyBulk()}>Cambiar {preview.changing}</Button></>}>
          <p style={{ margin: 0 }}>De {preview.selected} seleccionada(s), cambian <b>{preview.changing}</b>{preview.selected > preview.changing ? ` (las otras ${preview.selected - preview.changing} ya tienen ese valor)` : ''}.</p>
          {preview.keys.length > 0 && <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{preview.keys.join(', ')}{preview.changing > preview.keys.length ? '…' : ''}</p>}
          <p className="muted" style={{ margin: 0, fontSize: 13 }}>Se aplican las mismas reglas de la ficha (flujo de estados y permisos). Las que no se puedan cambiar se informan al final.</p>
        </Modal>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}
