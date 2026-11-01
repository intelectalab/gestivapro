import { useState } from 'react'
import { Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card } from '../../components/ui'
import { api } from '../../lib/api'
import { useApi } from '../../lib/useApi'
import { useSubmit } from '../../lib/useSubmit'
import { ConfigLayout } from '../config/ConfigLayout'
import './ai.css'

type Config = { enabled: boolean; provider: string | null; model: string | null; base_url: string | null; daily_limit: number; has_key: boolean; providers: Record<string, string>; default_models: Record<string, string> }

/** S12-5 · Configuración › Asistente con IA: apagado de fábrica; la organización usa su propia clave. */
export function AssistantConfigPage() {
  const { data, reload } = useApi<Config>('/org/asistente')
  return (
    <ConfigLayout title="Asistente con IA" intro="Apagado por defecto. Sirve con cualquier proveedor: la organización usa su propia clave y paga su propio consumo.">
      {data ? <AssistantForm initial={data} onSaved={reload} /> : <p className="muted">Cargando…</p>}
    </ConfigLayout>
  )
}

function AssistantForm({ initial, onSaved }: { initial: Config; onSaved: () => void }) {
  const [v, setV] = useState({ enabled: initial.enabled, provider: initial.provider ?? '', model: initial.model ?? '', base_url: initial.base_url ?? '', api_key: '', daily_limit: initial.daily_limit })
  const form = useSubmit()
  const pickProvider = (provider: string) => setV({ ...v, provider, model: v.model || initial.default_models[provider] || '' })

  return (
    <div className="as-grid">
      <Card title={`Asistente ${v.enabled ? 'encendido' : 'apagado'}`}>
        <form
          className="as-form"
          onSubmit={(e) => {
            e.preventDefault()
            void form.run(async () => {
              const r = await api.put<{ message: string }>('/org/asistente', { ...v, provider: v.provider || null, model: v.model || null, base_url: v.base_url || null, api_key: v.api_key || null })
              setV({ ...v, api_key: '' })
              onSaved()
              return r.data.message
            })
          }}
        >
          <label className="as-switch">
            <input type="checkbox" checked={v.enabled} onChange={(e) => setV({ ...v, enabled: e.target.checked })} />
            Activar el asistente para esta organización
          </label>
          <SelectField label="Proveedor" value={v.provider} onChange={(e) => pickProvider(e.target.value)} error={form.field('provider')}>
            <option value="">Elegir proveedor…</option>
            {Object.entries(initial.providers).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </SelectField>
          <TextField label="Modelo" value={v.model} onChange={(e) => setV({ ...v, model: e.target.value })} hint={v.provider && initial.default_models[v.provider] ? `Sugerido: ${initial.default_models[v.provider]}` : 'El nombre del modelo tal como lo da tu proveedor.'} error={form.field('model')} />
          {v.provider === 'compatible' && <TextField label="Dirección del proveedor" type="url" placeholder="https://…" value={v.base_url} onChange={(e) => setV({ ...v, base_url: e.target.value })} hint="Solo https:// y una dirección pública." error={form.field('base_url')} />}
          <TextField
            label="Clave de API"
            type="password"
            autoComplete="off"
            value={v.api_key}
            placeholder={initial.has_key ? '••••••••••••' : ''}
            onChange={(e) => setV({ ...v, api_key: e.target.value })}
            hint={initial.has_key ? 'Clave guardada · escribe otra para cambiarla.' : 'Se guarda cifrada. Nadie la puede volver a ver.'}
            error={form.field('api_key')}
          />
          <TextField label="Consultas por día" type="number" min={1} max={5000} value={v.daily_limit} onChange={(e) => setV({ ...v, daily_limit: Number(e.target.value) })} hint="Para toda la organización." error={form.field('daily_limit')} />
          <div><Button variant="primary" type="submit" disabled={form.busy}>{form.busy ? 'Guardando…' : 'Guardar'}</Button></div>
          <Notice tone="ok">{form.ok}</Notice>
          <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
        </form>
      </Card>
      <Card title="Qué se envía y qué hace">
        <div className="as-note">
          <span><b>Qué se envía:</b> solo el fragmento del hallazgo (unas líneas) y su descripción. Nunca el repositorio completo, claves ni datos de clientes.</span>
          <span><b>Qué hace:</b> explica y propone. Nunca cambia código, estados ni informes por sí solo.</span>
          <span>La sugerencia aparece en la ficha de cada hallazgo con el botón «Pedir sugerencia al asistente», marcada como «Generado por IA · revisar antes de usar». Cada consulta queda en la bitácora.</span>
        </div>
      </Card>
    </div>
  )
}
