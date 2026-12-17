import { useState } from 'react'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { notifyIssuesChanged } from './projectHooks'
import { ProjectShell } from './ProjectRoute'
import '../collab/collab.css'

/**
 * S46 (KIT-01, KIT-02) · Proyecto › Importar kit: el CSV de Jira que acompaña a cada kit. Vista previa con nuevas,
 * cambiadas (y qué cambió), sin cambios y retiradas; luego todo o nada. Reimportar nunca borra ni toca estado,
 * responsable, sprint, horas ni comentarios.
 */

type Action = 'crear' | 'actualizar' | 'sin_cambios'
type Row = { row: number; id: string; type: 'epic' | 'story' | null; code: string | null; title: string; action: Action; changes: string[]; criteria: number; needs_review: boolean; errors: string[]; warnings: string[] }
type Preview = {
  token: string | null
  epics: number
  stories: number
  with_code: number
  criteria: number
  dependencies: number
  versions: string[]
  new_versions: string[]
  new_labels: string[]
  creates: number
  updates: number
  unchanged: number
  retires: number
  needs_review: number
  errors: number
  rows: Row[]
  retired: { id: number; code: string; title: string }[]
}
type ImportRow = { id: number; file_name: string; kit_version: string; sha256: string; user: string | null; created_at: string; counts: Record<string, number> }

