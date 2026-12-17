import { useState } from 'react'
import { LoadState, Notice } from '../../components/feedback'
import { Button, Card } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useApi } from '../../lib/useApi'

/**
 * S48 (IAJ-03, RN-235) · Configuración › IA › Consumo por proyecto: tokens y dólares estimados del mes por proyecto y por
 * IA, y el tope propio de cada proyecto (vacío = sin tope propio; nunca pasa el de la organización).
 */
type ByAi = { provider: string; label: string; model: string | null; tokens: number; calls: number; usd: number | null }
type Row = { id: number | null; key: string | null; name: string; cap: number | null; tokens: number; usd: number | null; by_ai: ByAi[] }
type Usage = { month: string; org_cap: number; total: { tokens: number; usd: number }; projects: Row[] }

const nf = (n: number) => n.toLocaleString('es-PE')
const THIS_MONTH = new Date().toISOString().slice(0, 7)
const usd = (v: number | null) => (v === null ? 'sin precio' : `US$ ${v.toFixed(2)}`)

export function ProjectUsageCard() {
  const [month, setMonth] = useState(THIS_MONTH)
  const page = useApi<Usage>(`/org/ia/consumo?mes=${month}`)
  const [caps, setCaps] = useState<Record<string, string>>({})
  const [open, setOpen] = useState<string | null>(null)
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  const d = page.data

  async function save(row: Row) {
    if (!row.key) return
    const raw = (caps[row.key] ?? (row.cap === null ? '' : String(row.cap))).trim()
    setMsg(null)
    try {
      const r = await api.put<{ message: string }>(`/org/ia/consumo/${row.key}`, { monthly_tokens: raw === '' ? null : Number(raw) })
      setMsg({ ok: true, text: r.data.message })
      await page.reload()
    } catch (e) { setMsg({ ok: false, text: readError(e).message }) }
  }

  return (
    <Card title="Consumo por proyecto">
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>
        Cuánta IA usó cada proyecto en el mes. Cada proyecto puede tener su propio tope, siempre dentro del de la organización: al 80 % se avisa a su líder y al 100 % se detienen solo sus análisis (quedan «Detenida por tope» y se reanudan al subir el tope).
      </p>
      <label className="as-month">Mes <input className="in" type="month" value={month} max={THIS_MONTH} onChange={(e) => e.target.value && setMonth(e.target.value)} /></label>
      {!d ? <LoadState loading={page.loading} error={page.error} onRetry={() => void page.reload()} /> : (
        <>
          <span style={{ fontSize: 14 }}>Total del mes: <b>{nf(d.total.tokens)}</b> tokens · cerca de <b>US$ {d.total.usd.toFixed(2)}</b>{d.org_cap ? ` · tope de la organización: ${nf(d.org_cap)}` : ''}</span>
          <div className="t-wrap">
            <table className="t">
              <thead><tr><th>Proyecto</th><th>Tokens</th><th>Costo</th><th>Tope propio (tokens por mes)</th><th /></tr></thead>
              <tbody>
                {d.projects.map((r) => {
                  const k = r.key ?? 'sin'
                  const pct = r.cap ? Math.round((100 * r.tokens) / r.cap) : null
                  return (
                    <tr key={k}>
                      <td>
                        {r.key ? <b>{r.key}</b> : null} {r.name}
                        {r.by_ai.length > 0 && <button type="button" className="as-more" onClick={() => setOpen(open === k ? null : k)}>{open === k ? 'Ocultar IA' : `Ver por IA (${r.by_ai.length})`}</button>}
                        {open === k && (
                          <ul className="as-by-ai">{r.by_ai.map((a, i) => <li key={i}>{a.label}{a.model ? ` · ${a.model}` : ''}: {nf(a.tokens)} tokens en {nf(a.calls)} llamadas · {usd(a.usd)}</li>)}</ul>
                        )}
                      </td>
                      <td>{nf(r.tokens)}{pct !== null && <span className={pct >= 100 ? 'as-over' : pct >= 80 ? 'as-warn' : 'muted'}> ({pct} %)</span>}</td>
                      <td>{usd(r.usd)}</td>
                      <td>
                        {r.key ? (
                          <input className="in as-cap" type="number" min={1000} step={1000} aria-label={`Tope propio de ${r.key}`} placeholder="Sin tope propio" value={caps[r.key] ?? (r.cap === null ? '' : String(r.cap))} onChange={(e) => setCaps({ ...caps, [r.key!]: e.target.value })} />
                        ) : <span className="muted">—</span>}
                      </td>
                      <td>{r.key && <Button small onClick={() => void save(r)}>Guardar</Button>}</td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
          {msg && <Notice tone={msg.ok ? 'ok' : undefined}>{msg.text}</Notice>}
        </>
      )}
    </Card>
  )
}
