import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Modal, Notice, Toast } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Chip, EmptyState } from '../../components/ui'
import { api } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ProjectShell } from '../projects/ProjectRoute'
import { dmy, KIND, LIGHT, RESULT, untilLabel, type Light, type PointResult } from './shared'
import './delivery.css'

type Check = { result: 'cumple' | 'falla'; evidence: string; link: string | null; file_name: string | null; by: string | null; at: string }
type Item = { code: string; area: 'seguridad' | 'funcionamiento'; title: string; kind: 'auto' | 'manual' | 'mixed'; help_slug: string; result: PointResult; detail: string; findings: number[]; check: Check | null }
type VersionOpt = { id: number; name: string; status: string; release_on: string | null; released_at: string | null }
type Delivery = {
  applies: boolean
  version: { id: number; name: string; release_on: string | null; status: string } | null
  light: Light
  pass_count: number
  total: number
  items: Item[]
  blockers: string[]
  blocking_findings: { id: number; title: string; priority: string; due_on: string | null }[]
  blocking_count: number
  block_from: 'critica' | 'alta' | 'media'
  last_zap_at: string | null
  override: { reason: string; by: string; at: string } | null
  versions: VersionOpt[]
  can: { check: boolean; force: boolean }
  mfa_enabled: boolean
}

const STATUS: Record<string, string> = { en_curso: 'en curso', planificada: 'planificada', liberada: 'liberada' }
const BLOCK_FROM: Record<string, string> = { critica: 'crítica', alta: 'alta', media: 'media' }

