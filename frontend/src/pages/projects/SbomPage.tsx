import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Toast } from '../../components/feedback'
import { Button, Card, Chip, EmptyState, Table, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { SecurityShell } from './SecurityPages'
import { TechnologiesCard } from './TechnologiesCard'
import './sbom.css'

/** Proyecto · Seguridad · Componentes y licencias (S10): inventario del último SBOM, cambios y política de licencias. */

type Status = 'permitida' | 'revisar' | 'prohibida'
type Prio = 'critica' | 'alta' | 'media' | 'baja'
type Component = { id: number; name: string; version: string | null; purl: string | null; ecosystem: string | null; license: string | null; license_status: Status; vulns: number; worst: Prio | null }
type Change = { change: 'agregado' | 'quitado' | 'actualizado'; name: string; from_version: string | null; to_version: string | null; at: string | null }
type Data = {
  assets: { id: number; name: string; branch: string | null }[]
  asset: { id: number; name: string; branch: string | null } | null
  total: number
  rows: Component[]
  counts: Partial<Record<Status, number>>
  changes: Change[]
  watch: { finding_id: number; title: string; package: string | null; version: string | null; at: string | null; others: number } | null
  policy: { values: Record<string, Status>; groups: { key: string; name: string; examples: string }[] }
  can_edit_policy: boolean
}

const LICENSE: Record<Status, [string, ChipTone]> = { permitida: ['Permitida', 'ok'], revisar: ['Revisar', 'media'], prohibida: ['Prohibida', 'crit'] }
const PRIO: Record<Prio, [string, ChipTone]> = { critica: ['Crítica', 'crit'], alta: ['Alta', 'alta'], media: ['Media', 'media'], baja: ['Baja', 'baja'] }
const CHANGE: Record<Change['change'], [string, ChipTone]> = { agregado: ['Agregado', 'ok'], quitado: ['Quitado', 'gris'], actualizado: ['Actualizado', 'baja'] }

export function SbomTab() {
  const { project } = useProject()
  const [params, setParams] = useSearchParams()
  const [search, setSearch] = useState(params.get('q') ?? '')
  const [toast, setToast] = useState<string | null>(null)
  const query = new URLSearchParams()
  for (const k of ['asset_id', 'license', 'q']) if (params.get(k)) query.set(k, params.get(k)!)
  const base = `/proyectos/${project.key}/seguridad/componentes`
  const { data, error, reload } = useApi<Data>(`${base}${query.toString() ? `?${query}` : ''}`)

  useEffect(() => {
    const t = setTimeout(() => {
      if ((params.get('q') ?? '') !== search) setFilter('q', search)
    }, 300)
    return () => clearTimeout(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search])

  function setFilter(key: string, value: string) {
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    setParams(next, { replace: true })
  }

  const attention = (data?.counts.revisar ?? 0) + (data?.counts.prohibida ?? 0)
  const exportUrl = (fmt: 'cyclonedx' | 'spdx') => `/api${base}/${data?.asset?.id}/exportar/${fmt}`

  const [pageWanted, setPageWanted] = useState(1)
  const pageSize = 20
  const allRows = data?.rows ?? []
  const totalPages = Math.max(1, Math.ceil(allRows.length / pageSize))
  // Si al recargar quedan menos filas, no se queda en una página que ya no existe.
  const currentPage = Math.min(pageWanted, totalPages)
  const paginatedRows = allRows.slice((currentPage - 1) * pageSize, currentPage * pageSize)

  useEffect(() => {
    setPageWanted(1)
  }, [params])

  return (
    <SecurityShell
      slug="componentes"
      title="Componentes y licencias"
      intro="Inventario de lo que usa el código (del último SBOM de la rama principal), sus licencias y vulnerabilidades. Se vigila cada día contra OSV sin volver a escanear."
    >
      <Toast message={toast} onDone={() => setToast(null)} />
      <TechnologiesCard onMessage={setToast} />
      {error && <EmptyState title="No se pudo cargar el inventario"><p className="muted">{error}</p></EmptyState>}
      {data?.watch && (
        <div className="sbom-watch" role="status">
          <span className="sbom-watch-tag">Vigilancia{data.watch.at ? ` · ${dateTime(data.watch.at)}` : ''}</span>
          <span>
            Se publicó <b>{data.watch.title.split(':')[0]}</b>
            {data.watch.package && <> para <b>{data.watch.package}{data.watch.version ? ` ${data.watch.version}` : ''}</b></>}, que este proyecto usa. Se creó el hallazgo sin volver a escanear.
            {data.watch.others > 0 && ` También afecta a otros ${data.watch.others} proyectos de la organización.`}
          </span>
          <Link className="btn s" to={`/proyectos/${project.key}/seguridad/hallazgos/${data.watch.finding_id}`}>Ver hallazgo</Link>
        </div>
      )}

      {data && !data.asset && (
        <EmptyState title="Todavía no hay inventario de componentes">
          <p className="muted">El inventario llega con el SBOM: lo genera Syft cuando un runner escanea el repositorio, o lo envía el CI junto con los demás resultados (CycloneDX o SPDX). Revisa «Perfiles y escaneos» o «Conectar CI».</p>
        </EmptyState>
      )}

      <div className="sbom-grid">
      <div className="sbom-main">
      {data?.asset && (
        <Card>
          <div className="sbom-head">
            <h3 style={{ margin: 0 }}>
              {data.total} componentes · {data.asset.name}{data.asset.branch ? ` @ ${data.asset.branch}` : ''}
            </h3>
            <div className="sbom-actions">
              <a className="btn s" href={exportUrl('cyclonedx')} download>Exportar CycloneDX</a>
              <a className="btn s" href={exportUrl('spdx')} download>Exportar SPDX</a>
            </div>
          </div>
          <div className="sbom-filters">
            {data.assets.length > 1 && (
              <select className="in" aria-label="Activo" value={String(data.asset.id)} onChange={(e) => setFilter('asset_id', e.target.value)} style={{ width: 'auto', maxWidth: 260 }}>
                {data.assets.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
              </select>
            )}
            <div className="seg" role="group" aria-label="Filtro de licencias">
              <button type="button" className={`btn s${(params.get('license') ?? '') === '' ? ' on' : ''}`} aria-pressed={(params.get('license') ?? '') === ''} onClick={() => setFilter('license', '')}>Todos</button>
              <button type="button" className={`btn s${params.get('license') === 'atencion' ? ' on' : ''}`} aria-pressed={params.get('license') === 'atencion'} onClick={() => setFilter('license', 'atencion')}>Con licencia a revisar o prohibida ({attention})</button>
            </div>
            <input className="in" type="search" aria-label="Buscar componente" placeholder="Buscar componente…" value={search} onChange={(e) => setSearch(e.target.value)} style={{ maxWidth: 260 }} />
          </div>
          <Table<Component>
            rowKey={(r) => r.id}
            rows={paginatedRows}
            empty="Ningún componente con estos filtros."
            columns={[
              { key: 'name', title: 'Componente', render: (r) => <div className="sbom-name"><b>{r.name}</b>{r.purl && <small className="muted">{r.purl}</small>}</div> },
              { key: 'version', title: 'Versión', render: (r) => r.version ?? '—' },
              { key: 'eco', title: 'Tipo', render: (r) => r.ecosystem ?? '—' },
              { key: 'lic', title: 'Licencia', render: (r) => <span title={LICENSE[r.license_status][0]}><Chip tone={LICENSE[r.license_status][1]}>{r.license ?? 'Sin licencia'}</Chip><span className="sr-only"> ({LICENSE[r.license_status][0]})</span></span> },
              {
                key: 'vulns',
                title: 'Vulnerabilidades',
                render: (r) => r.vulns > 0
                  ? <Link className="sbom-vuln" to={`/proyectos/${project.key}/seguridad/hallazgos?q=${encodeURIComponent(r.name)}&category=sca`}>{r.vulns} {r.worst && <Chip tone={PRIO[r.worst][1]}>{PRIO[r.worst][0]}</Chip>}</Link>
                  : <span className="muted">0</span>,
              },
            ]}
          />
          <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '12px 16px', fontSize: 13.5, flexWrap: 'wrap' }} className="muted">
            <span>Mostrando {paginatedRows.length} de {allRows.length} componentes · {pageSize} por página</span>
            {totalPages > 1 && (
              <span style={{ marginLeft: 'auto', display: 'flex', gap: 6 }}>
                <Button small disabled={currentPage <= 1} onClick={() => setPageWanted(Math.max(1, currentPage - 1))}>Anterior</Button>
                <span style={{ alignSelf: 'center' }}>Página {currentPage} de {totalPages}</span>
                <Button small disabled={currentPage >= totalPages} onClick={() => setPageWanted(Math.min(totalPages, currentPage + 1))}>Siguiente</Button>
              </span>
            )}
          </div>
        </Card>
      )}

      {data?.asset && data.changes.length > 0 && (
        <Card>
          <h3 style={{ marginTop: 0 }}>Cambios recientes del inventario</h3>
          <ul className="sbom-changes">
            {data.changes.map((c, i) => (
              <li key={i}>
                <Chip tone={CHANGE[c.change][1]}>{CHANGE[c.change][0]}</Chip>
                <b>{c.name}</b>
                <span className="muted">
                  {c.change === 'actualizado' ? `${c.from_version ?? '—'} → ${c.to_version ?? '—'}` : (c.to_version ?? c.from_version ?? '')}
                </span>
                {c.at && <small className="muted">{dateTime(c.at)}</small>}
              </li>
            ))}
          </ul>
        </Card>
      )}

      </div>
      {data && <PolicyCard key={JSON.stringify(data.policy.values)} data={data} onSaved={(m) => { setToast(m); void reload() }} />}
      </div>
    </SecurityShell>
  )
}

function PolicyCard({ data, onSaved }: { data: Data; onSaved: (message: string) => void }) {
  const [values, setValues] = useState<Record<string, Status>>(data.policy.values)
  const [saving, setSaving] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const dirty = data.policy.groups.some((g) => values[g.key] !== data.policy.values[g.key])

  const save = async () => {
    setSaving(true)
    setErr(null)
    try {
      const { data: r } = await api.put<{ message: string }>('/org/politica-licencias', values)
      onSaved(r.message)
    } catch (e) {
      setErr(readError(e).message)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card>
      <h3 style={{ marginTop: 0, marginBottom: 4 }}>Política de licencias</h3>
      <p className="muted" style={{ margin: '0 0 12px', fontSize: 14 }}>
        De toda la organización. Una licencia prohibida crea un hallazgo de prioridad alta.
        {!data.can_edit_policy && ' Solo quien administra la organización puede cambiarla.'}
      </p>
      <div className="sbom-policy">
        {data.policy.groups.map((g) => (
          <div key={g.key} className="sbom-policy-row">
            <div>
              <b>{g.name}</b>
              <small className="muted">{g.examples}</small>
            </div>
            <div className="seg" role="radiogroup" aria-label={`Estado de ${g.name}`}>
              {(['permitida', 'revisar', 'prohibida'] as Status[]).map((s) => (
                <button
                  key={s}
                  type="button"
                  role="radio"
                  aria-checked={values[g.key] === s}
                  disabled={!data.can_edit_policy}
                  className={`btn s seg-${s}${values[g.key] === s ? ' on' : ''}`}
                  onClick={() => setValues({ ...values, [g.key]: s })}
                >
                  {LICENSE[s][0]}
                </button>
              ))}
            </div>
          </div>
        ))}
      </div>
      {err && <p className="sbom-err" role="alert">{err}</p>}
      {data.can_edit_policy && (
        <div style={{ marginTop: 12 }}>
          <Button variant="primary" disabled={!dirty || saving} onClick={() => void save()}>{saving ? 'Guardando…' : 'Guardar política'}</Button>
        </div>
      )}
    </Card>
  )
}
