import { isAxiosError } from 'axios'
import { useState } from 'react'
import { Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Chip, type ChipTone } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { COST_EXAMPLES, TIERS, choiceBody, costLevel, costUsd, findModel, formatUsd, priceNumber as num, tokensLabel, type Catalog, type CostLevel, type ModelChoice } from './modelCost'

/**
 * S42 · Selector de proveedor y modelo con su precio por millón de tokens, aviso de cuánto consume y «Probar conexión».
 * Se usa en los usos de Configuración › IA (asistente, supervisor, pruebas) y en «Otras IA».
 */

export type TestTarget = { target: 'uso'; usage: string } | { target: 'otra'; id: number } | { target: 'nueva' }

const OTHER = '__otro'
const LEVEL: Record<CostLevel, [string, ChipTone]> = { barato: ['Barato', 'ok'], medio: ['Costo medio', 'media'], caro: ['Caro', 'alta'] }
const price = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v))

export function ModelPicker({ catalog, value, onChange, field, apiKey, test, allowLocal = true }: {
  catalog: Catalog; value: ModelChoice; onChange: (v: ModelChoice) => void; field: (name: string) => string | undefined
  apiKey: string; test: TestTarget; allowLocal?: boolean
}) {
  const prov = catalog.providers.find((p) => p.key === value.provider) ?? null
  const models = prov?.models ?? []
  const known = findModel(catalog, value.provider, value.model)
  const [custom, setCustom] = useState(() => value.model !== '' && !known)
  const [testing, setTesting] = useState(false)
  const [result, setResult] = useState<{ ok: boolean; text: string; models: string[] } | null>(null)
  const [allModels, setAllModels] = useState(false)
  const typing = custom || models.length === 0

  function pickProvider(key: string) {
    const list = catalog.providers.find((p) => p.key === key)?.models ?? []
    const first = list.find((m) => m.tier === 'equilibrado') ?? list[0]
    setCustom(false); setResult(null)
    onChange({ ...value, provider: key, model: first?.id ?? '', price_in: price(first?.in), price_out: price(first?.out) })
  }
  function pickModel(id: string) {
    if (id === OTHER) { setCustom(true); onChange({ ...value, model: '' }); return }
    const m = models.find((x) => x.id === id)
    setCustom(false)
    onChange({ ...value, model: id, price_in: price(m?.in ?? null), price_out: price(m?.out ?? null) })
  }
  /** Un modelo de la lista de la cuenta: si está en el catálogo, trae su precio. */
  function pickAccountModel(id: string) {
    const m = findModel(catalog, value.provider, id)
    setCustom(!m)
    onChange({ ...value, model: id, ...(m ? { price_in: price(m.in), price_out: price(m.out) } : {}) })
  }

  async function probe() {
    setTesting(true); setResult(null); setAllModels(false)
    const body = choiceBody(value, allowLocal)
    try {
      const r = await api.post<{ message: string; models: string[] }>('/org/ia/probar', {
        ...test, provider: body.provider, model: body.model, base_url: body.base_url, is_local: body.is_local, api_key: apiKey || null,
      })
      setResult({ ok: true, text: r.data.message, models: r.data.models ?? [] })
    } catch (e) {
      const extra = isAxiosError(e) ? (e.response?.data as { models?: string[] } | undefined)?.models : undefined
      setResult({ ok: false, text: readError(e).message, models: extra ?? [] })
    } finally { setTesting(false) }
  }

  const pin = num(value.price_in)
  const pout = num(value.price_out)
  const level = pin !== null && pout !== null ? costLevel(pin, pout) : null
  const shown = result ? (allModels ? result.models : result.models.slice(0, 30)) : []

  return (
    <div className="mp">
      <SelectField label="Proveedor" value={value.provider} onChange={(e) => pickProvider(e.target.value)} error={field('provider')}>
        <option value="">Elegir proveedor…</option>
        {catalog.providers.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}
      </SelectField>
      {prov && (
        <span className="muted mp-help">
          {prov.help}{prov.fixed_url ? <> · Dirección: <code>{prov.fixed_url}</code></> : null}
        </span>
      )}
      {value.provider === 'compatible' && (
        <>
          <TextField label="Dirección del proveedor" placeholder="https://…" value={value.base_url} onChange={(e) => onChange({ ...value, base_url: e.target.value })} error={field('base_url')} />
          {allowLocal && <label className="as-switch"><input type="checkbox" checked={value.is_local} onChange={(e) => onChange({ ...value, is_local: e.target.checked })} /> Proveedor local (modelo propio en la red del cliente, para instalaciones dedicadas)</label>}
        </>
      )}
      {value.provider && models.length > 0 && (
        <SelectField label="Modelo" value={custom ? OTHER : value.model} onChange={(e) => pickModel(e.target.value)} error={typing ? undefined : field('model')}>
          {!custom && !value.model && <option value="">Elegir modelo…</option>}
          {TIERS.map(([tier, label]) => {
            const list = models.filter((m) => m.tier === tier)
            return list.length ? (
              <optgroup key={tier} label={label}>
                {list.map((m) => <option key={m.id} value={m.id}>{m.name} · US$ {m.in} entrada · US$ {m.out} salida por millón{m.verified ? '' : ' (precio por confirmar)'}</option>)}
              </optgroup>
            ) : null
          })}
          <option value={OTHER}>Otro modelo (escribir el nombre)</option>
        </SelectField>
      )}
      {value.provider && typing && (
        <TextField label={models.length ? 'Nombre del otro modelo' : 'Modelo'} value={value.model} placeholder="como lo pide el proveedor, por ejemplo: nombre-del-modelo" onChange={(e) => onChange({ ...value, model: e.target.value })} error={field('model')} />
      )}
      {value.provider && (
        <div className="mp-prices">
          <TextField label="Precio de entrada (US$ por millón de tokens)" type="number" min={0} max={1000} step="0.001" value={value.price_in} onChange={(e) => onChange({ ...value, price_in: e.target.value })} error={field('price_in')} />
          <TextField label="Precio de salida (US$ por millón de tokens)" type="number" min={0} max={1000} step="0.001" value={value.price_out} onChange={(e) => onChange({ ...value, price_out: e.target.value })} error={field('price_out')} />
        </div>
      )}
      {value.provider && (
        <div className="mp-cost">
          <div className="mp-cost-head"><b>Cuánto consume (estimado)</b>{level && <Chip tone={LEVEL[level][1]}>{LEVEL[level][0]}</Chip>}</div>
          {pin !== null && pout !== null ? (
            <ul>
              {COST_EXAMPLES.map((x) => (
                <li key={x.label}>{x.label}: unos {tokensLabel(x.input)} tokens de entrada y {tokensLabel(x.output)} de salida ≈ <b>{formatUsd(costUsd(x.input, x.output, pin, pout))}</b></li>
              ))}
            </ul>
          ) : <span>Escribe el precio de entrada y de salida para ver cuánto costaría.</span>}
          {known && !known.verified && <span className="mp-warn">Precio por confirmar: revísalo en la página del proveedor antes de usarlo.</span>}
          <span className="muted">Son cálculos aproximados con el precio de arriba; el consumo real depende del tamaño del código y de lo que responda la IA. Precios de referencia revisados el {new Date(`${catalog.checked}T12:00:00`).toLocaleDateString('es-PE')}: si tu proveedor cobra otro, cámbialo.</span>
        </div>
      )}
      {value.provider && (
        <div className="mp-test">
          <div><Button small disabled={testing} onClick={() => void probe()}>{testing ? 'Probando…' : 'Probar conexión'}</Button></div>
          {result && <Notice tone={result.ok ? 'ok' : undefined}>{result.text}</Notice>}
          {result && result.models.length > 0 && (
            <div className="mp-account">
              <span className="muted">Modelos de tu cuenta (pulsa uno para usarlo):</span>
              <div className="mp-chips">
                {shown.map((m) => (
                  <button key={m} type="button" className={`mp-chip${m === value.model ? ' on' : ''}`} onClick={() => pickAccountModel(m)}>{m}</button>
                ))}
                {!allModels && result.models.length > shown.length && <Button small onClick={() => setAllModels(true)}>Ver los {result.models.length}</Button>}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