/** Proyecto · Entrega · Estándar mínimo (S5): semáforo de la versión, 21 puntos, evidencias y entrega forzada. */
export function DeliveryPage() {
  const { project } = useProject()
  const [params] = useSearchParams()
  const [versionId, setVersionId] = useState<number | null>(Number(params.get('version_id')) || null)
  const { data, error, reload } = useApi<Delivery>(`/proyectos/${project.key}/entrega${versionId ? `?version_id=${versionId}` : ''}`)
  const [mark, setMark] = useState<Item | null>(null)
  const [forcing, setForcing] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  const done = (message: string) => {
    setMark(null)
    setForcing(false)
    setToast(message)
    void reload()
  }

  const versionPicker = data && data.versions.length > 0 && (
    <label className="fl" style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
      Versión
      <select className="in" value={data.version?.id ?? ''} onChange={(e) => setVersionId(Number(e.target.value) || null)} aria-label="Versión">
        {data.versions.map((v) => (
          <option key={v.id} value={v.id}>
            {v.name} · {v.status === 'liberada' ? `liberada ${dmy(v.released_at ?? v.release_on)}` : `${STATUS[v.status] ?? v.status}${v.release_on ? ` · entrega ${dmy(v.release_on)}` : ''}`}
          </option>
        ))}
      </select>
    </label>
  )

  return (
    <ProjectShell title="Entrega · Estándar mínimo" actions={versionPicker || <></>}>
      {error && <EmptyState title={error} />}
      {!error && !data && <p className="muted">Cargando…</p>}
      {data && !data.applies && (
        <EmptyState title="Este proyecto no aplica el Estándar mínimo">
          <p className="muted">Quien administra el proyecto puede activarlo en Configuración del proyecto. Mientras tanto no aparece en el semáforo ni bloquea el paso a Producción.</p>
        </EmptyState>
      )}
      {data && data.applies && !data.version && (
        <EmptyState title="Todavía no hay una versión para evaluar">
          <p className="muted">El Estándar se evalúa por versión: crea una versión «En curso» con fecha de entrega en Versiones.</p>
          <Link className="btn" to={`/proyectos/${project.key}/versiones`}>Ir a Versiones</Link>
        </EmptyState>
      )}
      {data && data.applies && data.version && (
        <>
          <Band data={data} onReload={() => { void reload(); setToast('Evaluación actualizada.') }} onForce={() => setForcing(true)} />
          <div className="dl-cols">
            <Points title="Seguridad · S1 a S14" hint="Automáticos con escáneres" items={data.items.filter((i) => i.area === 'seguridad')} data={data} onMark={setMark} onDone={done} />
            <Points title="Funcionamiento · F1 a F7" hint="La mayoría con evidencia manual" items={data.items.filter((i) => i.area === 'funcionamiento')} data={data} onMark={setMark} onDone={done} />
          </div>
        </>
      )}
      {mark && data?.version && <EvidenceModal item={mark} versionId={data.version.id} onClose={() => setMark(null)} onDone={done} />}
      {forcing && data?.version && <ForceModal data={data} onClose={() => setForcing(false)} onDone={done} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}

function Band({ data, onReload, onForce }: { data: Delivery; onReload: () => void; onForce: () => void }) {
  const { project } = useProject()
  const v = data.version!
  return (
    <>
      <section className={`card dl-band ${data.light}`} aria-label="Semáforo de la entrega">
        <div className="dl-band-main">
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span className={`dl-dot ${data.light}`} />
            <b className="big">{LIGHT[data.light]}</b>
          </div>
          <span style={{ fontSize: 14 }}>
            {data.pass_count} de {data.total} puntos cumplen · versión {v.name}
            {v.release_on ? ` · entrega el ${dmy(v.release_on)} (${untilLabel(v.release_on)})` : ' · sin fecha de entrega'}
          </span>
          {data.blockers.length > 0 && (
            <span className="muted" style={{ fontSize: 13 }}>
              Bloquean el paso a Producción: <span className="dl-blk">{data.blockers.join(', ')}</span>
            </span>
          )}
          {data.blocking_count > 0 && (
            <span className="muted" style={{ fontSize: 13 }}>
              {data.blocking_count === 1 ? '1 hallazgo abierto' : `${data.blocking_count} hallazgos abiertos`} de prioridad {BLOCK_FROM[data.block_from]} o mayor:{' '}
              {data.blocking_findings.slice(0, 4).map((f, i) => (
                <span key={f.id}>
                  {i > 0 && ', '}
                  <Link to={`/proyectos/${project.key}/seguridad/hallazgos/${f.id}`}>#{f.id} {f.title}</Link>
                </span>
              ))}
              {data.blocking_count > 4 && (
                <>
                  {' '}· <Link to={`/proyectos/${project.key}/seguridad/hallazgos`}>ver todos</Link>
                </>
              )}
            </span>
          )}
          {!data.last_zap_at && <span className="muted" style={{ fontSize: 12.5 }}>Sin escaneo web (ZAP) en los últimos 30 días: los puntos que dependen de él quedan sin evidencia.</span>}
        </div>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <Button onClick={onReload}>Volver a evaluar</Button>
          {data.can.force && !data.override && (data.light !== 'verde' || data.blocking_count > 0) && <Button onClick={onForce}>Forzar entrega…</Button>}
        </div>
      </section>
      {data.override && (
        <Notice tone="info">
          Entrega forzada por {data.override.by} el {dmy(data.override.at)}. Motivo: {data.override.reason}
        </Notice>
      )}
    </>
  )
}

function Points({ title, hint, items, data, onMark, onDone }: { title: string; hint: string; items: Item[]; data: Delivery; onMark: (i: Item) => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const form = useSubmit()

  async function download(item: Item) {
    const res = await api.get(`/proyectos/${project.key}/entrega/puntos/${item.code}/archivo?version_id=${data.version!.id}`, { responseType: 'blob' })
    const url = URL.createObjectURL(res.data as Blob)
    window.open(url, '_blank', 'noopener')
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  }

  return (
    <section className="card dl-sec">
      <div className="dl-sec-head">
        <h2>{title}</h2>
        <span className="muted" style={{ fontSize: 13 }}>{hint}</span>
      </div>
      {items.map((it) => (
        <div key={it.code} className="dl-row" data-testid={`punto-${it.code}`}>
          <span className="dl-code">{it.code}</span>
          <span className="dl-title">
            {it.title}
            <div className="muted">
              {KIND[it.kind]}
              {it.detail ? ` · ${it.detail}` : ''}
            </div>
            {it.check && (
              <div className="muted">
                Evidencia: {it.check.evidence}
                {it.check.link && (
                  <>
                    {' '}· <a href={it.check.link} target="_blank" rel="noreferrer noopener">enlace</a>
                  </>
                )}
                {it.check.file_name && (
                  <>
                    {' '}· <button type="button" className="lnk" style={{ background: 'none', border: 0, padding: 0, color: 'var(--brand-link)', cursor: 'pointer', font: 'inherit' }} onClick={() => void download(it)}>{it.check.file_name}</button>
                  </>
                )}
              </div>
            )}
          </span>
          <Chip tone={RESULT[it.result][1]}>{RESULT[it.result][0]}</Chip>
          <span className="dl-acts">
            {data.can.check && it.kind !== 'auto' && <Button small onClick={() => onMark(it)}>{it.check ? 'Cambiar evidencia' : 'Marcar con evidencia'}</Button>}
            {data.can.check && it.check && (
              <Button small onClick={() => window.confirm(`¿Quitar la evidencia de ${it.code}? El punto vuelve a quedar pendiente.`) && form.run(async () => onDone((await api.delete<{ message: string }>(`/proyectos/${project.key}/entrega/puntos/${it.code}?version_id=${data.version!.id}`)).data.message))}>
                Quitar
              </Button>
            )}
            {it.findings.length > 0 && <Link className="btn s" to={`/proyectos/${project.key}/seguridad/hallazgos?point=${it.code}`}>Ver hallazgos</Link>}
            <Link className="btn s" to={`/ayuda/${it.help_slug}`} aria-label={`Cómo cumplir ${it.code}`}>Cómo cumplir</Link>
          </span>
        </div>
      ))}
      {form.error && <div style={{ padding: '0 16px 12px' }}><Notice>{form.error.message}</Notice></div>}
    </section>
  )
}

function EvidenceModal({ item, versionId, onClose, onDone }: { item: Item; versionId: number; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [v, setV] = useState({ result: item.check?.result ?? 'cumple', evidence: item.check?.evidence ?? '', link: item.check?.link ?? '' })
  const [file, setFile] = useState<File | null>(null)
  const form = useSubmit()

  const save = () =>
    form.run(async () => {
      const body = new FormData()
      body.append('version_id', String(versionId))
      body.append('result', v.result)
      body.append('evidence', v.evidence.trim())
      if (v.link.trim()) body.append('link', v.link.trim())
      if (file) body.append('file', file)
      onDone((await api.post<{ message: string }>(`/proyectos/${project.key}/entrega/puntos/${item.code}`, body)).data.message)
    })

  return (
    <Modal
      title={`${item.code} · Marcar con evidencia`}
      open
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          <Button variant="primary" disabled={form.busy || v.evidence.trim().length < 10} onClick={save}>
            {form.busy ? 'Guardando…' : 'Guardar'}
          </Button>
        </>
      }
    >
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>{item.title}. La evidencia vale solo para esta versión.</p>
      <SelectField label="Resultado" value={v.result} onChange={(e) => setV({ ...v, result: e.target.value as 'cumple' | 'falla' })}>
        <option value="cumple">Cumple</option>
        <option value="falla">No cumple</option>
      </SelectField>
      <label className="fl">
        Qué se revisó
        <textarea className="in" rows={3} maxLength={2000} value={v.evidence} onChange={(e) => setV({ ...v, evidence: e.target.value })} aria-invalid={!!form.field('evidence')} placeholder="Por ejemplo: prueba con dos usuarios; ninguno ve los pagos del otro." />
        {form.field('evidence') && <span className="field-error">{form.field('evidence')}</span>}
      </label>
      <TextField label="Enlace (opcional)" type="url" placeholder="https://" value={v.link} onChange={(e) => setV({ ...v, link: e.target.value })} error={form.field('link')} />
      <label className="fl">
        Archivo (PDF, PNG o JPG, hasta 10 MB)
        <input className="in" type="file" accept="application/pdf,image/png,image/jpeg" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
        {form.field('file') && <span className="field-error">{form.field('file')}</span>}
      </label>
      {v.result === 'cumple' && <span className="muted" style={{ fontSize: 12.5 }}>Para «Cumple» hace falta un enlace o un archivo.</span>}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}

function ForceModal({ data, onClose, onDone }: { data: Delivery; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const [reason, setReason] = useState('')
  const [code, setCode] = useState('')
  const form = useSubmit()
  const ready = reason.trim().length >= 20 && code.trim().length >= 6

  return (
    <Modal
      title="Forzar la entrega con puntos pendientes"
      open
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancelar</Button>
          {data.mfa_enabled && (
            <Button variant="primary" disabled={form.busy || !ready} onClick={() => form.run(async () => onDone((await api.post<{ message: string }>(`/proyectos/${project.key}/entrega/forzar`, { version_id: data.version!.id, reason: reason.trim(), code: code.trim() })).data.message))}>
              {form.busy ? 'Registrando…' : 'Forzar y registrar'}
            </Button>
          )}
        </>
      }
    >
      <div className="card dl-force" style={{ boxShadow: 'none' }}>
        <b>Versión {data.version!.name}: {data.blockers.length} puntos pendientes{data.blocking_count > 0 ? ` y ${data.blocking_count} hallazgos que bloquean` : ''}</b>
        <span style={{ fontSize: 13.5 }}>Solo personas con el permiso «Forzar entrega». El motivo (mínimo 20 caracteres) queda en la bitácora del ciclo de vida y en la auditoría.</span>
      </div>
      {!data.mfa_enabled ? (
        <Notice tone="info">
          Para forzar una entrega necesitas el segundo factor. <Link to="/mi-cuenta/segundo-factor">Actívalo en Mi cuenta</Link>.
        </Notice>
      ) : (
        <>
          <label className="fl">
            Motivo
            <textarea className="in" rows={3} maxLength={2000} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Por ejemplo: corrección urgente del cobro duplicado; S4 se corrige en 2.4.1 antes del 08/11." aria-invalid={!!form.field('reason')} />
            <span className="muted" style={{ fontWeight: 400 }}>{reason.trim().length} de 20 caracteres mínimos</span>
            {form.field('reason') && <span className="field-error">{form.field('reason')}</span>}
          </label>
          <TextField label="Código de la app autenticadora" inputMode="numeric" autoComplete="one-time-code" maxLength={20} value={code} onChange={(e) => setCode(e.target.value)} error={form.field('code')} />
        </>
      )}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
    </Modal>
  )
}
