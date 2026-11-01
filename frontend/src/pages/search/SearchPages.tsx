import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api, readError } from '../../lib/api'
import { toCsv } from '../../lib/csv'
import { priority, type Priority } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { ExportButtons } from '../reports/ReportsPages'
import { TYPE_LABEL, type SearchResult } from './types'
import './search.css'

const dmy = (d: string | null) => (d ? d.slice(0, 10).split('-').reverse().join('/') : '—')

/** Búsqueda (S7b-5): todos los resultados de una búsqueda, solo de lo que la persona puede ver. */
export function SearchPage() {
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const [term, setTerm] = useState(q)
  const { data, error } = useApi<{ q: string; results: SearchResult[] }>(q.trim().length >= 2 ? `/buscar?q=${encodeURIComponent(q.trim())}` : '/buscar?q=')
  const results = q.trim().length >= 2 ? data?.results ?? null : []

  return (
    <AppShell crumb="Proyectos" title="Búsqueda">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Busca en proyectos, incidencias, personas, comentarios, documentos, archivos y hallazgos (solo lo que puedes ver). Ctrl K abre el buscador.
      </p>
      <form
        className="card card-sec"
        style={{ flexDirection: 'row', gap: 10, alignItems: 'flex-end', flexWrap: 'wrap' }}
        onSubmit={(e) => {
          e.preventDefault()
          setParams(term.trim() ? { q: term.trim() } : {})
        }}
      >
        <div style={{ flex: '1 1 260px' }}>
          <TextField label="Buscar" type="search" value={term} onChange={(e) => setTerm(e.target.value)} placeholder="Por ejemplo: pagos" />
        </div>
        <Button variant="primary" type="submit">Buscar</Button>
      </form>
      {error && q.trim().length >= 2 && <Notice>{error}</Notice>}
      <Card title={q.trim().length >= 2 ? `Resultados para «${q.trim()}»` : 'Resultados'}>
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                <th scope="col">Tipo</th>
                <th scope="col">Resultado</th>
                <th scope="col">Proyecto</th>
                <th scope="col"><span className="sr-only">Abrir</span></th>
              </tr>
            </thead>
            <tbody>
              {results === null && (
                <tr><td colSpan={4} className="muted">Buscando…</td></tr>
              )}
              {results && results.length === 0 && (
                <tr><td colSpan={4} className="muted">{q.trim().length >= 2 ? 'Sin resultados.' : 'Escribe al menos 2 letras.'}</td></tr>
              )}
              {results?.map((r, i) => (
                <tr key={`${r.link}-${i}`}>
                  <td><Chip tone={r.type === 'hallazgo' ? 'crit' : 'gris'}>{TYPE_LABEL[r.type] ?? r.type}</Chip></td>
                  <td style={{ minWidth: 200 }}>{r.title}</td>
                  <td>{r.subtitle || '—'}</td>
                  <td><Link to={r.link}>Abrir</Link></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </AppShell>
  )
}

type FilterQuery = { q?: string; project?: string; priority?: Priority; state?: 'abiertas' | 'terminadas' | 'todas'; assignee?: 'yo' | 'nadie' | 'todos'; due?: 'vencidas' | 'semana' | 'todas' }
type Saved = { id: number; name: string; shared: boolean; query: FilterQuery; mine: boolean }
type FilterData = {
  total: number
  rows: { key: string; project_key: string; number: number; title: string; project: string; priority: Priority; status: string | null; done: boolean; assignee: string | null; due_on: string | null }[]
  projects: { key: string; name: string }[]
  saved: Saved[]
}

const FIELDS = ['q', 'project', 'priority', 'state', 'assignee', 'due'] as const

/** Filtros (S7b-5): búsqueda avanzada de incidencias de todos los proyectos visibles y filtros guardados. */
export function FiltersPage() {
  const [params, setParams] = useSearchParams()
  const current: FilterQuery = Object.fromEntries(FIELDS.map((k) => [k, params.get(k) ?? undefined]).filter(([, v]) => v)) as FilterQuery
  const qs = new URLSearchParams(Object.entries(current) as [string, string][]).toString()
  const { data, error, reload } = useApi<FilterData>(`/filtros/incidencias${qs ? `?${qs}` : ''}`)
  const [text, setText] = useState(current.q ?? '')
  const [saving, setSaving] = useState(false)
  const [name, setName] = useState('')
  const [shared, setShared] = useState(false)
  const [msg, setMsg] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)

  const set = (k: (typeof FIELDS)[number], v: string) => {
    const next = new URLSearchParams(params)
    if (v) next.set(k, v)
    else next.delete(k)
    setParams(next)
  }
  const apply = (q: FilterQuery) => {
    setText(q.q ?? '')
    setParams(new URLSearchParams(Object.entries(q).filter(([, v]) => v) as [string, string][]))
  }
  const same = (a: FilterQuery, b: FilterQuery) => FIELDS.every((k) => (a[k] ?? '') === (b[k] ?? ''))

  const save = async () => {
    setErr(null)
    try {
      await api.post('/filtros', { name: name.trim(), shared, query: current })
      setSaving(false)
      setName('')
      setShared(false)
      setMsg('Filtro guardado.')
      void reload()
    } catch (e) {
      setErr(readError(e).message)
    }
  }
  const remove = async (s: Saved) => {
    if (!window.confirm(`¿Quitar el filtro «${s.name}»?`)) return
    try {
      await api.delete(`/filtros/${s.id}`)
      setMsg('Filtro quitado.')
      void reload()
    } catch (e) {
      setMsg(readError(e).message)
    }
  }
  const exportCsv = () => {
    const head = ['Clave', 'Título', 'Proyecto', 'Prioridad', 'Estado', 'Responsable', 'Vence']
    const body = (data?.rows ?? []).map((r) => [r.key, r.title, r.project, priority(r.priority).label, r.status ?? '', r.assignee ?? '', r.due_on ?? ''])
    const blob = new Blob([toCsv([head, ...body])], { type: 'text/csv;charset=utf-8' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `incidencias-filtradas-${new Date().toISOString().slice(0, 10)}.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  }

  return (
    <AppShell crumb="Proyectos" title="Filtros" actions={<span style={{ display: 'inline-flex', gap: 8, flexWrap: 'wrap' }}><Button onClick={exportCsv} disabled={!data?.rows.length}>Exportar CSV</Button><ExportButtons report="incidencias" filters={{ projects: current.project ? [current.project] : undefined, q: current.q, priority: current.priority, state: current.state ?? 'abiertas', assignee_id: undefined }} /></span>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Búsqueda avanzada en todas las incidencias que puedes ver y filtros guardados.</p>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 16, minWidth: 0 }}>
          <form
            className="card card-sec sr-filters"
            onSubmit={(e) => {
              e.preventDefault()
              set('q', text.trim())
            }}
          >
            <TextField label="Buscar" type="search" value={text} onChange={(e) => setText(e.target.value)} onBlur={() => text.trim() !== (current.q ?? '') && set('q', text.trim())} placeholder="Título…" />
            <SelectField label="Proyecto" value={current.project ?? ''} onChange={(e) => set('project', e.target.value)}>
              <option value="">Todos</option>
              {data?.projects.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}
            </SelectField>
            <SelectField label="Prioridad" value={current.priority ?? ''} onChange={(e) => set('priority', e.target.value)}>
              <option value="">Toda prioridad</option>
              <option value="critica">Crítica</option>
              <option value="alta">Alta</option>
              <option value="media">Media</option>
              <option value="baja">Baja</option>
            </SelectField>
            <SelectField label="Estado" value={current.state ?? 'abiertas'} onChange={(e) => set('state', e.target.value === 'abiertas' ? '' : e.target.value)}>
              <option value="abiertas">Abiertas</option>
              <option value="terminadas">Terminadas</option>
              <option value="todas">Todas</option>
            </SelectField>
            <SelectField label="Responsable" value={current.assignee ?? 'todos'} onChange={(e) => set('assignee', e.target.value === 'todos' ? '' : e.target.value)}>
              <option value="todos">Cualquiera</option>
              <option value="yo">Yo</option>
              <option value="nadie">Sin asignar</option>
            </SelectField>
            <SelectField label="Vence" value={current.due ?? 'todas'} onChange={(e) => set('due', e.target.value === 'todas' ? '' : e.target.value)}>
              <option value="todas">Cualquier fecha</option>
              <option value="vencidas">Vencidas</option>
              <option value="semana">Vencen esta semana</option>
            </SelectField>
          </form>
          {error && <Notice>{error}</Notice>}
          <section className="card" style={{ overflow: 'hidden', padding: 0 }} aria-label="Incidencias">
            <div className="t-wrap">
              <table className="t">
                <thead>
                  <tr>
                    <th scope="col">Clave</th>
                    <th scope="col">Título</th>
                    <th scope="col">Proyecto</th>
                    <th scope="col">Prioridad</th>
                    <th scope="col">Estado</th>
                    <th scope="col">Responsable</th>
                    <th scope="col">Vence</th>
                  </tr>
                </thead>
                <tbody>
                  {!data && <tr><td colSpan={7} className="muted">Cargando…</td></tr>}
                  {data && data.rows.length === 0 && <tr><td colSpan={7} className="muted">Ninguna incidencia cumple estos filtros.</td></tr>}
                  {data?.rows.map((r) => (
                    <tr key={r.key}>
                      <td style={{ whiteSpace: 'nowrap' }}><Link to={`/proyectos/${r.project_key}/incidencias/${r.number}`}>{r.key}</Link></td>
                      <td style={{ minWidth: 200 }}>{r.title}</td>
                      <td>{r.project}</td>
                      <td><Chip tone={priority(r.priority).tone}>{priority(r.priority).label}</Chip></td>
                      <td>{r.status ?? '—'}</td>
                      <td>{r.assignee ?? <span className="muted">Sin asignar</span>}</td>
                      <td style={{ whiteSpace: 'nowrap' }}>{dmy(r.due_on)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {data && data.total > data.rows.length && <p className="muted" style={{ padding: '10px 16px', margin: 0, fontSize: 13 }}>Mostrando {data.rows.length} de {data.total}. Ajusta los filtros para ver menos.</p>}
          </section>
          <section className="card card-sec" aria-label="Filtros guardados">
            <h2 style={{ fontSize: 16, margin: 0 }}>Filtros guardados</h2>
            <ul className="sr-saved">
              {data && data.saved.length === 0 && <li className="muted" style={{ fontSize: 14 }}>Todavía no hay filtros guardados.</li>}
              {data?.saved.map((s) => (
                <li key={s.id}>
                  <button type="button" className={`btn${same(s.query, current) ? ' on' : ''}`} aria-pressed={same(s.query, current)} onClick={() => apply(s.query)}>
                    {s.name}
                    {s.shared && <span className="muted" style={{ fontWeight: 400, fontSize: 12 }}> · compartido</span>}
                  </button>
                  {s.mine && (
                    <button type="button" className="btn s" aria-label={`Quitar el filtro ${s.name}`} onClick={() => void remove(s)}>✕</button>
                  )}
                </li>
              ))}
            </ul>
            <div><Button onClick={() => setSaving(true)}>Guardar el filtro actual</Button></div>
          </section>
        </div>
      <Modal
        title="Guardar el filtro actual"
        open={saving}
        onClose={() => setSaving(false)}
        footer={
          <>
            <Button onClick={() => setSaving(false)}>Cancelar</Button>
            <Button variant="primary" disabled={name.trim().length < 2} onClick={() => void save()}>Guardar</Button>
          </>
        }
      >
        {err && <Notice>{err}</Notice>}
        <TextField label="Nombre" value={name} onChange={(e) => setName(e.target.value)} maxLength={80} placeholder="Por ejemplo: Mis críticas" />
        <label style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 14 }}>
          <input type="checkbox" checked={shared} onChange={(e) => setShared(e.target.checked)} /> Compartir con la organización
        </label>
      </Modal>
      <Toast message={msg} onDone={() => setMsg(null)} />
    </AppShell>
  )
}

type TrashRow = { type: 'proyecto' | 'incidencia' | 'archivo' | 'pagina'; id: number; title: string; project: string; deleted_by: string | null; deleted_at: string | null; purge_on: string | null; can_restore: boolean }
const TRASH_TYPE: Record<TrashRow['type'], string> = { proyecto: 'Proyecto', incidencia: 'Incidencia', archivo: 'Archivo', pagina: 'Página' }

/** Papelera (S7b-6): restaurar durante 30 días; borrar para siempre y vaciar, solo el Administrador. */
export function TrashPage() {
  const { data, error, reload } = useApi<{ rows: TrashRow[]; days: number; can_empty: boolean }>('/papelera')
  const [msg, setMsg] = useState<string | null>(null)
  const [emptying, setEmptying] = useState(false)
  const [confirmText, setConfirmText] = useState('')

  const act = async (fn: () => Promise<{ data: { message?: string } }>) => {
    try {
      const { data } = await fn()
      setMsg(data.message ?? 'Listo.')
      void reload()
    } catch (e) {
      setMsg(readError(e).message)
    }
  }

  return (
    <AppShell crumb="Proyectos" title="Papelera" actions={data?.can_empty ? <Button disabled={!data.rows.length} onClick={() => setEmptying(true)}>Vaciar papelera</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        Lo eliminado se puede restaurar durante {data?.days ?? 30} días. Los informes emitidos no se eliminan: solo se revocan.
      </p>
      {error && <EmptyState title={error} />}
      <Card title="Elementos eliminados">
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                <th scope="col">Elemento</th>
                <th scope="col">Tipo</th>
                <th scope="col">Proyecto</th>
                <th scope="col">Eliminado por</th>
                <th scope="col">Fecha</th>
                <th scope="col">Se borra el</th>
                <th scope="col"><span className="sr-only">Acciones</span></th>
              </tr>
            </thead>
            <tbody>
              {!data && !error && <tr><td colSpan={7} className="muted">Cargando…</td></tr>}
              {data && data.rows.length === 0 && <tr><td colSpan={7} className="muted">La papelera está vacía.</td></tr>}
              {data?.rows.map((r) => (
                <tr key={`${r.type}-${r.id}`}>
                  <td style={{ overflowWrap: 'anywhere', fontWeight: 600 }}>{r.title}</td>
                  <td>{TRASH_TYPE[r.type]}</td>
                  <td>{r.project}</td>
                  <td>{r.deleted_by ?? '—'}</td>
                  <td style={{ whiteSpace: 'nowrap' }}>{dmy(r.deleted_at)}</td>
                  <td style={{ whiteSpace: 'nowrap' }}>{dmy(r.purge_on)}</td>
                  <td>
                    <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                      {r.can_restore && (
                        <Button onClick={() => void act(() => api.post(`/papelera/${r.type}/${r.id}/restaurar`))} aria-label={`Restaurar ${r.title}`}>Restaurar</Button>
                      )}
                      {data.can_empty && (
                        <Button
                          aria-label={`Borrar para siempre ${r.title}`}
                          onClick={() => window.confirm(`¿Borrar para siempre «${r.title}»? No se puede deshacer.`) && void act(() => api.delete(`/papelera/${r.type}/${r.id}`))}
                        >
                          Borrar para siempre
                        </Button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
      <Modal
        title="Vaciar la papelera"
        open={emptying}
        onClose={() => setEmptying(false)}
        footer={
          <>
            <Button onClick={() => setEmptying(false)}>Cancelar</Button>
            <Button
              variant="primary"
              disabled={confirmText !== 'VACIAR'}
              onClick={() => {
                setEmptying(false)
                setConfirmText('')
                void act(() => api.delete('/papelera'))
              }}
            >
              Vaciar para siempre
            </Button>
          </>
        }
      >
        <p style={{ margin: 0, fontSize: 14 }}>Todo lo que está en la papelera se borra para siempre y no se puede recuperar. Escribe VACIAR para confirmar.</p>
        <TextField label="Confirmación" value={confirmText} onChange={(e) => setConfirmText(e.target.value)} autoComplete="off" />
      </Modal>
      <Toast message={msg} onDone={() => setMsg(null)} />
    </AppShell>
  )
}
