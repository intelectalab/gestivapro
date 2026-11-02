import { useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Field, Table, Tabs } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import {
  DIMENSIONS, dmy, points, REPORT_STATE, RESULT, RETEST, shortStandards, STATUS, VERDICT,
  type AuditRow, type AuditStatus, type Comment, type ControlResult, type Options, type ReportRow, type Retest, type Score, type Standard,
} from '../../lib/audits'
import { dateTime } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import './audits.css'

/**
 * S11 · Auditorías: lista y catálogo de normas, y la auditoría con sus pestañas (alcance, controles,
 * pentest, hallazgos e informe). Lo que cada persona puede hacer lo decide el servidor (`can`).
 */

const PRIO: Record<string, [string, 'crit' | 'alta' | 'media' | 'baja']> = { critica: ['Crítica', 'crit'], alta: ['Alta', 'alta'], media: ['Media', 'media'], baja: ['Baja', 'baja'] }
const FINDING_STATUS: Record<string, string> = { nuevo: 'Nuevo', en_correccion: 'En corrección', corregido: 'Corregido · por verificar', cerrado: 'Cerrado', falso_positivo: 'Falso positivo', riesgo_aceptado: 'Riesgo aceptado' }

function StatusChip({ status }: { status: AuditStatus }) {
  return <Chip tone={STATUS[status][1]}>{STATUS[status][0]}</Chip>
}

function VerdictChip({ verdict }: { verdict: AuditRow['verdict'] }) {
  return verdict ? <Chip tone={VERDICT[verdict][1]}>{VERDICT[verdict][0]}</Chip> : <span className="muted">—</span>
}

// ───────────────────────── Lista y normas ─────────────────────────

type ListData = { audits: AuditRow[]; projects: { id: number; name: string; key: string }[]; next_code: string }

export function AuditsPage() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('vista') === 'normas' ? 'normas' : 'auditorias'
  const { data, error } = useApi<ListData>('/auditorias')
  const [creating, setCreating] = useState(false)

  return (
    <AppShell
      crumb="Proyectos › Organización"
      title="Auditorías"
      actions={data && data.projects.length > 0 ? <Button variant="primary" onClick={() => setCreating(true)}>+ Nueva auditoría</Button> : undefined}
      tabs={<Tabs items={[{ key: 'auditorias', label: 'Auditorías' }, { key: 'normas', label: 'Normas' }]} current={tab} onChange={(k) => setParams(k === 'normas' ? { vista: 'normas' } : {}, { replace: true })} />}
    >
      <p className="muted au-intro">Encargos formales con alcance, normas, auditor y revisor. Terminan en un informe con QR que cualquiera puede verificar.</p>
      {error && <EmptyState title={error} />}
      {tab === 'auditorias' ? <AuditList rows={data?.audits ?? null} /> : <StandardsTab />}
      {data && creating && <NewAuditModal projects={data.projects} code={data.next_code} onClose={() => setCreating(false)} />}
    </AppShell>
  )
}

