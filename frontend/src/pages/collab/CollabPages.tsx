import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Markdown } from '../../components/Markdown'
import { Button, Card, Chip, EmptyState, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { dateTime, useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { notifyIssuesChanged } from '../projects/projectHooks'
import { ProjectShell } from '../projects/ProjectRoute'
import './collab.css'
import { ExportButtons } from '../reports/ReportsPages'

// ---------- Apoyo ----------

const size = (b: number) => (b >= 1024 * 1024 * 1024 ? `${(b / 1024 ** 3).toFixed(1).replace('.', ',')} GB` : b >= 1024 * 1024 ? `${(b / 1024 ** 2).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(b / 1024))} KB`)
const msg = (e: unknown) => readError(e).message

type FileRow = { id: number; name: string; category: string; kind: string; bytes: number; scan_status: 'pendiente' | 'limpio' | 'infectado' | 'error'; scan_detail: string | null; issue: { number: number; key: string; title: string } | null; finding_id: number | null; source: string; uploader: string | null; at: string; previewable: boolean; mine: boolean }
type FilesData = { files: FileRow[]; categories: { key: string; name: string }[]; used_bytes: number; quota_bytes: number; max_bytes: number; can_upload: boolean; sees_security: boolean }

const SCAN: Record<FileRow['scan_status'], [string, ChipTone]> = { limpio: ['Revisado', 'ok'], pendiente: ['En revisión', 'media'], infectado: ['Bloqueado por el antivirus', 'crit'], error: ['Error al revisar', 'crit'] }

function FileLinks({ project, f }: { project: string; f: FileRow }) {
  const base = `/api/proyectos/${project}/archivos/${f.id}/descargar`
  if (f.scan_status !== 'limpio') {
    return <span className="collab-actions"><Button small disabled title="Disponible cuando el antivirus lo revise">Ver</Button><Button small disabled title="Disponible cuando el antivirus lo revise">Descargar</Button></span>
  }
  return (
    <span className="collab-actions">
      {f.previewable ? <a className="btn s" href={`${base}?ver=1`} target="_blank" rel="noopener noreferrer">Ver</a> : <Button small disabled title="Vista previa solo para PDF e imágenes">Ver</Button>}
      <a className="btn s" href={base} download>Descargar</a>
    </span>
  )
}

function UploadModal({ open, onClose, categories, seesSecurity, maxBytes, issue, onDone }: { open: boolean; onClose: () => void; categories: { key: string; name: string }[]; seesSecurity: boolean; maxBytes: number; issue?: number; onDone: (message: string) => void }) {
  const { project } = useProject()
  const [file, setFile] = useState<File | null>(null)
  const [category, setCategory] = useState(issue ? 'otros' : 'diseno')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const close = () => { setFile(null); setError(null); onClose() }

  const send = async () => {
    if (!file) return
    if (file.size > maxBytes) return setError(`El archivo pasa de ${Math.round(maxBytes / 1024 / 1024)} MB.`)
    const body = new FormData()
    body.append('file', file)
    body.append('category', category)
    if (issue) body.append('issue', String(issue))
    setBusy(true)
    setError(null)
    try {
      const { data } = await api.post<{ message: string }>(`/proyectos/${project.key}/archivos`, body)
      onDone(data.message)
      close()
    } catch (e) {
      setError(msg(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal title={issue ? 'Adjuntar archivo' : 'Subir archivo'} open={open} onClose={close} footer={<><Button onClick={close}>Cancelar</Button><Button variant="primary" disabled={!file || busy} onClick={() => void send()}>{busy ? 'Subiendo…' : 'Subir'}</Button></>}>
      <label className="fl">Archivo<input className="in" type="file" aria-label="Archivo" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></label>
      <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>PDF, imágenes, Word, Excel, PowerPoint, texto, CSV o ZIP, hasta {Math.round(maxBytes / 1024 / 1024)} MB. Se revisa el contenido real y pasa por el antivirus antes de poder descargarse.</p>
      <SelectField label="Categoría" value={category} onChange={(e) => setCategory(e.target.value)}>
        {categories.filter((c) => c.key !== 'auditoria' || seesSecurity).map((c) => <option key={c.key} value={c.key}>{c.name}</option>)}
      </SelectField>
      <Notice>{error}</Notice>
    </Modal>
  )
}

// ---------- Archivos ----------

/** Proyecto · Archivos (S7a-1): categorías, antivirus, ver y descargar. */
export function FilesPage() {
  const { project, can } = useProject()
  const [category, setCategory] = useState('')
  const [q, setQ] = useState('')
  const [query, setQuery] = useState('')
  const params = new URLSearchParams({ ...(category ? { category } : {}), ...(query ? { q: query } : {}) }).toString()
  const { data, error, reload } = useApi<FilesData>(`/proyectos/${project.key}/archivos${params ? `?${params}` : ''}`)
  const [open, setOpen] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  useEffect(() => { const t = setTimeout(() => setQuery(q.trim()), 300); return () => clearTimeout(t) }, [q])
  const manage = can('manage')
  const catName = (k: string) => data?.categories.find((c) => c.key === k)?.name ?? k

  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try { setToast((await fn()).data.message); await reload() } catch (e) { setToast(msg(e)) }
  }

  return (
    <ProjectShell title="Archivos" actions={data?.can_upload ? <Button variant="accent" onClick={() => setOpen(true)}>+ Subir archivo</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Archivos del proyecto y adjuntos de incidencias, con categorías, vista previa y descarga.</p>
      {error && <Notice>{error}</Notice>}
      <Card title="Archivos">
        <div className="collab-filters">
          <TextField label="Buscar" placeholder="Buscar archivo…" value={q} onChange={(e) => setQ(e.target.value)} />
          <SelectField label="Categoría" value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">Todas</option>
            {data?.categories.filter((c) => c.key !== 'auditoria' || data.sees_security).map((c) => <option key={c.key} value={c.key}>{c.name}</option>)}
          </SelectField>
          {data && <div className="collab-quota" title="Espacio usado por toda la organización"><span>{size(data.used_bytes)} de {size(data.quota_bytes)}</span><div className="pb"><i style={{ width: `${Math.min(100, (100 * data.used_bytes) / data.quota_bytes)}%` }} /></div></div>}
        </div>
        {!data ? <p className="muted">Cargando…</p> : (
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Archivo</th><th>Categoría</th><th>Vinculado a</th><th>Tamaño</th><th>Antivirus</th><th></th></tr></thead>
              <tbody>
                {data.files.map((f) => (
                  <tr key={f.id}>
                    <td><b>{f.name}</b><div className="muted" style={{ fontSize: 12 }}>{f.uploader ?? 'Formulario'} · {dateTime(f.at)}</div></td>
                    <td>
                      {(f.mine || manage) && project.status !== 'archivado' ? (
                        <select className="in collab-mini" aria-label={`Categoría de ${f.name}`} value={f.category} onChange={(e) => void act(() => api.patch(`/proyectos/${project.key}/archivos/${f.id}`, { category: e.target.value }))}>
                          {data.categories.filter((c) => c.key !== 'auditoria' || data.sees_security).map((c) => <option key={c.key} value={c.key}>{c.name}</option>)}
                        </select>
                      ) : catName(f.category)}
                    </td>
                    <td>{f.issue ? <Link to={`/proyectos/${project.key}/incidencias/${f.issue.number}`}>{f.issue.key}</Link> : f.finding_id ? <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${f.finding_id}`}>Hallazgo #{f.finding_id}</Link> : '—'}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>{size(f.bytes)}</td>
                    <td><Chip tone={SCAN[f.scan_status][1]}>{SCAN[f.scan_status][0]}</Chip>{f.scan_status === 'infectado' && f.scan_detail && <div className="muted" style={{ fontSize: 12 }}>{f.scan_detail}</div>}</td>
                    <td>
                      <span className="collab-actions">
                        <FileLinks project={project.key} f={f} />
                        {(f.mine || manage) && project.status !== 'archivado' && <Button small onClick={() => window.confirm(`¿Enviar ${f.name} a la papelera?`) && void act(() => api.delete(`/proyectos/${project.key}/archivos/${f.id}`))}>Borrar</Button>}
                      </span>
                    </td>
                  </tr>
                ))}
                {data.files.length === 0 && <tr><td colSpan={6} className="muted">No hay archivos {category || query ? 'con ese filtro' : 'todavía'}.</td></tr>}
              </tbody>
            </table>
          </div>
        )}
      </Card>
      {data && <UploadModal open={open} onClose={() => setOpen(false)} categories={data.categories} seesSecurity={data.sees_security} maxBytes={data.max_bytes} onDone={(m) => { setToast(m); void reload() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

/** Archivos adjuntos de una incidencia (en su ficha). */
export function IssueFiles({ number }: { number: number }) {
  const { project } = useProject()
  const { data, reload } = useApi<FilesData>(`/proyectos/${project.key}/archivos?issue=${number}`)
  const [open, setOpen] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  return (
    <Card title="Archivos">
      {!data ? <p className="muted">Cargando…</p> : (
        <>
          {data.files.length === 0 && <p className="muted" style={{ margin: 0, fontSize: 13 }}>Sin archivos adjuntos.</p>}
          {data.files.map((f) => (
            <div key={f.id} className="collab-att">
              <span className="collab-att-name"><b>{f.name}</b> <span className="muted">{size(f.bytes)}</span> {f.scan_status !== 'limpio' && <Chip tone={SCAN[f.scan_status][1]}>{SCAN[f.scan_status][0]}</Chip>}</span>
              <FileLinks project={project.key} f={f} />
            </div>
          ))}
          {data.can_upload && <div><Button small onClick={() => setOpen(true)}>Adjuntar archivo</Button></div>}
          <UploadModal open={open} onClose={() => setOpen(false)} categories={data.categories} seesSecurity={data.sees_security} maxBytes={data.max_bytes} issue={number} onDone={(m) => { setToast(m); void reload() }} />
        </>
      )}
      <Toast message={toast} onDone={() => setToast(null)} />
    </Card>
  )
}

// ---------- Documentación ----------

type DocList = { pages: { id: number; title: string; template: string | null; version: number; updated_at: string | null; editor: string | null; f7: boolean }[]; templates: { key: string; title: string }[]; can_edit: boolean }
type DocPage = { id: number; title: string; body: string; version: number; updated_at: string | null; editor: string | null; versions: { version: number; title: string; by: string | null; at: string | null }[]; f7: boolean; can: { edit: boolean; delete: boolean; f7: boolean } }

/** Texto con formato sencillo; los diagramas Mermaid se muestran como su texto (no se dibujan todavía). */
function DocBody({ text }: { text: string }) {
  const parts = useMemo(() => text.split(/```mermaid\n([\s\S]*?)```/g), [text])
  return (
    <div className="collab-doc">
      {parts.map((part, i) => i % 2 === 1 ? (
        <figure key={i} className="collab-mermaid">
          <figcaption>Diagrama (Mermaid) · se muestra como texto</figcaption>
          <pre className="code-block">{part.trim()}</pre>
        </figure>
      ) : part.trim() ? <Markdown key={i} text={part} /> : null)}
    </div>
  )
}

/** Proyecto · Documentación (S7a-2): páginas con historial y plantillas. */
export function DocsPage() {
  const { project } = useProject()
  const { id } = useParams()
  if (id) return <DocPageView id={Number(id)} />
  return <DocsList project={project.key} />
}

function DocsList({ project }: { project: string }) {
  const { data, error } = useApi<DocList>(`/proyectos/${project}/documentacion`)
  const [open, setOpen] = useState(false)
  const [v, setV] = useState({ template: '', title: '' })
  const [err, setErr] = useState<string | null>(null)
  const navigate = useNavigate()

  const create = async () => {
    setErr(null)
    try {
      const { data: r } = await api.post<{ data: { id: number } }>(`/proyectos/${project}/documentacion`, v.template ? { template: v.template, title: v.title || null } : { title: v.title, body: '' })
      navigate(`/proyectos/${project}/documentacion/${r.data.id}?editar=1`)
    } catch (e) { setErr(msg(e)) }
  }

  return (
    <ProjectShell title="Documentación" actions={data?.can_edit ? <Button variant="accent" onClick={() => { setV({ template: '', title: '' }); setErr(null); setOpen(true) }}>+ Nueva página</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Páginas del proyecto, diagramas y manuales, con historial de versiones.</p>
      {error && <Notice>{error}</Notice>}
      {!data ? <p className="muted">Cargando…</p> : data.pages.length === 0 ? (
        <Card><EmptyState title="Todavía no hay páginas"><p className="muted">Empieza con una plantilla: Arquitectura, Manual de despliegue o Plan de pruebas.</p></EmptyState></Card>
      ) : (
        <div className="collab-docs">
          {data.pages.map((p) => (
            <div key={p.id} className="card collab-doccard">
              <b>{p.title}</b>
              <span className="muted">Actualizada {dateTime(p.updated_at)}{p.editor ? ` por ${p.editor}` : ''} · versión {p.version}</span>
              {p.f7 && <span><Chip tone="ok">Evidencia de F7</Chip></span>}
              <Link className="btn s" to={`/proyectos/${project}/documentacion/${p.id}`}>Abrir</Link>
            </div>
          ))}
        </div>
      )}
      <Modal title="Nueva página" open={open} onClose={() => setOpen(false)} footer={<><Button onClick={() => setOpen(false)}>Cancelar</Button><Button variant="primary" disabled={!v.template && v.title.trim().length < 2} onClick={() => void create()}>Crear</Button></>}>
        <SelectField label="Empezar desde" value={v.template} onChange={(e) => setV({ ...v, template: e.target.value })}>
          <option value="">Página en blanco</option>
          {data?.templates.map((t) => <option key={t.key} value={t.key}>Plantilla: {t.title}</option>)}
        </SelectField>
        <TextField label="Título" value={v.title} placeholder={v.template ? 'Opcional: se usa el de la plantilla' : ''} onChange={(e) => setV({ ...v, title: e.target.value })} />
        <Notice>{err}</Notice>
      </Modal>
    </ProjectShell>
  )
}

function DocPageView({ id }: { id: number }) {
  const { project } = useProject()
  const navigate = useNavigate()
  const { data, error, reload } = useApi<DocPage>(`/proyectos/${project.key}/documentacion/${id}`)
  const [editing, setEditing] = useState(() => new URLSearchParams(window.location.search).has('editar'))
  const [draft, setDraft] = useState({ title: '', body: '' })
  const [base, setBase] = useState(0)
  const [preview, setPreview] = useState(false)
  const [old, setOld] = useState<{ version: number; title: string; body: string } | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)
  const loaded = useRef(false)

  useEffect(() => {
    if (data && (!loaded.current || !editing)) {
      setDraft({ title: data.title, body: data.body })
      setBase(data.version)
      loaded.current = true
    }
  }, [data, editing])

  if (error) return <ProjectShell title="Documentación"><Notice>{error}</Notice></ProjectShell>
  if (!data) return <ProjectShell title="Documentación"><p className="muted">Cargando…</p></ProjectShell>

  const save = async () => {
    setErr(null)
    try {
      const { data: r } = await api.put<{ message: string }>(`/proyectos/${project.key}/documentacion/${id}`, { ...draft, base_version: base })
      setToast(r.message)
      setEditing(false)
      await reload()
    } catch (e) { setErr(msg(e)) } // si otra persona guardó (409), el texto se queda en el editor
  }
  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try { setToast((await fn()).data.message); setOld(null); await reload() } catch (e) { setToast(msg(e)) }
  }

  return (
    <ProjectShell title={data.title} actions={<></>}>
      <div className="collab-back"><Link to={`/proyectos/${project.key}/documentacion`}>← Volver a la documentación</Link></div>
      <div className="collab-docgrid">
        <Card title={editing ? 'Editar página' : undefined}>
          {editing ? (
            <>
              <TextField label="Título" value={draft.title} onChange={(e) => setDraft({ ...draft, title: e.target.value })} />
              <div className="collab-tabs"><Button small variant={preview ? 'default' : 'primary'} onClick={() => setPreview(false)}>Escribir</Button><Button small variant={preview ? 'primary' : 'default'} onClick={() => setPreview(true)}>Vista previa</Button></div>
              {preview ? <DocBody text={draft.body} /> : <textarea className="in collab-editor" aria-label="Contenido de la página" rows={18} value={draft.body} onChange={(e) => setDraft({ ...draft, body: e.target.value })} />}
              <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Formato sencillo: **negrita**, listas con «-», tablas, títulos con «##». Los diagramas van en un bloque ```mermaid. No se admite HTML.</p>
              <Notice>{err}</Notice>
              <div className="collab-actions"><Button variant="primary" onClick={() => void save()}>Guardar</Button><Button onClick={() => { setEditing(false); setDraft({ title: data.title, body: data.body }); setErr(null) }}>Cancelar</Button></div>
            </>
          ) : old ? (
            <>
              <Notice tone="info">Estás viendo la versión {old.version}. <button className="link" onClick={() => setOld(null)}>Volver a la actual</button></Notice>
              <h2 className="collab-h">{old.title}</h2>
              <DocBody text={old.body} />
              {data.can.edit && <div><Button onClick={() => window.confirm(`¿Recuperar la versión ${old.version}? Queda guardada como una versión nueva.`) && void act(() => api.post(`/proyectos/${project.key}/documentacion/${id}/versiones/${old.version}/recuperar`))}>Recuperar esta versión</Button></div>}
            </>
          ) : (
            <DocBody text={data.body} />
          )}
        </Card>
        <div className="collab-side">
          <Card title="Página">
            <p className="muted" style={{ margin: 0, fontSize: 13 }}>Versión {data.version} · {dateTime(data.updated_at)}{data.editor ? ` · ${data.editor}` : ''}</p>
            {data.f7 && <Chip tone="ok">Evidencia de F7</Chip>}
            <div className="collab-actions">
              {data.can.edit && !editing && <Button small variant="primary" onClick={() => { setOld(null); setEditing(true) }}>Editar</Button>}
              {data.can.f7 && !data.f7 && <Button small onClick={() => void act(() => api.post(`/proyectos/${project.key}/documentacion/${id}/evidencia-f7`))}>Usar como evidencia de F7</Button>}
              {data.can.delete && <Button small onClick={async () => { if (!window.confirm(`¿Enviar «${data.title}» a la papelera?`)) return; try { await api.delete(`/proyectos/${project.key}/documentacion/${id}`); navigate(`/proyectos/${project.key}/documentacion`) } catch (e) { setToast(msg(e)) } }}>Borrar</Button>}
            </div>
          </Card>
          <Card title="Historial">
            {data.versions.map((v) => (
              <button key={v.version} className={`collab-ver${old?.version === v.version ? ' on' : ''}`} onClick={async () => { try { const { data: r } = await api.get<{ data: { version: number; title: string; body: string } }>(`/proyectos/${project.key}/documentacion/${id}/versiones/${v.version}`); setEditing(false); setOld(r.data) } catch (e) { setToast(msg(e)) } }}>
                <b>Versión {v.version}</b>{v.version === data.version && ' (actual)'}<span className="muted">{v.by ?? '—'} · {dateTime(v.at)}</span>
              </button>
            ))}
          </Card>
        </div>
      </div>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

// ---------- Formularios ----------

type FormField = { key?: string; label: string; type: string; required: boolean; options: string[] | null }
type FormRow = { id: number; name: string; intro: string | null; access: 'publico' | 'interno'; type_id: number; active: boolean; fields: FormField[]; submissions: number; url: string }
type FormsData = { forms: FormRow[]; types: { id: number; key: string; name: string }[]; field_types: { key: string; name: string }[]; can_edit: boolean }
type Draft = { id: number | null; name: string; intro: string; access: 'publico' | 'interno'; type_id: number; active: boolean; fields: (FormField & { optionsText: string })[] }

/** Proyecto · Formularios (S7a-3): constructor, enlace y envíos. */
export function FormsPage() {
  const { project, can } = useProject()
  const { data, error, reload } = useApi<FormsData>(`/proyectos/${project.key}/formularios`)
  const [draft, setDraft] = useState<Draft | null>(null)
  const [subs, setSubs] = useState<{ form: FormRow; rows: { id: number; at: string; issue: string | null; public: boolean }[] } | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [err, setErr] = useState<string | null>(null)

  if (!can('manage')) return <ProjectShell title="Formularios"><Card><EmptyState title="Los formularios los administra quien administra el proyecto" /></Card></ProjectShell>

  const typeName = (id: number) => data?.types.find((t) => t.id === id)?.name ?? '—'
  const edit = (f?: FormRow) => {
    setErr(null)
    setDraft(f ? { id: f.id, name: f.name, intro: f.intro ?? '', access: f.access, type_id: f.type_id, active: f.active, fields: f.fields.map((x) => ({ ...x, optionsText: (x.options ?? []).join('\n') })) }
      : { id: null, name: '', intro: '', access: 'publico', type_id: data?.types.find((t) => t.key === 'bug')?.id ?? data?.types[0]?.id ?? 0, active: true, fields: [{ label: 'Qué pasó', type: 'texto_largo', required: true, options: null, optionsText: '' }] })
  }
  const save = async () => {
    if (!draft) return
    setErr(null)
    const body = { name: draft.name, intro: draft.intro || null, access: draft.access, type_id: draft.type_id, active: draft.active, fields: draft.fields.map((f) => ({ label: f.label, type: f.type, required: f.required, options: f.type === 'lista' ? f.optionsText.split('\n').map((o) => o.trim()).filter(Boolean) : null })) }
    try {
      const { data: r } = draft.id ? await api.put<{ message: string }>(`/proyectos/${project.key}/formularios/${draft.id}`, body) : await api.post<{ message: string }>(`/proyectos/${project.key}/formularios`, body)
      setToast(r.message)
      setDraft(null)
      await reload()
    } catch (e) { setErr(msg(e)) }
  }
  const act = async (fn: () => Promise<{ data: { message: string } }>) => {
    try { setToast((await fn()).data.message); await reload() } catch (e) { setToast(msg(e)) }
  }
  const copy = async (url: string) => { try { await navigator.clipboard.writeText(url); setToast('Enlace copiado.') } catch { setToast(url) } }
  const setField = (i: number, patch: Partial<Draft['fields'][number]>) => draft && setDraft({ ...draft, fields: draft.fields.map((f, n) => (n === i ? { ...f, ...patch } : f)) })
  const move = (i: number, d: -1 | 1) => { if (!draft) return; const fs = [...draft.fields]; const j = i + d; if (j < 0 || j >= fs.length) return; [fs[i], fs[j]] = [fs[j], fs[i]]; setDraft({ ...draft, fields: fs }) }

  return (
    <ProjectShell title="Formularios" actions={data?.can_edit ? <Button variant="accent" onClick={() => edit()}>+ Nuevo formulario</Button> : <></>}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Formularios con enlace público o interno: cada envío crea una incidencia.</p>
      {error && <Notice>{error}</Notice>}
      <Card title="Formularios">
        {!data ? <p className="muted">Cargando…</p> : (
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Formulario</th><th>Acceso</th><th>Crea</th><th>Envíos</th><th></th></tr></thead>
              <tbody>
                {data.forms.map((f) => (
                  <tr key={f.id}>
                    <td><b>{f.name}</b>{!f.active && <> <Chip>Desactivado</Chip></>}</td>
                    <td><Chip tone={f.access === 'publico' ? 'baja' : 'lila'}>{f.access === 'publico' ? 'Público' : 'Interno'}</Chip></td>
                    <td>{typeName(f.type_id)}</td>
                    <td><button className="link" onClick={async () => { try { const { data: r } = await api.get<{ data: { id: number; at: string; issue: string | null; public: boolean }[] }>(`/proyectos/${project.key}/formularios/${f.id}/envios`); setSubs({ form: f, rows: r.data }) } catch (e) { setToast(msg(e)) } }}>{f.submissions}</button></td>
                    <td>
                      <span className="collab-actions">
                        <a className="btn s" href={f.url} target="_blank" rel="noopener noreferrer">Ver enlace</a>
                        <Button small onClick={() => void copy(f.url)}>Copiar enlace</Button>
                        {data.can_edit && <Button small onClick={() => edit(f)}>Editar</Button>}
                        {data.can_edit && <Button small onClick={() => void act(() => api.put(`/proyectos/${project.key}/formularios/${f.id}`, { active: !f.active }))}>{f.active ? 'Desactivar' : 'Activar'}</Button>}
                        {data.can_edit && <Button small onClick={() => window.confirm('¿Cambiar el enlace? El anterior deja de funcionar.') && void act(() => api.post(`/proyectos/${project.key}/formularios/${f.id}/enlace`))}>Cambiar enlace</Button>}
                        {data.can_edit && <Button small onClick={() => window.confirm(`¿Quitar el formulario «${f.name}»? Las incidencias que creó se conservan.`) && void act(() => api.delete(`/proyectos/${project.key}/formularios/${f.id}`))}>Quitar</Button>}
                      </span>
                    </td>
                  </tr>
                ))}
                {data.forms.length === 0 && <tr><td colSpan={5} className="muted">Todavía no hay formularios.</td></tr>}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {draft && data && (
        <Card title={`Constructor · ${draft.name || 'Formulario nuevo'}`}>
          <div className="grid-form">
            <TextField label="Nombre" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
            <SelectField label="Acceso" value={draft.access} onChange={(e) => setDraft({ ...draft, access: e.target.value as Draft['access'] })}>
              <option value="publico">Público: sin iniciar sesión</option>
              <option value="interno">Interno: personas de la organización</option>
            </SelectField>
            <SelectField label="Cada envío crea" value={draft.type_id} onChange={(e) => setDraft({ ...draft, type_id: Number(e.target.value) })}>
              {data.types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </SelectField>
          </div>
          <label className="fl">Texto de bienvenida<textarea className="in" rows={2} value={draft.intro} onChange={(e) => setDraft({ ...draft, intro: e.target.value })} /></label>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Campo</th><th>Tipo</th><th>Obligatorio</th><th></th></tr></thead>
              <tbody>
                {draft.fields.map((f, i) => (
                  <tr key={i}>
                    <td>
                      <input className="in collab-mini" aria-label={`Etiqueta del campo ${i + 1}`} value={f.label} onChange={(e) => setField(i, { label: e.target.value })} />
                      {f.type === 'lista' && <textarea className="in collab-mini" aria-label={`Opciones del campo ${i + 1}`} rows={3} placeholder="Una opción por línea" value={f.optionsText} onChange={(e) => setField(i, { optionsText: e.target.value })} />}
                    </td>
                    <td><select className="in collab-mini" aria-label={`Tipo del campo ${i + 1}`} value={f.type} onChange={(e) => setField(i, { type: e.target.value })}>{data.field_types.map((t) => <option key={t.key} value={t.key}>{t.name}</option>)}</select></td>
                    <td><input type="checkbox" aria-label={`Obligatorio ${i + 1}`} checked={f.required} onChange={(e) => setField(i, { required: e.target.checked })} /> {f.required ? 'Sí' : 'No'}</td>
                    <td><span className="collab-actions"><Button small aria-label="Subir" onClick={() => move(i, -1)}>↑</Button><Button small aria-label="Bajar" onClick={() => move(i, 1)}>↓</Button><Button small onClick={() => setDraft({ ...draft, fields: draft.fields.filter((_, n) => n !== i) })}>Quitar</Button></span></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div><Button small disabled={draft.fields.length >= 15} onClick={() => setDraft({ ...draft, fields: [...draft.fields, { label: '', type: 'texto', required: false, options: null, optionsText: '' }] })}>Agregar campo</Button></div>
          <Notice>{err}</Notice>
          <div className="collab-actions"><Button variant="primary" onClick={() => void save()}>Guardar</Button><Button onClick={() => setDraft(null)}>Cancelar</Button></div>
        </Card>
      )}

      <Modal title={subs ? `Envíos · ${subs.form.name}` : 'Envíos'} open={!!subs} onClose={() => setSubs(null)}>
        {subs?.rows.length === 0 && <p className="muted">Todavía no hay envíos.</p>}
        {subs?.rows.map((s) => <div key={s.id} className="collab-att"><span>{dateTime(s.at)} · {s.public ? 'Público' : 'Interno'}</span>{s.issue ? <Link to={`/proyectos/${project.key}/incidencias/${s.issue.split('-').pop()}`}>{s.issue}</Link> : <span className="muted">—</span>}</div>)}
      </Modal>
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

// ---------- Importar ----------

type Preview = { token: string | null; rows: { line: number; action: 'crear' | 'actualizar'; key: string | null; title: string | null; errors: string[]; warnings: string[] }[]; creates: number; updates: number; errors: number; columns: string[] }

/** Proyecto · Importar (S7a-4): plantilla, vista previa con errores por fila y todo o nada. */
export function ImportPage() {
  const { project, can } = useProject()
  const [file, setFile] = useState<File | null>(null)
  const [preview, setPreview] = useState<Preview | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  if (!can('edit_all')) return <ProjectShell title="Importar"><Card><EmptyState title="Importar incidencias requiere el permiso «Editar todas»" /></Card></ProjectShell>

  const upload = async () => {
    if (!file) return
    const body = new FormData()
    body.append('file', file)
    setBusy(true); setErr(null); setDone(null); setPreview(null)
    try { setPreview((await api.post<{ data: Preview }>(`/proyectos/${project.key}/importar/vista-previa`, body)).data.data) } catch (e) { setErr(msg(e)) } finally { setBusy(false) }
  }
  const confirm = async () => {
    if (!preview?.token) return
    setBusy(true); setErr(null)
    try { setDone((await api.post<{ message: string }>(`/proyectos/${project.key}/importar`, { token: preview.token })).data.message); setPreview(null); setFile(null); notifyIssuesChanged() } catch (e) { setErr(msg(e)) } finally { setBusy(false) }
  }

  return (
    <ProjectShell title="Importar">
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>Carga masiva de incidencias desde CSV o Excel. Si la columna «Código» trae una clave existente, la actualiza.</p>
      <Card title="Importar incidencias">
        <ol className="collab-steps">
          <li>Descarga la plantilla CSV (separador «;», se abre en Excel). <a className="btn s" href={`/api/proyectos/${project.key}/importar/plantilla`} download>Descargar plantilla CSV</a></li>
          <li>Complétala y súbela (CSV o Excel .xlsx, hasta 1 000 filas). <span className="collab-actions"><input className="in" type="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" aria-label="Archivo a importar" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setPreview(null) }} /><Button variant="primary" disabled={!file || busy} onClick={() => void upload()}>{busy && !preview ? 'Leyendo…' : 'Ver vista previa'}</Button></span></li>
          <li>Revisa la vista previa y confirma. Si alguna fila tiene errores no se importa nada.</li>
        </ol>
        <Notice>{err}</Notice>
        <Notice tone="ok">{done}</Notice>
      </Card>
      {preview && (
        <Card title="Vista previa">
          <p style={{ margin: 0 }}><b>{preview.creates}</b> nuevas · <b>{preview.updates}</b> para actualizar · {preview.errors ? <b className="collab-err">{preview.errors} errores</b> : 'sin errores'}</p>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Fila</th><th>Acción</th><th>Incidencia</th><th>Revisión</th></tr></thead>
              <tbody>
                {preview.rows.map((r) => (
                  <tr key={r.line} className={r.errors.length ? 'collab-row-err' : undefined}>
                    <td>{r.line}</td>
                    <td><Chip tone={r.action === 'crear' ? 'baja' : 'lila'}>{r.action === 'crear' ? 'Crear' : 'Actualizar'}</Chip></td>
                    <td>{r.key && <b>{r.key} </b>}{r.title ?? ''}</td>
                    <td>{r.errors.length === 0 && r.warnings.length === 0 ? <span className="muted">Correcta</span> : <>{r.errors.map((e, i) => <div key={i} className="collab-err">{e}</div>)}{r.warnings.map((w, i) => <div key={i} className="muted">{w}</div>)}</>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="collab-actions"><Button variant="primary" disabled={!preview.token || busy} onClick={() => void confirm()}>Importar {preview.creates + preview.updates} filas</Button>{!preview.token && <span className="muted" style={{ fontSize: 13 }}>Corrige los errores en el archivo y vuelve a subirlo.</span>}</div>
        </Card>
      )}
      <Card title="Exportar">
        <div className="collab-actions"><ExportButtons report="incidencias" filters={{ projects: [project.key] }} formats={['csv', 'xlsx', 'pdf']} /><span className="muted" style={{ fontSize: 13 }}>Todas las incidencias del proyecto, con las mismas columnas que la plantilla para volver a importarlas.</span></div>
      </Card>
    </ProjectShell>
  )
}

// ---------- Equipos del proyecto ----------

type TeamsData = { linked: number[]; teams: { id: number; name: string }[]; visibility: string }

/** Agregar a todo un equipo de la organización con un rol de proyecto (en Proyecto · Equipo). */
export function TeamInviteCard({ roles, onDone }: { roles: { id: number; key: string; name: string }[]; onDone: (message: string) => Promise<void> | void }) {
  const { project, can } = useProject()
  const { data } = useApi<TeamsData>(`/proyectos/${project.key}/equipos`)
  const [v, setV] = useState({ team_id: '', role_id: '' })
  const [err, setErr] = useState<string | null>(null)
  if (!can('manage') || project.status === 'archivado' || !data) return null
  return (
    <Card title="Agregar un equipo completo">
      {data.teams.length === 0 ? <p className="muted" style={{ margin: 0, fontSize: 13 }}>No hay equipos en la organización. Se crean en <Link to="/equipos">Equipos</Link>.</p> : (
        <div className="collab-filters">
          <SelectField label="Equipo" value={v.team_id} onChange={(e) => setV({ ...v, team_id: e.target.value })}><option value="">Elige un equipo</option>{data.teams.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</SelectField>
          <SelectField label="Rol en el proyecto" value={v.role_id} onChange={(e) => setV({ ...v, role_id: e.target.value })}><option value="">Elige un rol</option>{roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}</SelectField>
          <div className="collab-end"><Button variant="primary" disabled={!v.team_id || !v.role_id} onClick={async () => { setErr(null); try { const { data: r } = await api.post<{ message: string }>(`/proyectos/${project.key}/equipos/invitar`, { team_id: Number(v.team_id), role_id: Number(v.role_id) }); setV({ team_id: '', role_id: '' }); await onDone(r.message) } catch (e) { setErr(msg(e)) } }}>Agregar equipo</Button></div>
        </div>
      )}
      <p className="muted" style={{ margin: 0, fontSize: 12.5 }}>Se agregan las personas del equipo que todavía no están en el proyecto; las que ya están conservan su rol.</p>
      <Notice>{err}</Notice>
    </Card>
  )
}

/** Equipos que ven el proyecto cuando su visibilidad es «Equipo» (en la configuración del proyecto). */
export function ProjectTeamsPicker({ disabled }: { disabled?: boolean }): ReactNode {
  const { project } = useProject()
  const { data, reload } = useApi<TeamsData>(`/proyectos/${project.key}/equipos`)
  const [sel, setSel] = useState<number[] | null>(null)
  const [note, setNote] = useState<{ ok: boolean; text: string } | null>(null)
  if (!data) return null
  const chosen = sel ?? data.linked
  return (
    <div className="collab-teampick">
      <b style={{ fontSize: 13.5 }}>Equipos que ven el proyecto (solo para ver)</b>
      {data.teams.length === 0 && <span className="muted" style={{ fontSize: 13 }}>No hay equipos. Créalos en <Link to="/equipos">Equipos</Link>.</span>}
      <div className="collab-checks">
        {data.teams.map((t) => <label key={t.id} className="check"><input type="checkbox" disabled={disabled} checked={chosen.includes(t.id)} onChange={(e) => setSel(e.target.checked ? [...chosen, t.id] : chosen.filter((x) => x !== t.id))} /> {t.name}</label>)}
      </div>
      {data.teams.length > 0 && <div><Button small disabled={disabled || sel === null} onClick={async () => { try { const { data: r } = await api.put<{ message: string }>(`/proyectos/${project.key}/equipos`, { team_ids: chosen }); setNote({ ok: true, text: r.message }); setSel(null); await reload() } catch (e) { setNote({ ok: false, text: msg(e) }) } }}>Guardar equipos</Button></div>}
      {note && <Notice tone={note.ok ? 'ok' : 'error'}>{note.text}</Notice>}
    </div>
  )
}