/** «1 épica», «2 épicas». */
const n = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`

const ACTION: Record<Action, [string, ChipTone]> = { crear: ['Nueva', 'baja'], actualizar: ['Cambia', 'lila'], sin_cambios: ['Sin cambios', 'gris'] }
const FILTERS = [['todas', 'Todas'], ['crear', 'Nuevas'], ['actualizar', 'Cambian'], ['sin_cambios', 'Sin cambios'], ['errores', 'Con errores']] as const

export function KitImportPage() {
  const { project, can } = useProject()
  const history = useApi<ImportRow[]>(`/proyectos/${project.key}/kit/importaciones`)
  const [file, setFile] = useState<File | null>(null)
  const [version, setVersion] = useState('')
  const [preview, setPreview] = useState<Preview | null>(null)
  const [filter, setFilter] = useState<(typeof FILTERS)[number][0]>('todas')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  if (!can('edit_all')) return <ProjectShell title="Importar kit"><Card><EmptyState title="Importar un kit requiere el permiso «Editar todas»" /></Card></ProjectShell>

  const upload = async () => {
    if (!file) return
    const body = new FormData()
    body.append('file', file)
    body.append('kit_version', version.trim())
    setBusy(true); setErr(null); setDone(null); setPreview(null); setFilter('todas')
    try { setPreview((await api.post<{ data: Preview }>(`/proyectos/${project.key}/kit/vista-previa`, body)).data.data) } catch (e) { setErr(readError(e).message) } finally { setBusy(false) }
  }
  const confirm = async () => {
    if (!preview?.token) return
    setBusy(true); setErr(null)
    try {
      setDone((await api.post<{ message: string }>(`/proyectos/${project.key}/kit`, { token: preview.token })).data.message)
      setPreview(null); setFile(null)
      notifyIssuesChanged()
      await history.reload()
    } catch (e) { setErr(readError(e).message) } finally { setBusy(false) }
  }

  const rows = (preview?.rows ?? []).filter((r) => filter === 'todas' || (filter === 'errores' ? r.errors.length > 0 : r.action === filter))

  return (
    <ProjectShell title="Importar kit">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Lleva el backlog de un kit (el CSV de Jira que lo acompaña) al proyecto: cada épica queda como «Épica» y cada historia como «Requisito» con su código (ENT-01), sus criterios y sus dependencias. Para planillas propias usa «Importar».
      </p>
      <Card title="Subir el CSV del kit">
        <ol className="collab-steps">
          <li>Escribe la versión del kit que vas a importar (por ejemplo 1.9). Queda en el historial.</li>
          <li>Elige el CSV de Jira del kit (UTF-8, hasta 2 000 filas).</li>
          <li>Revisa la vista previa y confirma. Si alguna fila tiene errores no se importa nada.</li>
        </ol>
        <div className="collab-actions" style={{ alignItems: 'flex-end' }}>
          <TextField label="Versión del kit" value={version} maxLength={40} placeholder="1.9" onChange={(e) => { setVersion(e.target.value); setPreview(null) }} />
          <input className="in" type="file" accept=".csv,text/csv" aria-label="CSV del kit" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setPreview(null) }} />
          <Button variant="primary" disabled={!file || !version.trim() || busy} onClick={() => void upload()}>{busy && !preview ? 'Leyendo…' : 'Ver vista previa'}</Button>
        </div>
        <Notice>{err}</Notice>
        <Notice tone="ok">{done}</Notice>
      </Card>

      {preview && (
        <Card title="Vista previa">
          <p style={{ margin: 0 }}>
            {n(preview.epics, 'épica', 'épicas')} y {n(preview.stories, 'historia', 'historias')} ({preview.with_code} con código), {n(preview.criteria, 'criterio', 'criterios')} y {n(preview.dependencies, 'dependencia', 'dependencias')}.
            {preview.versions.length > 0 && <> Versiones: {preview.versions.join(', ')}{preview.new_versions.length > 0 && <> (se crean {preview.new_versions.join(', ')})</>}.</>}
          </p>
          <div className="collab-actions" role="group" aria-label="Resumen de la vista previa">
            <Chip tone="baja">{n(preview.creates, 'nueva', 'nuevas')}</Chip>
            <Chip tone="lila">{n(preview.updates, 'cambia', 'cambian')}</Chip>
            <Chip tone="gris">{preview.unchanged} sin cambios</Chip>
            <Chip tone={preview.retires ? 'media' : 'gris'}>{preview.retires} {preview.retires === 1 ? 'se retira' : 'se retiran'}</Chip>
            {preview.needs_review > 0 && <Chip tone="alta">{preview.needs_review} por volver a verificar</Chip>}
            {preview.errors > 0 ? <Chip tone="crit">{n(preview.errors, 'error', 'errores')}</Chip> : <Chip tone="ok">Sin errores</Chip>}
          </div>
          {preview.needs_review > 0 && <Notice tone="info">Las historias terminadas cuyos criterios cambian quedan «por volver a verificar». Su estado no cambia: lo decide una persona.</Notice>}
          <div className="qf" role="group" aria-label="Filtrar filas">
            {FILTERS.map(([key, label]) => (
              <button key={key} type="button" className={`btn s${filter === key ? ' on' : ''}`} aria-pressed={filter === key} onClick={() => setFilter(key)}>{label}</button>
            ))}
          </div>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Fila</th><th>Acción</th><th>Historia</th><th>Criterios</th><th>Revisión</th></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.row} className={r.errors.length ? 'collab-row-err' : undefined}>
                    <td>{r.row}</td>
                    <td><Chip tone={ACTION[r.action][1]}>{ACTION[r.action][0]}</Chip></td>
                    <td>{r.type === 'epic' ? <span className="muted">Épica · </span> : r.code && <b>{r.code} </b>}{r.title}{r.changes.length > 0 && <div className="muted" style={{ fontSize: 13 }}>Cambia: {r.changes.join(', ')}</div>}</td>
                    <td>{r.type === 'story' ? r.criteria : '—'}</td>
                    <td>{r.errors.length === 0 && r.warnings.length === 0 && !r.needs_review ? <span className="muted">Correcta</span> : <>{r.errors.map((e, i) => <div key={i} className="collab-err">{e}</div>)}{r.warnings.map((w, i) => <div key={i} className="muted">{w}</div>)}{r.needs_review && <div>Por volver a verificar</div>}</>}</td>
                  </tr>
                ))}
                {rows.length === 0 && <tr><td colSpan={5} className="muted">No hay filas con este filtro.</td></tr>}
              </tbody>
            </table>
          </div>
          {preview.retired.length > 0 && (
            <>
              <h3 style={{ fontSize: 15, margin: '12px 0 4px' }}>Ya no vienen en el kit (quedan retiradas, no se borran)</h3>
              <ul style={{ margin: 0, paddingLeft: 20 }}>{preview.retired.map((r) => <li key={r.id}><b>{r.code}</b> {r.title}</li>)}</ul>
            </>
          )}
          <div className="collab-actions">
            <Button variant="primary" disabled={!preview.token || busy} onClick={() => void confirm()}>Importar el kit</Button>
            {!preview.token && <span className="muted" style={{ fontSize: 13 }}>Corrige los errores en el archivo y vuelve a subirlo.</span>}
          </div>
        </Card>
      )}

      <Card title="Importaciones anteriores">
        {history.data && history.data.length > 0 ? (
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Fecha</th><th>Versión del kit</th><th>Archivo</th><th>Resultado</th><th>Quién</th></tr></thead>
              <tbody>
                {history.data.map((i) => (
                  <tr key={i.id}>
                    <td>{dateTime(i.created_at)}</td>
                    <td>{i.kit_version}</td>
                    <td>{i.file_name}<div className="muted" style={{ fontSize: 12 }} title={i.sha256}>SHA-256 {i.sha256.slice(0, 12)}…</div></td>
                    <td>{i.counts.creadas} nuevas, {i.counts.actualizadas} actualizadas, {i.counts.sin_cambios} sin cambios, {i.counts.retiradas} retiradas</td>
                    <td>{i.user ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <p className="muted" style={{ margin: 0 }}>{history.error ?? 'Todavía no se importó ningún kit en este proyecto.'}</p>
        )}
      </Card>
    </ProjectShell>
  )
}
