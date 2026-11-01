import { useEffect, useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import axios from 'axios'
import { api, readError } from '../../lib/api'
import './collab.css'

type Field = { key: string; label: string; type: 'texto' | 'texto_largo' | 'lista' | 'correo' | 'numero' | 'fecha' | 'archivo'; required: boolean; options: string[] | null }
type View = { name: string; intro: string | null; project: string | null; access: 'publico' | 'interno'; fields: Field[]; stamp: string; trap: string }

/**
 * Formulario (S7a-3), sin el marco de la aplicación: los públicos se responden sin iniciar sesión.
 * Lleva un campo trampa oculto (los robots lo llenan) y la marca de tiempo que entregó el servidor.
 */
export function PublicFormPage() {
  const { token = '' } = useParams()
  const [view, setView] = useState<View | null>(null)
  const [status, setStatus] = useState<'cargando' | 'listo' | 'sin_sesion' | 'no_existe' | 'enviado'>('cargando')
  const [values, setValues] = useState<Record<string, string>>({})
  const [files, setFiles] = useState<Record<string, File | null>>({})
  const [trap, setTrap] = useState('')
  const [error, setError] = useState<{ message: string; fields: Record<string, string> } | null>(null)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState('')

  useEffect(() => {
    let alive = true
    api.get<{ data: View }>(`/formularios/${encodeURIComponent(token)}`)
      .then(({ data }) => { if (alive) { setView(data.data); setStatus('listo') } })
      .catch((e) => { if (!alive) return; const s = axios.isAxiosError(e) ? e.response?.status : 0; setStatus(s === 401 ? 'sin_sesion' : 'no_existe') })
    return () => { alive = false }
  }, [token])

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (!view) return
    const body = new FormData()
    for (const f of view.fields) {
      if (f.type === 'archivo') { const file = files[f.key]; if (file) body.append(`campos[${f.key}]`, file) }
      else if ((values[f.key] ?? '') !== '') body.append(`campos[${f.key}]`, values[f.key])
    }
    body.append('stamp', view.stamp)
    body.append(view.trap, trap)
    setBusy(true)
    setError(null)
    try {
      const { data } = await api.post<{ message: string }>(`/formularios/${encodeURIComponent(token)}`, body)
      setDone(data.message)
      setStatus('enviado')
    } catch (err) {
      const status = axios.isAxiosError(err) ? err.response?.status : 0
      const r = readError(err)
      const fields: Record<string, string> = {}
      for (const [k, v] of Object.entries(r.fields)) fields[k.replace(/^campos\./, '')] = v
      setError({ message: status === 429 ? 'Se enviaron demasiados formularios desde tu conexión. Espera un minuto y vuelve a intentar.' : r.message, fields })
    } finally {
      setBusy(false)
    }
  }

  const set = (k: string, v: string) => setValues((x) => ({ ...x, [k]: v }))

  return (
    <div className="pubform">
      <div className="card pubform-card">
        {status === 'cargando' && <p className="muted">Cargando…</p>}
        {status === 'no_existe' && <><h1>Formulario no disponible</h1><p className="muted">Este formulario no existe o ya no recibe respuestas. Pide el enlace nuevo a quien te lo envió.</p></>}
        {status === 'sin_sesion' && <><h1>Formulario interno</h1><p className="muted">Este formulario es para las personas de la organización. Ingresa al sistema y vuelve a abrir el enlace.</p><Link className="btn p" to={`/ingresar?volver=${encodeURIComponent(`/f/${token}`)}`}>Ingresar</Link></>}
        {status === 'enviado' && <><h1>{view?.name}</h1><div className="notice notice-ok" role="status">{done}</div><p className="muted">Ya puedes cerrar esta página.</p></>}
        {status === 'listo' && view && (
          <form onSubmit={(e) => void submit(e)} noValidate>
            <h1>{view.name}</h1>
            <p className="muted pubform-sub">{view.project} · {view.access === 'publico' ? 'formulario público, sin iniciar sesión' : 'formulario interno'}.</p>
            {view.intro && <p className="pubform-intro">{view.intro}</p>}
            {view.fields.map((f) => {
              const id = `pf-${f.key}`
              const err = error?.fields[f.key]
              const label = <>{f.label}{f.required && <span aria-hidden="true" className="pubform-req"> *</span>}</>
              return (
                <div key={f.key} className="fl">
                  <label htmlFor={id}>{label}</label>
                  {f.type === 'texto_largo' ? <textarea id={id} className="in" rows={4} required={f.required} value={values[f.key] ?? ''} onChange={(e) => set(f.key, e.target.value)} />
                    : f.type === 'lista' ? <select id={id} className="in" required={f.required} value={values[f.key] ?? ''} onChange={(e) => set(f.key, e.target.value)}><option value="">Elige una opción</option>{(f.options ?? []).map((o) => <option key={o} value={o}>{o}</option>)}</select>
                    : f.type === 'archivo' ? <input id={id} className="in" type="file" accept="image/png,image/jpeg,image/gif,image/webp,application/pdf" onChange={(e) => setFiles((x) => ({ ...x, [f.key]: e.target.files?.[0] ?? null }))} />
                    : <input id={id} className="in" type={f.type === 'correo' ? 'email' : f.type === 'numero' ? 'number' : f.type === 'fecha' ? 'date' : 'text'} required={f.required} value={values[f.key] ?? ''} onChange={(e) => set(f.key, e.target.value)} />}
                  {f.type === 'archivo' && <small className="muted">Imagen o PDF, hasta 10 MB.</small>}
                  {err && <small className="field-error">{err}</small>}
                </div>
              )
            })}
            {/* Campo trampa: las personas no lo ven ni lo alcanzan con el teclado; los robots lo llenan. */}
            <div className="pubform-trap" aria-hidden="true">
              <label htmlFor="pf-trap">No llenar este campo</label>
              <input id="pf-trap" name={view.trap} type="text" tabIndex={-1} autoComplete="off" value={trap} onChange={(e) => setTrap(e.target.value)} />
            </div>
            {error && <div className="notice notice-error" role="alert">{error.message}</div>}
            <button type="submit" className="btn p" disabled={busy}>{busy ? 'Enviando…' : 'Enviar'}</button>
          </form>
        )}
      </div>
    </div>
  )
}
