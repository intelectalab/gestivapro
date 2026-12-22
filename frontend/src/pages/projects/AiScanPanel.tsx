import { useState } from 'react'
import { Link } from 'react-router'
import { Notice } from '../../components/feedback'
import { Button, Card, Chip, Tabs } from '../../components/ui'
import { useProject } from '../../lib/projects'
import { analysisName, canDownloadRun, FindingsCard, FullCard, PdfLinks, runPdfUrl, runSummary, STATUS, type Data, type Started } from '../delivery/VerificationPage'
import { RunActions } from '../delivery/RunActions'

/**
 * S41 · Seguridad › Perfiles y escaneos › «Escaneo con IA»: el mismo análisis seguro de «Análisis con IA» (límites de gasto,
 * permisos, otras IA), lanzado desde el perfil de escaneo. Los resultados se ven completos en «Análisis con IA».
 */

type Scope = 'ciberseguridad' | 'codigo' | 'pantallas'
const SCOPES: { key: Scope; label: string }[] = [{ key: 'ciberseguridad', label: 'Ciberseguridad' }, { key: 'codigo', label: 'Código' }, { key: 'pantallas', label: 'Pantallas' }]
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '')

/** Dirección del resultado en «Análisis con IA», con la pestaña que corresponde y la corrida abierta. */
export function runLink(projectKey: string, r: Data['runs'][number]): string {
  const tab = r.kind === 'hallazgos' ? 'ciberseguridad' : r.kind === 'avance' ? 'avance' : r.scope?.focus === 'pantallas' ? 'pantallas' : 'codigo'
  return `/proyectos/${projectKey}/verificacion-ia?tab=${tab}&corrida=${r.id}`
}

export function AiScanPanel({ data, assetId, onStarted }: { data: Data | null; assetId: number; onStarted: Started }) {
  const { project } = useProject()
  const scopes = SCOPES.filter((s) => (s.key === 'ciberseguridad' ? data?.can.findings : data?.can.full))
  const [scope, setScope] = useState<Scope | null>(null)
  if (!data) return <span className="muted">Cargando…</span>
  if (scopes.length === 0) {
    return <Notice tone="info">Tu rol no lanza análisis con IA. La revisión de hallazgos la pide quien lanza escaneos y administra la seguridad; la del código y las pantallas, quien lidera el proyecto.</Notice>
  }
  const current = scopes.find((s) => s.key === scope)?.key ?? scopes[0].key

  return (
    <div className="ai-scan">
      {!data.ai.ready && <Notice tone="info">La IA del supervisor no está activa o falta aceptar su política de datos. La activa el Administrador en <Link to="/configuracion/asistente-ia">Configuración › IA</Link>.</Notice>}
      <div>
        <span className="fl">Alcance del análisis</span>
        <Tabs items={scopes} current={current} onChange={(k) => setScope(k as Scope)} />
      </div>
      {current === 'ciberseguridad' && <FindingsCard key="ciberseguridad" data={data} onStarted={onStarted} />}
      {current === 'codigo' && <FullCard key={`codigo-${assetId}`} focus="codigo" data={data} assetId={assetId} onStarted={onStarted} />}
      {current === 'pantallas' && <FullCard key={`pantallas-${assetId}`} focus="pantallas" data={data} assetId={assetId} onStarted={onStarted} />}
      <span className="muted" style={{ fontSize: 12.5 }}>Los resultados completos, con la opinión de cada IA y las decisiones, están en <Link to={`/proyectos/${project.key}/verificacion-ia`}>Análisis con IA</Link>.</span>
    </div>
  )
}

/** Los últimos análisis con IA del proyecto, junto al historial de escaneos. */
export function AiRunsCard({ data, onDone }: { data: Data; onDone: (message: string) => Promise<unknown> | void }) {
  const { project } = useProject()
  const [all, setAll] = useState(false)
  const runs = data.runs.filter((r) => r.kind !== 'avance')
  if (runs.length === 0) return null
  const shown = all ? runs : runs.slice(0, 5)
  return (
    <Card title="Análisis con IA">
      <div className="tf-table-wrap">
        <table className="t">
          <thead><tr><th>Estado</th><th>Análisis</th><th>Resultado</th><th>Pedido por</th><th /></tr></thead>
          <tbody>
            {shown.map((r) => {
              const revs = r.summary.reviewers?.length ?? 0
              return (
                <tr key={r.id}>
                  <td><Chip tone={STATUS[r.status]?.[1] ?? 'gris'}>{STATUS[r.status]?.[0] ?? r.status}</Chip></td>
                  <td>
                    <Chip tone="lila">IA · {analysisName(r)}</Chip>
                    <div className="muted" style={{ fontSize: 12 }}>{when(r.created_at)}{revs ? ` · con ${revs} ${revs === 1 ? 'otra IA' : 'otras IA'}` : ''}</div>
                  </td>
                  <td>{runSummary(r) || (r.parts_total ? `${r.parts_done} de ${r.parts_total} partes` : '—')}</td>
                  <td>{r.by ?? '—'}</td>
                  <td>
                    <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                      <Link className="btn s" to={runLink(project.key, r)}>Ver resultado</Link>
                      {canDownloadRun(r) && <PdfLinks url={runPdfUrl(project.key, r.id)} files={r.pdf_files} what={`del análisis ${r.id}`} />}
                      <RunActions run={r} can={data.can} onDone={onDone} />
                    </div>
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
      {runs.length > 5 && <div><Button small onClick={() => setAll(!all)}>{all ? 'Ver menos' : `Ver los ${runs.length}`}</Button></div>}
    </Card>
  )
}
