import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Notice } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, EmptyState, Table, type ChipTone } from '../../components/ui'
import { AppShell } from '../../layout/AppShell'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import './ai.css'

type Trend = 'sube' | 'baja' | 'igual' | null
type VendorRow = { id: number; name: string; audits: number; score: number | null; days_to_fix: number | null; sla_pct: number | null; trend: Trend }
type HistoryRow = { id: number; code: string; title: string; status: string; date: string | null; score: number | null; verdict: string | null; revoked: boolean }
type VendorDetail = VendorRow & { history: HistoryRow[]; ruc: string | null; contact: string | null; notes: string | null }

const TREND: Record<Exclude<Trend, null>, [string, ChipTone]> = { sube: ['Mejorando', 'ok'], igual: ['Estable', 'baja'], baja: ['Empeorando', 'crit'] }
const VERDICT: Record<string, [string, ChipTone]> = { aprobado: ['Aprobado', 'ok'], observaciones: ['Con observaciones', 'media'], no_aprobado: ['No aprobado', 'crit'] }
const num = (n: number | null, suffix = '') => (n === null ? '—' : `${String(Math.round(Number(n) * 10) / 10).replace('.', ',')}${suffix}`)
const dateEs = (d: string | null) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('es-PE') : 'En curso')

/** S12-2 · Proveedores: quien desarrolla el software, comparado por los resultados de sus auditorías. */
export function VendorsPage() {
  const { data, error, reload } = useApi<{ vendors: VendorRow[]; can_edit: boolean }>('/proveedores')
  const [params, setParams] = useSearchParams()
  const current = Number(params.get('id')) || data?.vendors[0]?.id || 0

  return (
    <AppShell crumb="Proyectos › Organización" title="Proveedores">
      <p className="muted ai-intro">Para la empresa que contrata software: compara a quienes te lo desarrollan con los resultados de sus auditorías. Toca un proveedor para ver su historial.</p>
      {error && <EmptyState title={error} />}
      {data && data.vendors.length === 0 && (
        <EmptyState title="Todavía no hay proveedores">
          <p className="muted">Aparecen solos cuando una auditoría indica el proveedor evaluado.</p>
        </EmptyState>
      )}
      {data && data.vendors.length > 0 && (
        <>
          <div className="vd-grid">
            {data.vendors.map((v) => (
              <button key={v.id} type="button" className={`vd-card${v.id === current ? ' on' : ''}`} aria-pressed={v.id === current} onClick={() => setParams({ id: String(v.id) }, { replace: true })}>
                <div className="vd-head">
                  <b>{v.name}</b>
                  {v.trend && <Chip tone={TREND[v.trend][1]}>{TREND[v.trend][0]}</Chip>}
                </div>
                <div className="vd-kpis">
                  <div><b>{num(v.score)}</b><small>Puntaje medio</small></div>
                  <div><b>{num(v.days_to_fix)}</b><small>Días para corregir</small></div>
                  <div><b>{num(v.sla_pct, ' %')}</b><small>SLA cumplido</small></div>
                </div>
                <small className="muted">{v.audits} {v.audits === 1 ? 'auditoría' : 'auditorías'}</small>
              </button>
            ))}
          </div>
          {current > 0 && <VendorDetailCard key={current} id={current} canEdit={data.can_edit} onSaved={reload} />}
        </>
      )}
    </AppShell>
  )
}

function VendorDetailCard({ id, canEdit, onSaved }: { id: number; canEdit: boolean; onSaved: () => void }) {
  const { data, error } = useApi<VendorDetail>(`/proveedores/${id}`)
  const [edit, setEdit] = useState<{ ruc: string; contact: string; notes: string } | null>(null)
  const form = useSubmit()


  if (error) return <EmptyState title={error} />
  if (!data) return <p className="muted">Cargando…</p>

  return (
    <>
      <Card title={`Auditorías de ${data.name}`}>
        <Table
          rows={[...data.history].reverse()}
          rowKey={(r) => r.id}
          empty="Sin auditorías."
          columns={[
            { key: 'code', title: 'Código', render: (r) => <Link to={`/auditorias/${r.id}`}><b>{r.code}</b></Link> },
            { key: 'sys', title: 'Sistema', render: (r) => r.title },
            { key: 'date', title: 'Fecha', render: (r) => dateEs(r.date) },
            { key: 'score', title: 'Puntaje', render: (r) => num(r.score) },
            { key: 'verdict', title: 'Dictamen', render: (r) => (r.revoked ? <Chip tone="crit">Revocado</Chip> : r.verdict ? <Chip tone={VERDICT[r.verdict]?.[1] ?? 'gris'}>{VERDICT[r.verdict]?.[0] ?? r.verdict}</Chip> : <span className="muted">Pendiente</span>) },
          ]}
        />
      </Card>
      <Card title="Datos del proveedor">
        {!edit ? (
          <>
            <dl className="kv">
              <dt>RUC</dt><dd>{data.ruc ?? '—'}</dd>
              <dt>Contacto</dt><dd style={{ overflowWrap: 'anywhere' }}>{data.contact ?? '—'}</dd>
              <dt>Notas</dt><dd style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{data.notes ?? '—'}</dd>
            </dl>
            {canEdit && <div><Button onClick={() => setEdit({ ruc: data.ruc ?? '', contact: data.contact ?? '', notes: data.notes ?? '' })}>Editar datos</Button></div>}
          </>
        ) : (
          <form
            className="vd-form"
            onSubmit={(e) => {
              e.preventDefault()
              void form.run(async () => {
                const r = await api.put<{ message: string }>(`/proveedores/${id}`, { ruc: edit.ruc || null, contact: edit.contact || null, notes: edit.notes || null })
                setEdit(null)
                onSaved()
                return r.data.message
              })
            }}
          >
            <TextField label="RUC" inputMode="numeric" maxLength={11} value={edit.ruc} onChange={(e) => setEdit({ ...edit, ruc: e.target.value })} error={form.field('ruc')} />
            <TextField label="Contacto" value={edit.contact} onChange={(e) => setEdit({ ...edit, contact: e.target.value })} error={form.field('contact')} />
            <label className="fl full">
              Notas
              <textarea className="in" value={edit.notes} maxLength={2000} onChange={(e) => setEdit({ ...edit, notes: e.target.value })} />
            </label>
            <div className="full" style={{ display: 'flex', gap: 8 }}>
              <Button variant="primary" type="submit" disabled={form.busy}>{form.busy ? 'Guardando…' : 'Guardar'}</Button>
              <Button type="button" onClick={() => setEdit(null)}>Cancelar</Button>
            </div>
          </form>
        )}
        <Notice tone="ok">{form.ok}</Notice>
        <Notice>{form.error?.message ?? null}</Notice>
      </Card>
    </>
  )
}