function AuditList({ rows }: { rows: AuditRow[] | null }) {
  const navigate = useNavigate()
  if (rows && rows.length === 0) {
    return (
      <EmptyState title="Todavía no hay auditorías">
        <p className="muted">Las auditorías las crea quien tiene el rol Auditor en un proyecto. Si esperabas ver alguna, pide al líder del proyecto que te agregue como Auditor o Revisor de auditoría.</p>
      </EmptyState>
    )
  }
  return (
    <section className="card" style={{ padding: 0, overflow: 'hidden' }}>
      <div className="t-wrap">
        <table className="t">
          <thead>
            <tr>
              {['Código', 'Auditoría', 'Cliente / proveedor', 'Normas', 'Estado', 'Puntaje', 'Dictamen', 'Vigencia'].map((h) => <th key={h} scope="col">{h}</th>)}
            </tr>
          </thead>
          <tbody>
            {!rows && <tr><td colSpan={8} className="muted">Cargando…</td></tr>}
            {rows?.map((a) => (
              <tr key={a.id} style={{ cursor: 'pointer' }} onClick={() => navigate(`/auditorias/${a.id}`)}>
                <td style={{ whiteSpace: 'nowrap' }}><Link to={`/auditorias/${a.id}`} onClick={(e) => e.stopPropagation()} style={{ fontWeight: 700 }}>{a.code}</Link></td>
                <td>{a.title}{a.project && <div className="muted" style={{ fontSize: 12 }}>{a.project.name}</div>}</td>
                <td>{a.client_name}{a.provider_name && <div className="muted" style={{ fontSize: 12 }}>{a.provider_name}</div>}</td>
                <td style={{ fontSize: 13 }}>{shortStandards(a.standards_label) || '—'}</td>
                <td><StatusChip status={a.status} /></td>
                <td><b>{points(a.score)}</b></td>
                <td><VerdictChip verdict={a.verdict} /></td>
                <td style={{ fontSize: 13 }}>
                  {a.status === 'revocada' && a.revoked_at ? `Revocado el ${dmy(a.revoked_at)}` : a.valid_until ? `hasta ${dmy(a.valid_until)}` : '—'}
                  {a.report_state === 'vencido' && <div><Chip tone="media">Vencido</Chip></div>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}

function StandardsTab() {
  const { data, error, reload } = useApi<{ standards: Standard[]; dimensions: Record<string, string> }>('/auditorias/normas')
  const { can } = useSession()
  const [adding, setAdding] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const asvs = data?.standards.find((s) => s.code === 'ASVS5')

  async function remove(s: Standard) {
    if (!confirm(`¿Quitar la norma ${s.code}?`)) return
    try {
      const { data } = await api.delete<{ message: string }>(`/auditorias/normas/${s.id}`)
      setToast(data.message)
      reload()
    } catch (e) {
      setToast((e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'No se pudo quitar.')
    }
  }

  return (
    <>
      <Toast message={toast} onDone={() => setToast(null)} />
      {error && <EmptyState title={error} />}
      <Card title="Catálogo de normas">
        <div className="au-filters">
          <p className="muted" style={{ margin: 0, flex: '1 1 300px', fontSize: 14 }}>Las normas de fábrica son de todas las organizaciones y no se cambian. Puedes agregar normas propias desde un CSV con «código;título;capítulo».</p>
          {can('settings_manage') && <Button onClick={() => setAdding(true)}>Agregar norma propia</Button>}
        </div>
        <Table<Standard>
          rowKey={(s) => s.id}
          rows={data?.standards ?? []}
          empty={data ? 'No hay normas.' : 'Cargando…'}
          columns={[
            { key: 'name', title: 'Norma', render: (s) => <div className="au-std"><b>{s.name}</b><small className="muted">{s.code}{s.version ? ` · ${s.version}` : ''}</small></div> },
            { key: 'dim', title: 'Dimensión', render: (s) => DIMENSIONS[s.dimension] ?? s.dimension },
            { key: 'n', title: 'Controles', render: (s) => (s.levels ? `N1 ${s.levels['1']} · N2 ${s.levels['2']} · N3 ${s.levels['3']}` : s.controls) },
            { key: 'o', title: 'Origen', render: (s) => (s.factory ? <Chip tone="baja">De fábrica</Chip> : <Chip tone="lila">Propia</Chip>) },
            { key: 'a', title: '', render: (s) => (!s.factory && can('settings_manage') ? <Button small onClick={() => remove(s)}>Quitar</Button> : null) },
          ]}
        />
        {asvs?.attribution && (
          <p className="muted" style={{ fontSize: 12.5, marginBottom: 0 }}>
            Requisitos de ASVS: {asvs.attribution}. {asvs.source_url && <a href={asvs.source_url} target="_blank" rel="noreferrer">Fuente oficial</a>}
          </p>
        )}
      </Card>
      {adding && data && <NewStandardModal dimensions={data.dimensions} onClose={() => setAdding(false)} onDone={(m) => { setAdding(false); setToast(m); reload() }} />}
    </>
  )
}

function NewStandardModal({ dimensions, onClose, onDone }: { dimensions: Record<string, string>; onClose: () => void; onDone: (m: string) => void }) {
  const [form, setForm] = useState({ code: '', name: '', version: '', dimension: 'procesos' })
  const [file, setFile] = useState<File | null>(null)
  const { busy, error, run, field } = useSubmit()

  function submit(e?: FormEvent) {
    e?.preventDefault()
    run(async () => {
      const body = new FormData()
      Object.entries(form).forEach(([k, v]) => v && body.append(k, v))
      if (file) body.append('file', file)
      const { data } = await api.post<{ message: string }>('/auditorias/normas', body)
      onDone(data.message)
    })
  }

  return (
    <Modal title="Agregar norma propia" open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy} onClick={() => submit()}>Crear norma</Button></>}>
      <form className="au-form" onSubmit={submit}>
        <Notice>{error?.message}</Notice>
        <TextField label="Código" value={form.code} error={field('code')} onChange={(e) => setForm({ ...form, code: e.target.value })} hint="Letras, números, punto o guion. Ej.: POL-INT" required />
        <TextField label="Nombre" value={form.name} error={field('name')} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
        <TextField label="Versión" value={form.version} onChange={(e) => setForm({ ...form, version: e.target.value })} />
        <SelectField label="Dimensión del puntaje" value={form.dimension} onChange={(e) => setForm({ ...form, dimension: e.target.value })}>
          {Object.entries(dimensions).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
        </SelectField>
        <Field label="Controles (CSV: código;título;capítulo)">
          <input className="in" type="file" accept=".csv,text/csv,text/plain" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        </Field>
        {field('file') && <span className="sbom-err" style={{ color: 'var(--danger)', fontSize: 13 }}>{field('file')}</span>}
      </form>
    </Modal>
  )
}

/** Normas elegidas en un formulario: id → nivel (solo ASVS usa nivel). */
type Picked = Record<number, number | null>

function StandardPicker({ standards, picked, onChange }: { standards: Standard[]; picked: Picked; onChange: (p: Picked) => void }) {
  return (
    <div className="au-checks" role="group" aria-label="Normas">
      {standards.map((s) => {
        const on = s.id in picked
        return (
          <label key={s.id}>
            <input type="checkbox" checked={on} onChange={() => { const next = { ...picked }; if (on) delete next[s.id]; else next[s.id] = s.has_levels ? 2 : null; onChange(next) }} />
            {s.name}{s.version ? ` ${s.version}` : ''}
            {s.has_levels && on && (
              <select className="in" aria-label={`Nivel de ${s.code}`} value={picked[s.id] ?? 2} onChange={(e) => onChange({ ...picked, [s.id]: Number(e.target.value) })}>
                {[1, 2, 3].map((l) => <option key={l} value={l}>Nivel {l}{s.levels ? ` · ${s.levels[String(l)]} controles` : ''}</option>)}
              </select>
            )}
          </label>
        )
      })}
    </div>
  )
}

function NewAuditModal({ projects, code, onClose }: { projects: ListData['projects']; code: string; onClose: () => void }) {
  const navigate = useNavigate()
  const [projectKey, setProjectKey] = useState(projects[0]?.key ?? '')
  const project = projects.find((p) => p.key === projectKey)
  const { data: options } = useApi<Options>(`/auditorias/opciones/${projectKey}`)
  const { data: catalog } = useApi<{ standards: Standard[] }>('/auditorias/normas')
  const [form, setForm] = useState({ title: '', client_name: '', provider_name: '', auditor_id: '', reviewer_id: '', version_id: '', scope: '', out_of_scope: '' })
  const [picked, setPicked] = useState<Picked>({})
  const [assets, setAssets] = useState<number[]>([])
  const { busy, error, run, field } = useSubmit()
  const { me } = useSession()

  useEffect(() => {
    if (!options) return
    setAssets(options.assets.map((a) => a.id))
    setForm((f) => ({
      ...f,
      auditor_id: String(options.auditors.find((a) => a.id === me?.user.id)?.id ?? options.auditors[0]?.id ?? ''),
      reviewer_id: String(options.reviewers.find((r) => r.id !== me?.user.id)?.id ?? ''),
      version_id: '',
    }))
  }, [options, me?.user.id])

  function submit(e?: FormEvent) {
    e?.preventDefault()
    run(async () => {
      const { data } = await api.post<{ data: { id: number } }>('/auditorias', {
        project_id: project?.id,
        title: form.title, client_name: form.client_name, provider_name: form.provider_name || null,
        auditor_id: Number(form.auditor_id), reviewer_id: Number(form.reviewer_id), version_id: form.version_id ? Number(form.version_id) : null,
        scope: form.scope || null, out_of_scope: form.out_of_scope || null, asset_ids: assets,
        standards: Object.entries(picked).map(([id, level]) => ({ id: Number(id), level })),
      })
      navigate(`/auditorias/${data.data.id}`)
    })
  }

  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })

  return (
    <Modal title={`Nueva auditoría · ${code}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy} onClick={() => submit()}>Crear y planificar</Button></>}>
      <form className="au-form two" onSubmit={submit} style={{ maxHeight: '64vh', overflowY: 'auto', paddingRight: 4 }}>
        <div className="full"><Notice>{error?.message}</Notice></div>
        <div className="full"><TextField label="Título" value={form.title} error={field('title')} onChange={set('title')} placeholder="Seguridad Portal de Pagos 2.4" required /></div>
        <TextField label="Cliente" value={form.client_name} error={field('client_name')} onChange={set('client_name')} required />
        <TextField label="Proveedor evaluado" value={form.provider_name} onChange={set('provider_name')} />
        <div className="full">
          <SelectField label="Proyecto" value={projectKey} onChange={(e) => setProjectKey(e.target.value)}>
            {projects.map((p) => <option key={p.key} value={p.key}>{p.name}</option>)}
          </SelectField>
        </div>
        <SelectField label="Auditor" value={form.auditor_id} error={field('auditor_id')} onChange={set('auditor_id')}>
          {options?.auditors.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </SelectField>
        <SelectField label="Revisor (no puede ser el auditor)" value={form.reviewer_id} error={field('reviewer_id')} onChange={set('reviewer_id')}>
          <option value="">Elige…</option>
          {options?.reviewers.map((r) => <option key={r.id} value={r.id} disabled={String(r.id) === form.auditor_id}>{r.name}</option>)}
        </SelectField>
        <div className="full">
          <Field label="Normas">{catalog ? <StandardPicker standards={catalog.standards} picked={picked} onChange={setPicked} /> : <span className="muted">Cargando…</span>}</Field>
          {field('standards') && <div style={{ color: 'var(--danger)', fontSize: 13 }}>{field('standards')}</div>}
        </div>
        <div className="full">
          <Field label="Activos incluidos">
            <div className="au-checks">
              {options?.assets.length === 0 && <span className="muted">El proyecto no tiene activos. Regístralos en Seguridad › Activos.</span>}
              {options?.assets.map((a) => (
                <label key={a.id}><input type="checkbox" checked={assets.includes(a.id)} onChange={() => setAssets(assets.includes(a.id) ? assets.filter((x) => x !== a.id) : [...assets, a.id])} />{a.name}</label>
              ))}
            </div>
          </Field>
        </div>
        <SelectField label="Versión evaluada" value={form.version_id} onChange={set('version_id')}>
          <option value="">Sin versión</option>
          {options?.versions.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
        </SelectField>
        <span />
        <div className="full"><Field label="Alcance y limitaciones"><textarea className="in" value={form.scope} onChange={set('scope')} placeholder="Aplicación web y API de la versión 2.4 en el entorno de QA." /></Field></div>
        <div className="full"><Field label="Fuera de alcance"><textarea className="in" value={form.out_of_scope} onChange={set('out_of_scope')} placeholder="Infraestructura del proveedor de pagos; pruebas de carga." /></Field></div>
      </form>
    </Modal>
  )
}

// ───────────────────────── Detalle ─────────────────────────

type Detail = {
  audit: AuditRow & {
    auditor_id: number; reviewer_id: number; asset_ids: number[]; version_id: number | null; scope: string | null; out_of_scope: string | null; summary: string | null; review_note: string | null
    visible_to_client: boolean; started_at: string | null; submitted_at: string | null
    standards: { id: number; code: string; name: string; version: string | null; level: number | null; has_levels: boolean }[]
  }
  project: { id: number; name: string; key: string }
  score: Score
  thresholds: { pass: number; observe: number; validity_months: number }
  reports: ReportRow[]
  comments: Comment[]
  options: Options
  can: { perform: boolean; issue: boolean; edit: boolean }
}

const TABS = [
  { key: 'alcance', label: 'Alcance y normas' },
  { key: 'controles', label: 'Controles y puntaje' },
  { key: 'pentest', label: 'Pentest' },
  { key: 'hallazgos', label: 'Hallazgos incluidos' },
  { key: 'informe', label: 'Informe' },
]

function Steps({ status }: { status: AuditStatus }) {
  const order: AuditStatus[] = ['planificada', 'en_ejecucion', 'en_revision', 'emitida']
  const at = status === 'revocada' ? 3 : order.indexOf(status)
  return (
    <div className="au-steps" aria-label="Avance de la auditoría">
      {order.map((s, i) => {
        const cls = status === 'revocada' && i === 3 ? 'revoked' : i < at || (status === 'emitida' && i === 3) ? 'done' : i === at ? 'now' : ''
        const label = status === 'revocada' && i === 3 ? 'Revocada' : STATUS[s][0]
        return <div key={s} className={`au-step ${cls}`} aria-current={i === at ? 'step' : undefined}>{i + 1} · {label}{cls === 'done' ? ' ✓' : ''}</div>
      })}
    </div>
  )
}

export function AuditDetailPage() {
  const { id = '', tab = 'alcance' } = useParams()
  const navigate = useNavigate()
  const { data, error, reload } = useApi<Detail>(`/auditorias/${id}`)
  const [toast, setToast] = useState<string | null>(null)
  const current = TABS.some((t) => t.key === tab) ? tab : 'alcance'
  const notify = (m: string) => { setToast(m); reload() }

  if (error) {
    return <AppShell crumb="Proyectos › Auditorías" title="Auditoría"><EmptyState title={error}><p><Link to="/auditorias">Volver a Auditorías</Link></p></EmptyState></AppShell>
  }

  const a = data?.audit
  return (
    <AppShell
      crumb="Proyectos › Auditorías"
      title={a ? `${a.code} · ${a.title}` : 'Auditoría'}
      actions={a ? <StatusChip status={a.status} /> : undefined}
      tabs={<Tabs items={TABS} current={current} onChange={(k) => navigate(`/auditorias/${id}/${k}`, { replace: true })} />}
    >
      <Toast message={toast} onDone={() => setToast(null)} />
      {!data && <p className="muted">Cargando…</p>}
      {data && a && (
        <>
          <p className="muted au-intro">
            <Link to="/auditorias">Auditorías</Link> · Proyecto <Link to={`/proyectos/${data.project.key}/resumen`}>{data.project.name}</Link> · Cliente {a.client_name}{a.provider_name ? ` · proveedor ${a.provider_name}` : ''} · auditor {a.auditor} · revisor {a.reviewer}
          </p>
          <Steps status={a.status} />
          {a.review_note && a.status === 'en_ejecucion' && <div className="au-note"><b>Nota del revisor:</b> {a.review_note}</div>}
          {current === 'alcance' && <ScopeTab d={data} notify={notify} />}
          {current === 'controles' && <ControlsTab d={data} notify={notify} />}
          {current === 'pentest' && <PentestTab d={data} notify={notify} />}
          {current === 'hallazgos' && <FindingsTab d={data} notify={notify} />}
          {current === 'informe' && <ReportTab d={data} notify={notify} />}
        </>
      )}
    </AppShell>
  )
}

/** Acción del flujo (iniciar, enviar, devolver, emitir, corregir, revocar). */
function useTransition(id: number, notify: (m: string) => void) {
  const submit = useSubmit()
  const go = (action: string, extra: Record<string, string> = {}) =>
    submit.run(async () => {
      const { data } = await api.post<{ message: string }>(`/auditorias/${id}/estado`, { action, ...extra })
      notify(data.message)
    })
  return { ...submit, go }
}

function ScopeTab({ d, notify }: { d: Detail; notify: (m: string) => void }) {
  const a = d.audit
  const navigate = useNavigate()
  const { data: catalog } = useApi<{ standards: Standard[] }>('/auditorias/normas')
  const [form, setForm] = useState({ title: a.title, client_name: a.client_name, provider_name: a.provider_name ?? '', auditor_id: String(a.auditor_id), reviewer_id: String(a.reviewer_id), version_id: a.version_id ? String(a.version_id) : '', scope: a.scope ?? '', out_of_scope: a.out_of_scope ?? '' })
  const [picked, setPicked] = useState<Picked>(Object.fromEntries(a.standards.map((s) => [s.id, s.level])))
  const [assets, setAssets] = useState<number[]>(a.asset_ids)
  const { busy, error, ok, run, field } = useSubmit()
  const flow = useTransition(a.id, notify)
  const edit = d.can.edit
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value })

  function save(e?: FormEvent) {
    e?.preventDefault()
    run(async () => {
      const { data } = await api.put<{ message: string }>(`/auditorias/${a.id}`, {
        title: form.title, client_name: form.client_name, provider_name: form.provider_name || null,
        auditor_id: Number(form.auditor_id), reviewer_id: Number(form.reviewer_id), version_id: form.version_id ? Number(form.version_id) : null,
        scope: form.scope || null, out_of_scope: form.out_of_scope || null, asset_ids: assets,
        standards: Object.entries(picked).map(([id, level]) => ({ id: Number(id), level })),
      })
      notify(data.message)
    })
  }

  async function remove() {
    if (!confirm(`¿Quitar la auditoría ${a.code}? Solo se puede mientras está planificada.`)) return
    await flow.run(async () => {
      await api.delete(`/auditorias/${a.id}`)
      navigate('/auditorias')
    })
  }

  const assetName = (id: number) => d.options.assets.find((x) => x.id === id)?.name ?? `Activo ${id}`
  const counts = (s: Detail['audit']['standards'][number]) => {
    const row = d.score.by_standard.find((b) => b.code === s.code)
    return row ? row.cumple + row.parcial + row.no_cumple + row.no_aplica + row.pendiente : '—'
  }

  return (
    <div className="au-grid">
      <div className="au-main">
        <Card title="Alcance">
          {edit ? (
            <form className="au-form two" onSubmit={save}>
              <div className="full"><Notice>{error?.message}</Notice><Notice tone="ok">{ok}</Notice></div>
              <div className="full"><TextField label="Título" value={form.title} onChange={set('title')} /></div>
              <TextField label="Cliente" value={form.client_name} onChange={set('client_name')} />
              <TextField label="Proveedor evaluado" value={form.provider_name} onChange={set('provider_name')} />
              <SelectField label="Auditor" value={form.auditor_id} error={field('auditor_id')} onChange={set('auditor_id')}>
                {d.options.auditors.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
              </SelectField>
              <SelectField label="Revisor (no puede ser el auditor)" value={form.reviewer_id} error={field('reviewer_id')} onChange={set('reviewer_id')}>
                {d.options.reviewers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
              </SelectField>
              <div className="full">
                <Field label="Activos incluidos">
                  <div className="au-checks">
                    {d.options.assets.map((x) => <label key={x.id}><input type="checkbox" checked={assets.includes(x.id)} onChange={() => setAssets(assets.includes(x.id) ? assets.filter((y) => y !== x.id) : [...assets, x.id])} />{x.name}</label>)}
                  </div>
                </Field>
              </div>
              <SelectField label="Versión" value={form.version_id} onChange={set('version_id')}>
                <option value="">Sin versión</option>
                {d.options.versions.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
              </SelectField>
              <span />
              <div className="full"><Field label="Alcance y limitaciones"><textarea className="in" value={form.scope} onChange={set('scope')} /></Field></div>
              <div className="full"><Field label="Fuera de alcance y limitaciones"><textarea className="in" value={form.out_of_scope} onChange={set('out_of_scope')} /></Field></div>
              <div className="full">
                <Field label="Normas">{catalog ? <StandardPicker standards={catalog.standards} picked={picked} onChange={setPicked} /> : <span className="muted">Cargando…</span>}</Field>
                <p className="muted" style={{ fontSize: 12.5, margin: '6px 0 0' }}>Si quitas una norma o bajas el nivel, se borran los resultados de los controles que salen del alcance.</p>
              </div>
              <div className="full au-actions"><Button type="submit" variant="primary" disabled={busy}>Guardar</Button></div>
            </form>
          ) : (
            <dl className="au-form two" style={{ margin: 0 }}>
              <div><dt className="muted">Activos incluidos</dt><dd style={{ margin: 0 }}>{a.asset_ids.length ? a.asset_ids.map(assetName).join(', ') : '—'}</dd></div>
              <div><dt className="muted">Versión</dt><dd style={{ margin: 0 }}>{d.options.versions.find((v) => v.id === a.version_id)?.name ?? '—'}</dd></div>
              <div className="full"><dt className="muted">Alcance y limitaciones</dt><dd style={{ margin: 0, whiteSpace: 'pre-line' }}>{a.scope ?? '—'}</dd></div>
              <div className="full"><dt className="muted">Fuera de alcance</dt><dd style={{ margin: 0, whiteSpace: 'pre-line' }}>{a.out_of_scope ?? '—'}</dd></div>
            </dl>
          )}
        </Card>
      </div>
      <div className="au-side">
        <Card title="Normas">
          <Table
            rowKey={(s) => s.id}
            rows={a.standards}
            empty="Sin normas."
            columns={[
              { key: 'n', title: 'Norma', render: (s) => `${s.name}${s.version ? ` (${s.version})` : ''}` },
              { key: 'l', title: 'Nivel', render: (s) => (s.level ? `Nivel ${s.level}` : '—') },
              { key: 'c', title: 'Controles', render: (s) => counts(s) },
            ]}
          />
        </Card>
        {a.status === 'planificada' && d.can.perform && (
          <Card title="Empezar">
            <Notice>{flow.error?.message}</Notice>
            <p className="muted" style={{ fontSize: 13.5, marginTop: 0 }}>Al iniciar se pueden evaluar controles y cargar pentest. Necesita al menos una norma y un activo.</p>
            <div className="au-actions">
              <Button variant="primary" disabled={flow.busy} onClick={() => flow.go('iniciar')}>Iniciar auditoría</Button>
              <Button disabled={flow.busy} onClick={remove}>Quitar</Button>
            </div>
          </Card>
        )}
      </div>
    </div>
  )
}

function ScorePanel({ d, score }: { d: Detail; score: Score }) {
  return (
    <section className="card card-sec" style={{ display: 'grid', gap: 12 }}>
      <h2 style={{ margin: 0 }}>Puntaje por dimensión</h2>
      {Object.entries(DIMENSIONS).map(([k, label]) => {
        const v = score.dimensions[k]
        return (
          <div key={k} className="au-bar">
            <span>{label}</span>
            <div className="track" aria-hidden><i style={{ width: `${v ?? 0}%` }} /></div>
            <b>{v === null || v === undefined ? '—' : points(v)}</b>
          </div>
        )
      })}
      <div className="au-total">
        <span>Puntaje total <b>{points(score.total)}</b></span>
        {score.verdict ? <VerdictChip verdict={score.verdict} /> : <span className="muted">Sin datos</span>}
      </div>
      {score.capped && <span style={{ fontSize: 12.5, color: 'var(--chip-crit)' }}>No puede ser «Aprobado» mientras haya un hallazgo crítico abierto incluido en el informe.</span>}
      <span className="muted" style={{ fontSize: 12 }}>Aprobado desde {d.thresholds.pass} · con observaciones desde {d.thresholds.observe} (ajustable por organización).</span>
    </section>
  )
}

type ControlRow = { id: number; code: string; title: string; chapter: string | null; level: number | null; standard: string; standard_id: number; result: ControlResult; evidence: string | null; file: { id: number; name: string } | null; missing_evidence: boolean; suggestion?: { result: ControlResult; reason: string } | null }

function ControlsTab({ d, notify }: { d: Detail; notify: (m: string) => void }) {
  const a = d.audit
  const [std, setStd] = useState<string>(String(a.standards[0]?.id ?? ''))
  const [filter, setFilter] = useState('todos')
  const [q, setQ] = useState('')
  const [search, setSearch] = useState('')
  const url = `/auditorias/${a.id}/controles?standard_id=${std}&filter=${filter}${search ? `&q=${encodeURIComponent(search)}` : ''}`
  const { data, reload } = useApi<{ controls: ControlRow[]; total: number; score: Score }>(url)
  const [editing, setEditing] = useState<{ row: ControlRow; result: ControlResult } | null>(null)
  const [selected, setSelected] = useState<number[]>([])
  const [err, setErr] = useState<string | null>(null)
  const [shown, setShown] = useState(50)
  const flow = useTransition(a.id, notify)
  const canEval = d.can.perform && a.status === 'en_ejecucion'
  const score = data?.score ?? d.score

  useEffect(() => {
    const t = setTimeout(() => setSearch(q), 300)
    return () => clearTimeout(t)
  }, [q])

  async function setResult(row: ControlRow, result: ControlResult) {
    if ((result === 'parcial' || result === 'no_cumple') && !row.evidence && !row.file) {
      setEditing({ row, result })
      return
    }
    setErr(null)
    try {
      await api.post(`/auditorias/${a.id}/controles/${row.id}`, { result, evidence: row.evidence ?? '' })
      reload()
    } catch (e) {
      setErr((e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'No se pudo guardar.')
    }
  }

  async function bulk(result: 'cumple' | 'no_aplica') {
    setErr(null)
    try {
      const { data } = await api.post<{ message: string }>(`/auditorias/${a.id}/controles/lote`, { control_ids: selected, result })
      setSelected([])
      reload()
      notify(data.message)
    } catch (e) {
      setErr((e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'No se pudo guardar.')
    }
  }

  const all = data?.controls ?? []
  const rows = all.slice(0, shown)
  const allOn = rows.length > 0 && rows.every((r) => selected.includes(r.id))

  return (
    <div className="au-grid">
      <section className="card card-sec au-main" style={{ minWidth: 0 }}>
        <div className="au-filters">
          <h3>Controles · {score.evaluated} de {score.total_controls} evaluados</h3>
          <select className="in" aria-label="Norma" value={std} onChange={(e) => { setStd(e.target.value); setSelected([]); setShown(50) }} style={{ width: 'auto', maxWidth: 240 }}>
            {a.standards.map((s) => <option key={s.id} value={s.id}>{s.code === 'ASVS5' ? `OWASP ASVS 5.0${s.level ? ` · N${s.level}` : ''}` : s.name}</option>)}
          </select>
          <select className="in" aria-label="Resultado" value={filter} onChange={(e) => { setFilter(e.target.value); setShown(50) }} style={{ width: 'auto' }}>
            <option value="todos">Todos</option>
            <option value="no_cumple">No cumple o parcial</option>
            <option value="pendiente">Pendiente</option>
            <option value="sin_evidencia">Sin evidencia</option>
          </select>
          <input className="in" type="search" placeholder="Buscar control…" aria-label="Buscar control" value={q} onChange={(e) => setQ(e.target.value)} style={{ maxWidth: 200 }} />
        </div>
        {!canEval && <p className="muted" style={{ fontSize: 13.5, marginTop: 0 }}>{a.status === 'planificada' ? 'Inicia la auditoría para evaluar los controles.' : d.can.perform ? 'La auditoría ya no está en ejecución: los resultados no se cambian.' : 'Solo el equipo auditor evalúa los controles; el revisor los revisa.'}</p>}
        <Notice>{err}</Notice>
        {canEval && selected.length > 0 && (
          <div className="au-actions" style={{ marginBottom: 10 }}>
            <span style={{ fontSize: 14, alignSelf: 'center' }}>{selected.length} seleccionados:</span>
            <Button small onClick={() => bulk('cumple')}>Marcar Cumple</Button>
            <Button small onClick={() => bulk('no_aplica')}>Marcar No aplica</Button>
          </div>
        )}
        <div className="t-wrap">
          <table className="t">
            <thead>
              <tr>
                {canEval && <th scope="col"><input type="checkbox" aria-label="Seleccionar todos" checked={allOn} onChange={() => setSelected(allOn ? [] : rows.map((r) => r.id))} /></th>}
                <th scope="col">Control</th>
                <th scope="col">Resultado</th>
                <th scope="col">Evidencia</th>
              </tr>
            </thead>
            <tbody>
              {!data && <tr><td colSpan={4} className="muted">Cargando…</td></tr>}
              {data && rows.length === 0 && <tr><td colSpan={4} className="muted">Ningún control con estos filtros.</td></tr>}
              {rows.map((r) => (
                <tr key={r.id}>
                  {canEval && <td><input type="checkbox" aria-label={`Seleccionar ${r.code}`} checked={selected.includes(r.id)} onChange={() => setSelected(selected.includes(r.id) ? selected.filter((x) => x !== r.id) : [...selected, r.id])} /></td>}
                  <td><div className="au-ctl"><b>{r.code}{r.level ? <span className="muted" style={{ fontWeight: 400 }}> · N{r.level}</span> : null}</b><div>{r.title}</div>{r.chapter && <small className="muted">{r.chapter}</small>}</div></td>
                  <td style={{ whiteSpace: 'nowrap' }}>
                    {canEval ? (
                      <select className="in" aria-label={`Resultado de ${r.code}`} value={r.result} onChange={(e) => setResult(r, e.target.value as ControlResult)} style={{ width: 'auto', padding: '6px 8px', fontSize: 13 }}>
                        {(Object.keys(RESULT) as ControlResult[]).map((k) => <option key={k} value={k}>{RESULT[k][0]}</option>)}
                      </select>
                    ) : <Chip tone={RESULT[r.result][1]}>{RESULT[r.result][0]}</Chip>}
                  </td>
                  <td className="au-ev">
                    {r.evidence ?? (r.file ? '' : '—')}
                    {r.file && <div><a href={`/api/proyectos/${d.project.key}/archivos/${r.file.id}/descargar`}>{r.file.name}</a></div>}
                    {r.missing_evidence && <div className="miss">Falta evidencia: obligatoria si no cumple o es parcial</div>}
                    {r.suggestion && r.result !== r.suggestion.result && (
                      <div className="au-sug">
                        <b>Sugerido: {RESULT[r.suggestion.result][0]}</b> · <span>{r.suggestion.reason}</span>
                        {canEval && <div><button type="button" className="linklike" style={{ background: 'none', border: 0, padding: 0, color: 'var(--brand-link)', cursor: 'pointer', fontSize: 13 }} onClick={() => setEditing({ row: { ...r, evidence: r.evidence || r.suggestion!.reason }, result: r.suggestion!.result })}>Usar sugerencia</button></div>}
                      </div>
                    )}
                    {canEval && r.result !== 'pendiente' && <div><button type="button" className="linklike" style={{ background: 'none', border: 0, padding: 0, color: 'var(--brand-link)', cursor: 'pointer', fontSize: 13 }} onClick={() => setEditing({ row: r, result: r.result })}>Editar evidencia</button></div>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {data && data.total > rows.length && (
          <div className="au-actions" style={{ marginTop: 10, alignItems: 'center' }}>
            <span className="muted" style={{ fontSize: 13 }}>Se muestran {rows.length} de {data.total}.</span>
            {all.length > rows.length && <Button small onClick={() => setShown(shown + 50)}>Ver 50 más</Button>}
          </div>
        )}
      </section>
      <div className="au-side">
        <ScorePanel d={d} score={score} />
        {a.status === 'en_ejecucion' && d.can.perform && (
          <Card>
            <Notice>{flow.error?.message}</Notice>
            <p className="muted" style={{ fontSize: 13, marginTop: 0 }}>{score.pending} pendientes · {score.missing_evidence} sin evidencia. Para enviar no debe quedar ninguno, y el resumen ejecutivo (pestaña Informe) debe estar escrito.</p>
            <Button variant="primary" disabled={flow.busy} onClick={() => flow.go('enviar')} style={{ width: '100%', justifyContent: 'center' }}>Enviar a revisión</Button>
          </Card>
        )}
      </div>
      {editing && <EvidenceModal auditId={a.id} edit={editing} onClose={() => setEditing(null)} onDone={() => { setEditing(null); reload() }} />}
    </div>
  )
}

function EvidenceModal({ auditId, edit, onClose, onDone }: { auditId: number; edit: { row: ControlRow; result: ControlResult }; onClose: () => void; onDone: () => void }) {
  const [result, setResult] = useState<ControlResult>(edit.result)
  const [text, setText] = useState(edit.row.evidence ?? '')
  const [file, setFile] = useState<File | null>(null)
  const { busy, error, run } = useSubmit()

  function submit() {
    run(async () => {
      const body = new FormData()
      body.append('result', result)
      body.append('evidence', text)
      if (file) body.append('file', file)
      await api.post(`/auditorias/${auditId}/controles/${edit.row.id}`, body)
      onDone()
    })
  }

  return (
    <Modal title={`Evidencia · ${edit.row.code}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy} onClick={submit}>Guardar</Button></>}>
      <div className="au-form">
        <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{edit.row.title}</p>
        <Notice>{error?.message}</Notice>
        <SelectField label="Resultado" value={result} onChange={(e) => setResult(e.target.value as ControlResult)}>
          {(['cumple', 'parcial', 'no_cumple', 'no_aplica'] as ControlResult[]).map((k) => <option key={k} value={k}>{RESULT[k][0]}</option>)}
        </SelectField>
        <Field label={result === 'parcial' || result === 'no_cumple' ? 'Evidencia (obligatoria: texto o archivo)' : 'Evidencia'}>
          <textarea className="in" value={text} onChange={(e) => setText(e.target.value)} placeholder="Qué se probó y qué se encontró. Ej.: Pentest: IDOR en /pagos/{id}" />
        </Field>
        <Field label="Archivo (PDF, imagen o texto, hasta 10 MB)">
          <input className="in" type="file" accept=".pdf,image/*,.txt,.log" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        </Field>
        {edit.row.file && !file && <span className="muted" style={{ fontSize: 13 }}>Se mantiene el archivo {edit.row.file.name}.</span>}
      </div>
    </Modal>
  )
}

type AuditFindingRow = { id: number; title: string; engine: string; category: string; asset: string | null; priority: string; status: string; due_on: string | null; included: boolean; pentest: boolean; retest: Retest | null; evidence_file_id: number | null; cwe: string | null }
type LibraryItem = { code: string; title: string; severity: string; cwe: string | null; description: string | null }

const origin = (f: AuditFindingRow) => (f.pentest ? 'Pentest' : f.engine === 'opengrep' ? 'Opengrep' : f.engine.charAt(0).toUpperCase() + f.engine.slice(1))

function PentestTab({ d, notify }: { d: Detail; notify: (m: string) => void }) {
  const a = d.audit
  const { data, reload } = useApi<{ findings: AuditFindingRow[] }>(`/auditorias/${a.id}/hallazgos`)
  const { data: library } = useApi<LibraryItem[]>('/auditorias/biblioteca')
  const scopeAssets = d.options.assets.filter((x) => a.asset_ids.includes(x.id))
  const [form, setForm] = useState({ lib: '', asset_id: String(scopeAssets[0]?.id ?? ''), title: '', severity: 'media', cwe: '', location: '', description: '' })
  const [file, setFile] = useState<File | null>(null)
  const { busy, error, run, field } = useSubmit()
  const [err, setErr] = useState<string | null>(null)
  const canAdd = d.can.perform && a.status === 'en_ejecucion'
  const pentest = (data?.findings ?? []).filter((f) => f.pentest)
  const pendingRetest = pentest.filter((f) => f.retest === 'pendiente').length

  function pick(code: string) {
    const item = library?.find((i) => i.code === code)
    setForm({ ...form, lib: code, title: item?.title ?? form.title, severity: item?.severity ?? form.severity, cwe: item?.cwe ?? '', description: item?.description ?? '' })
  }

  function submit(e?: FormEvent) {
    e?.preventDefault()
    run(async () => {
      const body = new FormData()
      ;(['asset_id', 'title', 'severity', 'cwe', 'location', 'description'] as const).forEach((k) => form[k] && body.append(k, form[k]))
      if (file) body.append('file', file)
      const { data } = await api.post<{ message: string }>(`/auditorias/${a.id}/pentest`, body)
      setForm({ ...form, lib: '', title: '', cwe: '', location: '', description: '' })
      setFile(null)
      reload()
      notify(data.message)
    })
  }

  async function retest(f: AuditFindingRow, value: Retest) {
    setErr(null)
    try {
      await api.patch(`/auditorias/${a.id}/hallazgos/${f.id}`, { retest: value })
      reload()
    } catch (e) {
      setErr((e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'No se pudo guardar.')
    }
  }

  return (
    <div className="au-grid">
      <section className="card card-sec au-main" style={{ minWidth: 0 }}>
        <h2 style={{ marginTop: 0 }}>Hallazgos manuales</h2>
        <Notice>{err}</Notice>
        <Table<AuditFindingRow>
          rowKey={(f) => f.id}
          rows={pentest}
          empty={data ? 'Todavía no hay hallazgos de pentest.' : 'Cargando…'}
          columns={[
            { key: 't', title: 'Hallazgo', render: (f) => <div className="au-ctl"><Link to={`/proyectos/${d.project.key}/seguridad/hallazgos/${f.id}`}>{f.title}</Link><small className="muted">{[f.cwe, f.asset].filter(Boolean).join(' · ')}</small></div> },
            { key: 's', title: 'Severidad', render: (f) => <Chip tone={PRIO[f.priority]?.[1] ?? 'gris'}>{PRIO[f.priority]?.[0] ?? f.priority}</Chip> },
            { key: 'e', title: 'Evidencia', render: (f) => (f.evidence_file_id ? <a href={`/api/proyectos/${d.project.key}/archivos/${f.evidence_file_id}/descargar`}>Archivo adjunto</a> : <span className="muted">En la descripción</span>) },
            {
              key: 'r',
              title: 'Re-test',
              render: (f) => d.can.perform && (a.status === 'en_ejecucion' || a.status === 'planificada')
                ? <select className="in" aria-label={`Re-test de ${f.title}`} value={f.retest ?? 'no_iniciado'} onChange={(e) => retest(f, e.target.value as Retest)} style={{ width: 'auto', padding: '6px 8px', fontSize: 13 }}>{(Object.keys(RETEST) as Retest[]).map((k) => <option key={k} value={k}>{RETEST[k][0]}</option>)}</select>
                : f.retest ? <Chip tone={RETEST[f.retest][1]}>{RETEST[f.retest][0]}</Chip> : '—',
            },
          ]}
        />
        <p className="muted" style={{ fontSize: 12.5, marginBottom: 0 }}>{pentest.length} hallazgos manuales cargados · {pendingRetest} con re-test pendiente. «Corregido» cierra el hallazgo; «No corregido» lo devuelve a corrección.</p>
      </section>
      <div className="au-side">
        {canAdd ? (
          <Card title="Agregar hallazgo de pentest">
            <form className="au-form" onSubmit={submit}>
              <Notice>{error?.message}</Notice>
              <SelectField label="Desde la biblioteca" value={form.lib} onChange={(e) => pick(e.target.value)}>
                <option value="">Escribir uno nuevo…</option>
                {library?.map((i) => <option key={i.code} value={i.code}>{i.title}</option>)}
              </SelectField>
              <TextField label="Título" value={form.title} error={field('title')} onChange={(e) => setForm({ ...form, title: e.target.value })} required />
              <SelectField label="Severidad" value={form.severity} onChange={(e) => setForm({ ...form, severity: e.target.value })}>
                {Object.entries(PRIO).map(([k, [l]]) => <option key={k} value={k}>{l}</option>)}
              </SelectField>
              <SelectField label="Activo" value={form.asset_id} error={field('asset_id')} onChange={(e) => setForm({ ...form, asset_id: e.target.value })}>
                {scopeAssets.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
              </SelectField>
              <TextField label="CWE" value={form.cwe} error={field('cwe')} placeholder="CWE-639" onChange={(e) => setForm({ ...form, cwe: e.target.value })} />
              <TextField label="Dónde (dirección o pantalla)" value={form.location} onChange={(e) => setForm({ ...form, location: e.target.value })} />
              <Field label="Descripción"><textarea className="in" value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></Field>
              <Field label="Evidencia (petición y respuesta, captura o PDF)"><input className="in" type="file" accept=".pdf,image/*,.txt,.log" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></Field>
              <Button type="submit" variant="primary" disabled={busy}>Agregar</Button>
            </form>
          </Card>
        ) : (
          <Card><p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{a.status === 'planificada' ? 'Inicia la auditoría para cargar hallazgos de pentest.' : d.can.perform ? 'La auditoría ya no está en ejecución.' : 'Solo el equipo auditor carga pentest.'}</p></Card>
        )}
      </div>
    </div>
  )
}

function FindingsTab({ d, notify }: { d: Detail; notify: (m: string) => void }) {
  const a = d.audit
  const { data, reload } = useApi<{ findings: AuditFindingRow[] }>(`/auditorias/${a.id}/hallazgos`)
  const [err, setErr] = useState<string | null>(null)
  const canEdit = d.can.edit

  async function toggle(f: AuditFindingRow) {
    setErr(null)
    try {
      await api.patch(`/auditorias/${a.id}/hallazgos/${f.id}`, { included: !f.included })
      reload()
      notify(f.included ? 'Hallazgo fuera del informe.' : 'Hallazgo incluido en el informe.')
    } catch (e) {
      setErr((e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'No se pudo guardar.')
    }
  }

  const rows = data?.findings ?? []
  return (
    <Card title="Hallazgos que entran al informe">
      <p className="muted" style={{ marginTop: 0, fontSize: 13.5 }}>Los de los activos del alcance (escaneos y pentest). De fábrica entran los abiertos; puedes sacar o volver a incluir cualquiera mientras la auditoría no esté en revisión. {rows.filter((f) => f.included).length} de {rows.length} incluidos.</p>
      <Notice>{err}</Notice>
      <Table<AuditFindingRow>
        rowKey={(f) => f.id}
        rows={rows}
        empty={data ? 'No hay hallazgos en los activos del alcance.' : 'Cargando…'}
        columns={[
          { key: 'i', title: 'Incluir', render: (f) => <input type="checkbox" aria-label={`Incluir ${f.title}`} checked={f.included} disabled={!canEdit} onChange={() => toggle(f)} /> },
          { key: 't', title: 'Hallazgo', render: (f) => <div className="au-ctl"><Link to={`/proyectos/${d.project.key}/seguridad/hallazgos/${f.id}`}>{f.title}</Link>{f.asset && <small className="muted">{f.asset}</small>}</div> },
          { key: 'o', title: 'Origen', render: origin },
          { key: 'p', title: 'Prioridad', render: (f) => <Chip tone={PRIO[f.priority]?.[1] ?? 'gris'}>{PRIO[f.priority]?.[0] ?? f.priority}</Chip> },
          { key: 's', title: 'Estado', render: (f) => FINDING_STATUS[f.status] ?? f.status },
          { key: 'd', title: 'Plazo', render: (f) => dmy(f.due_on) },
        ]}
      />
    </Card>
  )
}

function CodeModal({ title, children, needReason, needNote, confirmLabel, busy, error, onClose, onConfirm }: {
  title: string; children?: ReactNode; needReason?: boolean; needNote?: boolean; confirmLabel: string; busy: boolean; error?: string; onClose: () => void; onConfirm: (v: { code: string; reason: string; note: string }) => void
}) {
  const [code, setCode] = useState('')
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const needCode = !needNote
  return (
    <Modal title={title} open onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={busy} onClick={() => onConfirm({ code, reason, note })}>{confirmLabel}</Button></>}>
      <div className="au-form">
        {children}
        <Notice>{error}</Notice>
        {needReason && <Field label="Motivo"><textarea className="in" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Se detectó una vulnerabilidad crítica posterior a la emisión." /></Field>}
        {needNote && <Field label="Qué hay que corregir"><textarea className="in" value={note} onChange={(e) => setNote(e.target.value)} /></Field>}
        {needCode && <TextField label="Código de tu app autenticadora" inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value)} hint="Firma electrónica simple: queda tu nombre, la fecha y el segundo factor." />}
      </div>
    </Modal>
  )
}

function ReportTab({ d, notify }: { d: Detail; notify: (m: string) => void }) {
  const a = d.audit
  const [summary, setSummary] = useState(a.summary ?? '')
  const save = useSubmit()
  const [modal, setModal] = useState<null | 'devolver' | 'emitir' | 'corregir' | 'revocar'>(null)
  const flow = useTransition(a.id, (m) => { setModal(null); notify(m) })
  const [comment, setComment] = useState('')
  const [comments, setComments] = useState<Comment[]>(d.comments)
  const current = d.reports.find((r) => r.status !== 'reemplazado') ?? d.reports[0]
  const shownScore = a.status === 'emitida' || a.status === 'revocada' ? { total: current?.score ?? null, verdict: current?.verdict ?? null } : d.score
  const canToggle = d.can.perform || d.can.issue

  async function toggleVisible() {
    try {
      const { data } = await api.put<{ message: string }>(`/auditorias/${a.id}`, { visible_to_client: !a.visible_to_client })
      notify(data.message)
    } catch {
      notify('No se pudo cambiar.')
    }
  }

  async function sendComment(e: FormEvent) {
    e.preventDefault()
    if (!comment.trim()) return
    const { data } = await api.post<{ data: Comment[] }>(`/auditorias/${a.id}/comentarios`, { body: comment })
    setComments(data.data)
    setComment('')
  }

  return (
    <div className="au-grid">
      <div className="au-main">
        <Card title="Informe de auditoría">
          <div className="au-verdict">
            <div>
              <div className="muted" style={{ fontSize: 12, letterSpacing: '.06em' }}>DICTAMEN{a.status !== 'emitida' && a.status !== 'revocada' ? ' (PROVISIONAL)' : ''}</div>
              <div className="big" style={{ color: shownScore.verdict ? `var(--chip-${VERDICT[shownScore.verdict][1]})` : undefined }}>{shownScore.verdict ? VERDICT[shownScore.verdict][0] : 'Sin datos'}</div>
              <div>Puntaje {points(shownScore.total)} / 100 · {shortStandards(a.standards_label)}</div>
              {current && <div className="muted" style={{ fontSize: 13.5 }}>Emitido {dmy(current.issued_at)} · vigente hasta {dmy(current.valid_until)}</div>}
            </div>
            {current && <Chip tone={REPORT_STATE[current.state][1]}>{REPORT_STATE[current.state][0]}</Chip>}
          </div>
          <p className="muted" style={{ fontSize: 13 }}>Contenido: resumen ejecutivo, alcance y limitaciones, cumplimiento por norma, hallazgos con prioridad y plazo, firmas del auditor y del revisor, y un QR a la página de verificación.</p>
          <Field label="Resumen ejecutivo">
            <textarea className="in" rows={5} value={summary} disabled={!d.can.edit} onChange={(e) => setSummary(e.target.value)} placeholder="Qué se revisó, qué se encontró y qué se recomienda, en pocas líneas." />
          </Field>
          {d.can.edit && (
            <div className="au-actions" style={{ marginTop: 10 }}>
              <Button disabled={save.busy} onClick={() => save.run(async () => { const { data } = await api.put<{ message: string }>(`/auditorias/${a.id}`, { summary }); notify(data.message) })}>Guardar resumen</Button>
            </div>
          )}
          <Notice>{save.error?.message}</Notice>
        </Card>

        <Card title="Versiones del informe">
          {d.reports.length === 0 && <p className="muted" style={{ margin: 0 }}>Todavía no hay informe emitido. Lo emite el revisor cuando la auditoría está en revisión.</p>}
          <ul className="au-reports">
            {d.reports.map((r) => (
              <li key={r.id}>
                <div className="row"><b>Versión {r.version} del informe</b><Chip tone={REPORT_STATE[r.state][1]}>{REPORT_STATE[r.state][0]}</Chip><VerdictChip verdict={r.verdict} /><span className="muted">{points(r.score)}</span></div>
                <div className="muted" style={{ fontSize: 13 }}>Emitido por {r.issued_by} (revisor){r.auditor ? ` · auditora ${r.auditor}` : ''} · {dateTime(r.issued_at)} · vigente hasta {dmy(r.valid_until)}</div>
                {r.revoked_at && <div style={{ fontSize: 13, color: 'var(--chip-crit)' }}>Revocado el {dmy(r.revoked_at)}: {r.revoke_reason}</div>}
                <div className="au-hash">SHA-256 {r.sha256}</div>
                <div className="row">
                  <a className="btn s" href={`/api/auditorias/${a.id}/informes/${r.id}/pdf`}>Descargar PDF</a>
                  <a className="btn s" href={r.verify_url} target="_blank" rel="noreferrer">Ver la página de verificación</a>
                </div>
              </li>
            ))}
          </ul>
          {d.reports.length > 0 && <p className="muted" style={{ fontSize: 12.5, marginBottom: 0 }}>Ya no se puede editar un informe emitido. Una corrección crea la versión siguiente; la anterior queda como «Reemplazado».</p>}
        </Card>

        <Card title="Comentarios con el cliente">
          {comments.length === 0 && <p className="muted" style={{ marginTop: 0 }}>Sin comentarios.</p>}
          <ul className="au-comments">
            {comments.map((c) => <li key={c.id}><b>{c.who}</b><small className="muted">{dateTime(c.at)}</small><div style={{ whiteSpace: 'pre-line' }}>{c.body}</div></li>)}
          </ul>
          <form className="au-actions" onSubmit={sendComment}>
            <input className="in" style={{ flex: '1 1 240px' }} aria-label="Escribe un comentario" placeholder="Escribe un comentario" value={comment} onChange={(e) => setComment(e.target.value)} />
            <Button type="submit">Enviar</Button>
          </form>
          {!a.visible_to_client && <p className="muted" style={{ fontSize: 12.5, marginBottom: 0 }}>El cliente no ve esta auditoría mientras no la marques como visible.</p>}
        </Card>
      </div>

      <div className="au-side">
        <Card title="Acciones">
          <Notice>{flow.error && !modal ? flow.error.message : null}</Notice>
          <label style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 14, marginBottom: 12 }}>
            <input type="checkbox" checked={a.visible_to_client} disabled={!canToggle} onChange={toggleVisible} /> Visible para el cliente en su portal
          </label>
          <div className="au-actions" style={{ flexDirection: 'column' }}>
            {a.status === 'en_ejecucion' && d.can.perform && <Button variant="primary" disabled={flow.busy} onClick={() => flow.go('enviar')}>Enviar a revisión</Button>}
            {a.status === 'en_revision' && d.can.issue && <Button variant="primary" onClick={() => setModal('emitir')}>Emitir informe</Button>}
            {a.status === 'en_revision' && d.can.issue && <Button onClick={() => setModal('devolver')}>Devolver al auditor</Button>}
            {a.status === 'emitida' && d.can.issue && <Button onClick={() => setModal('corregir')}>Reabrir para corrección</Button>}
            {a.status === 'emitida' && d.can.issue && <Button onClick={() => setModal('revocar')} style={{ color: 'var(--chip-crit)' }}>Revocar…</Button>}
            {a.status === 'en_revision' && !d.can.issue && <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Esperando al revisor ({a.reviewer}).</p>}
          </div>
          <p className="muted" style={{ fontSize: 12.5, marginBottom: 0 }}>Solo el revisor emite y revoca, y no puede ser el auditor de la misma auditoría.</p>
        </Card>
      </div>

      {modal === 'emitir' && (
        <CodeModal title="Emitir el informe" confirmLabel="Emitir" busy={flow.busy} error={flow.error?.message} onClose={() => setModal(null)} onConfirm={(v) => flow.go('emitir', { code: v.code })}>
          <p style={{ margin: 0, fontSize: 14 }}>Dictamen: <b>{d.score.verdict ? VERDICT[d.score.verdict][0] : '—'}</b> con {points(d.score.total)} puntos. El PDF queda guardado con su huella y ya no se cambia.</p>
        </CodeModal>
      )}
      {modal === 'devolver' && <CodeModal title="Devolver al auditor" needNote confirmLabel="Devolver" busy={flow.busy} error={flow.error?.message} onClose={() => setModal(null)} onConfirm={(v) => flow.go('devolver', { note: v.note })} />}
      {modal === 'corregir' && (
        <CodeModal title="Reabrir para corrección" needNote confirmLabel="Reabrir" busy={flow.busy} error={flow.error?.message} onClose={() => setModal(null)} onConfirm={(v) => flow.go('corregir', { note: v.note })}>
          <p style={{ margin: 0, fontSize: 14 }}>El informe actual sigue vigente hasta que emitas la versión nueva.</p>
        </CodeModal>
      )}
      {modal === 'revocar' && (
        <CodeModal title="Revocar el informe" needReason confirmLabel="Revocar" busy={flow.busy} error={flow.error?.message} onClose={() => setModal(null)} onConfirm={(v) => flow.go('revocar', { reason: v.reason, code: v.code })}>
          <p style={{ margin: 0, fontSize: 14 }}>El informe no se borra: la página del QR mostrará «Revocado» con la fecha.</p>
        </CodeModal>
      )}
    </div>
  )
}
