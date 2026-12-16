import { useEffect, useState } from 'react'
import { useParams } from 'react-router'
import axios from 'axios'
import { api } from '../../lib/api'
import { Seal, type SealTone } from '../../components/Seal'
import './audits-public.css'

type Verify = {
  state: 'vigente' | 'vencido' | 'reemplazado' | 'revocado'
  code: string
  issuer: string
  client: string
  title: string
  issued_at: string
  valid_until: string
  verdict: string
  verdict_label: string
  warning?: string | null
  version: number
  sha256: string
  revoked_at: string | null
  replaced_by: number | null
}

const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: 'numeric' })

const BAND: Record<Verify['state'], [string, string]> = {
  vigente: ['vp-ok', 'Vigente'],
  vencido: ['vp-warn', 'Vencido'],
  reemplazado: ['vp-gray', 'Reemplazado'],
  revocado: ['vp-bad', 'Revocado'],
}

function Icon({ ok }: { ok: boolean }) {
  return (
    <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M12 2l8 3v6c0 5-3.5 9-8 11-4.5-2-8-6-8-11V5l8-3z" />
      {ok ? <path d="M8.5 12l2.5 2.5 4.5-5" /> : <path d="M9.5 9.5l5 5M14.5 9.5l-5 5" />}
    </svg>
  )
}

/**
 * Verificación pública de un informe de auditoría (S11-5): la abre el QR del PDF, sin iniciar sesión.
 * Solo muestra emisor, cliente, fechas, dictamen, vigencia, estado y la huella; nada técnico.
 */
export function VerifyPage() {
  const { token = '' } = useParams()
  const [data, setData] = useState<Verify | null>(null)
  const [status, setStatus] = useState<'cargando' | 'listo' | 'no_existe' | 'limite' | 'error'>('cargando')
  const [copied, setCopied] = useState(false)

  useEffect(() => {
    let alive = true
    api.get<{ data: Verify }>(`/verificar/${encodeURIComponent(token)}`)
      .then(({ data }) => { if (alive) { setData(data.data); setStatus('listo') } })
      .catch((e) => {
        if (!alive) return
        const s = axios.isAxiosError(e) ? e.response?.status : 0
        setStatus(s === 404 ? 'no_existe' : s === 429 ? 'limite' : 'error')
      })
    return () => { alive = false }
  }, [token])

  useEffect(() => {
    document.title = data ? `Verificación ${data.code}` : 'Verificación de informe'
  }, [data])

  const copy = async () => {
    if (!data) return
    try {
      await navigator.clipboard.writeText(data.sha256)
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    } catch {
      setCopied(false)
    }
  }

  if (status !== 'listo' || !data) {
    const [title, text] = {
      cargando: ['Verificando…', 'Consultando el informe.'],
      no_existe: ['Informe no encontrado', 'No encontramos un informe con ese código. Revise que el enlace o el QR estén completos. Si el problema sigue, pida el documento a quien lo emitió.'],
      limite: ['Demasiadas consultas', 'Se hicieron muchas consultas desde su conexión. Espere un minuto y vuelva a intentar.'],
      error: ['No se pudo verificar', 'No hay conexión con el servidor. Intente de nuevo en unos minutos.'],
      listo: ['', ''],
    }[status]
    return (
      <div className="vp">
        <main className="vp-card">
          <div className={`vp-band ${status === 'no_existe' ? 'vp-bad' : 'vp-gray'}`}>
            {status !== 'cargando' && <Icon ok={false} />}
            <div><small>Estado del informe</small><b>{title}</b></div>
          </div>
          <div className="vp-body"><p className="vp-note">{text}</p></div>
        </main>
      </div>
    )
  }

  const [band, label] = BAND[data.state] ?? ['vp-gray', data.state]
  // El sello sigue al estado del informe (como la banda); el dictamen va escrito en el anillo.
  const sealTone: SealTone = data.state === 'vigente' ? 'verde' : data.state === 'revocado' ? 'rojo' : data.state === 'vencido' ? 'ambar' : 'neutro'
  const extra: [string, string] =
    data.state === 'revocado' && data.revoked_at ? ['Revocado', `el ${day(data.revoked_at)}`]
      : data.state === 'reemplazado' ? ['Reemplazado', data.replaced_by ? `por la versión ${data.replaced_by}` : 'por una versión posterior']
        : data.state === 'vencido' ? ['Vencido', `el ${day(data.valid_until)}`]
          : ['Estado', 'Válido y sin cambios']
  const initials = data.issuer.split(/\s+/).filter((w) => w.length > 2).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || 'TF'

  return (
    <div className="vp">
      <div className="vp-wrap">
      <div className="vp-issuer"><span className="vp-logo" aria-hidden="true">{initials}</span><b>{data.issuer}</b></div>
      <main className="vp-card">
        <div className={`vp-band ${band}`} data-testid="estado-informe">
          <Seal tone={sealTone} size={112} value={data.state === 'vigente' ? '✓' : '✕'} caption={label} ring={`INFORME ${data.code} · ${data.verdict_label.toUpperCase()} · `} label={`Informe ${data.code}: ${label}, ${data.verdict_label}`} />
          <div><small>Estado del informe</small><b>{label}</b><span className="vp-verdict">{data.verdict_label}</span></div>
        </div>
        <div className="vp-body">
          <h1>Informe {data.code}</h1>
          <dl className="kv">
            <dt>Cliente</dt><dd>{data.client}</dd>
            <dt>Fecha de emisión</dt><dd>{day(data.issued_at)}</dd>
            <dt>{data.verdict === 'preparacion' || data.verdict === 'calidad' ? 'Resultado' : 'Dictamen'}</dt><dd>{data.verdict_label}{data.warning && <div className="muted" style={{ fontSize: 13 }}>{data.warning}</div>}</dd>
            <dt>Vigencia</dt><dd>hasta {day(data.valid_until)}</dd>
            <dt>Versión</dt><dd>{data.version}</dd>
            <dt>{extra[0]}</dt><dd>{extra[1]}</dd>
            <dt>Huella SHA-256</dt>
            <dd className="vp-hash">
              <code>{data.sha256}</code>
              <button type="button" className="btn s" onClick={() => void copy()} aria-live="polite">{copied ? 'Copiada' : 'Copiar'}</button>
            </dd>
          </dl>
          <p className="vp-note">Compara la huella con la del PDF que recibiste: si coincide, el documento no fue modificado. Esta página no muestra hallazgos ni detalles técnicos.</p>
          {data.state === 'reemplazado' && <p className="vp-note">Hay una versión más reciente de este informe. Pida la última versión a quien lo emitió.</p>}
        </div>
      </main>
      </div>
    </div>
  )
}
