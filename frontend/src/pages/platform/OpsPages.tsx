import { useState } from 'react'
import { isAxiosError } from 'axios'
import { Modal, Notice, Toast } from '../../components/feedback'
import { TextField } from '../../components/forms'
import { Button, Card, Chip, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { when } from '../../lib/projects'
import { useApi } from '../../lib/useApi'
import { PlatformLayout } from './PlatformPages'

/**
 * Plataforma › Copias de seguridad (S5 · F3 y F4): copias cifradas diarias y manuales, prueba de
 * restauración semanal, estado de salud y errores recientes. Restaurar es solo por consola.
 */

type Backup = { id: number; created_at: string; bytes: number; origin: 'automatica' | 'manual'; weekly: boolean; note: string | null; status: 'ok' | 'fallo'; error: string | null; by: string | null; restore: { at: string; ok: boolean; detail: string } | null }
type Check = { key: string; label: string; ok: boolean; detail: string }
type ErrorRow = { id: number; reference: string; class: string; message: string; file: string | null; line: number | null; count: number; first_at: string; last_at: string }
type OpsData = { backups: Backup[]; health: Check[]; errors: ErrorRow[]; keep: { daily: number; weekly: number; manual: number }; key?: { signing_separate: boolean; rotated_at: string | null; values: { current: number; previous: number; unreadable: number }; previous_keys: number }; audit_chain?: { at: string; chains: number; rows: number; broken: { chain: string; broken_at: number; reason: string }[] } | null }

function size(bytes: number): string {
  if (bytes >= 1073741824) return `${(bytes / 1073741824).toFixed(1)} GB`
  if (bytes >= 1048576) return `${Math.round(bytes / 1048576)} MB`
  return `${Math.max(1, Math.round(bytes / 1024))} KB`
}

function backupDate(iso: string): string {
  const d = new Date(iso)
  const today = new Date()
  const yesterday = new Date(today.getTime() - 86400000)
  const hour = d.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit', hour12: false })
  if (d.toDateString() === today.toDateString()) return `Hoy ${hour}`
  if (d.toDateString() === yesterday.toDateString()) return `Ayer ${hour}`
  return `${d.toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' })} ${hour}`
}

/** Lee el mensaje de error aunque la respuesta se pidió como archivo. */
async function blobError(e: unknown): Promise<string> {
  if (isAxiosError(e) && e.response?.data instanceof Blob) {
    try {
      return (JSON.parse(await e.response.data.text()) as { message?: string }).message ?? readError(e).message
    } catch {
      return readError(e).message
    }
  }
  return readError(e).message
}

function DownloadModal({ backup, onClose, onDone }: { backup: Backup | null; onClose: () => void; onDone: (msg: string) => void }) {
  const [code, setCode] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const close = () => {
    setCode('')
    setError(null)
    onClose()
  }
  const download = async () => {
    if (!backup) return
    setBusy(true)
    setError(null)
    try {
      const res = await api.post<Blob>(`/plataforma/copias/${backup.id}/descargar`, { code }, { responseType: 'blob' })
      const name = /filename="?([^";]+)"?/.exec(String(res.headers['content-disposition'] ?? ''))?.[1] ?? `gestivapro-${backup.id}.tfabak`
      const a = document.createElement('a')
      a.href = URL.createObjectURL(res.data)
      a.download = name
      a.click()
      URL.revokeObjectURL(a.href)
      close()
      onDone('Copia descargada. Guárdala fuera del servidor: está cifrada y se restaura con php artisan tfa:backup-restore --file=…')
    } catch (e) {
      setError(await blobError(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title="Descargar copia" open={!!backup} onClose={close} footer={<><Button onClick={close}>Cancelar</Button><Button variant="primary" disabled={busy || code.length < 6} onClick={() => void download()}>Descargar</Button></>}>
      <p className="muted" style={{ marginTop: 0, fontSize: 14 }}>
        La copia de {backup ? backupDate(backup.created_at) : ''} trae los datos de todas las organizaciones. Por eso se pide el código de tu app autenticadora y la descarga queda en la bitácora.
      </p>
      <TextField label="Código de 6 dígitos" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))} inputMode="numeric" autoComplete="one-time-code" maxLength={6} autoFocus error={error ?? undefined} />
    </Modal>
  )
}

/** Plataforma › Copias de seguridad (superadministrador). */
export function BackupsPage() {
  const { data, reload } = useApi<OpsData>('/plataforma/copias')
  const [toast, setToast] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [download, setDownload] = useState<Backup | null>(null)

  const create = async () => {
    setBusy(true)
    try {
      setToast((await api.post<{ message: string }>('/plataforma/copias', { note: note.trim() || null })).data.message)
      setCreating(false)
      setNote('')
    } catch (e) {
      setToast(readError(e).message)
    } finally {
      setBusy(false)
      await reload()
    }
  }

  const columns: Column<Backup>[] = [
    { key: 'f', title: 'Fecha', render: (b) => <><b>{backupDate(b.created_at)}</b>{b.note && <div className="muted" style={{ fontSize: 12 }}>{b.note}</div>}</> },
    { key: 's', title: 'Tamaño', render: (b) => (b.status === 'ok' ? size(b.bytes) : '—') },
    { key: 'o', title: 'Origen', render: (b) => <>{b.origin === 'automatica' ? (b.weekly ? 'Automática · semanal' : 'Automática') : `Manual${b.by ? ` · ${b.by}` : ''}`}</> },
    {
      key: 'r',
      title: 'Restauración',
      render: (b) =>
        b.status === 'fallo' ? <><Chip tone="crit">La copia falló</Chip><div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{b.error}</div></>
        : b.restore ? <><Chip tone={b.restore.ok ? 'ok' : 'crit'}>{b.restore.ok ? 'Probada' : 'Falló la prueba'}</Chip><div className="muted" style={{ fontSize: 12 }}>{backupDate(b.restore.at)}</div></>
        : <span className="muted">Sin probar</span>,
    },
    { key: 'd', title: '', render: (b) => b.status === 'ok' && <Button small onClick={() => setDownload(b)}>Descargar</Button> },
  ]

  const failing = data?.health.filter((c) => !c.ok) ?? []

  return (
    <PlatformLayout
      title="Copias de seguridad"
      intro="Copias automáticas diarias y restauración. Cada copia se cifra y se guarda fuera de la carpeta pública; cada semana se prueba restaurar la última en una base aparte."
      actions={<Button variant="accent" onClick={() => setCreating(!creating)}>+ Crear copia</Button>}
    >
      {creating && (
        <Card title="Crear copia">
          <div className="grid-form">
            <TextField label="Nota (opcional)" placeholder="Antes de actualizar" value={note} maxLength={200} onChange={(e) => setNote(e.target.value)} />
          </div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <Button variant="primary" disabled={busy} onClick={() => void create()}>{busy ? 'Creando…' : 'Crear copia ahora'}</Button>
            <Button onClick={() => setCreating(false)}>Cancelar</Button>
          </div>
        </Card>
      )}

      <Card title="Estado del sistema">
        {data && (failing.length === 0
          ? <Notice tone="ok">Todo funciona. Si algo falla, se avisa por correo a los superadministradores una sola vez por incidente.</Notice>
          : <Notice tone="error">{failing.length === 1 ? 'Hay un problema' : `Hay ${failing.length} problemas`}: se avisó por correo a los superadministradores.</Notice>)}
        <ul style={{ listStyle: 'none', margin: 0, padding: 0, display: 'grid', gap: 8 }}>
          {(data?.health ?? []).map((c) => (
            <li key={c.key} style={{ display: 'flex', gap: 10, alignItems: 'baseline', fontSize: 14 }}>
              <Chip tone={c.ok ? 'ok' : 'crit'}>{c.ok ? 'Bien' : 'Falla'}</Chip>
              <span><b>{c.label}</b> <span className="muted">{c.detail}</span></span>
            </li>
          ))}
        </ul>
      </Card>

      {data?.key && (
        <Card title="Clave de cifrado">
          <ul style={{ listStyle: 'none', margin: 0, padding: 0, display: 'grid', gap: 8, fontSize: 14 }}>
            <li><Chip tone={data.key.signing_separate ? 'ok' : 'media'}>{data.key.signing_separate ? 'Separada' : 'Sin separar'}</Chip> Las firmas (despliegues, códigos de recuperación, formularios) {data.key.signing_separate ? 'usan su propia clave: rotar la de cifrado no las cambia.' : 'todavía usan la clave de cifrado. La primera rotación las separa sola.'}</li>
            <li><Chip tone={data.key.values.previous === 0 && data.key.values.unreadable === 0 ? 'ok' : 'crit'}>{data.key.values.current} con la clave actual</Chip> {data.key.values.previous > 0 && <>{data.key.values.previous} pendientes de re-cifrar · </>}{data.key.values.unreadable > 0 && <b>{data.key.values.unreadable} que no se pueden leer · </b>}Última rotación: {data.key.rotated_at ? backupDate(data.key.rotated_at) : 'nunca'}{data.key.previous_keys > 0 ? ` · ${data.key.previous_keys} clave(s) anterior(es) guardadas` : ''}</li>
            {data.audit_chain && <li><Chip tone={data.audit_chain.broken.length ? 'crit' : 'ok'}>{data.audit_chain.broken.length ? 'Bitácora alterada' : 'Bitácora intacta'}</Chip> {data.audit_chain.chains} cadenas y {data.audit_chain.rows} registros revisados el {backupDate(data.audit_chain.at)}</li>}
          </ul>
          <p className="muted" style={{ margin: 0, fontSize: 13 }}>La rotación se hace desde la consola del servidor, con una copia del <code>.env</code> guardada antes: <code>php artisan tfa:key-rotate</code>. Re-cifra todo con la clave nueva y deja la anterior para que nada se pierda. Después guarda la clave nueva fuera del servidor.</p>
        </Card>
      )}

      <Card title="Copias">
        <Table columns={columns} rows={data?.backups ?? []} rowKey={(b) => b.id} empty={data ? 'Todavía no hay copias. La automática corre todos los días a las 02:00.' : 'Cargando…'} />
        {data && (
          <p className="muted" style={{ margin: '10px 0 0', fontSize: 13 }}>
            Se guardan las automáticas de los últimos {data.keep.daily} días, {data.keep.weekly} semanales y las {data.keep.manual} manuales más recientes. Restaurar se hace solo desde la consola del servidor: <code>php artisan tfa:backup-restore</code>.
          </p>
        )}
      </Card>

      <Card title="Errores recientes">
        <Table
          columns={[
            { key: 'm', title: 'Error', render: (e: ErrorRow) => <><b style={{ overflowWrap: 'anywhere' }}>{e.message}</b><div className="muted" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{e.reference} · {e.class.split('\\').pop()}{e.file ? ` · ${e.file}:${e.line}` : ''}</div></> },
            { key: 'c', title: 'Veces', render: (e: ErrorRow) => e.count },
            { key: 'l', title: 'Última vez', render: (e: ErrorRow) => when(e.last_at) },
          ]}
          rows={data?.errors ?? []}
          rowKey={(e) => e.id}
          empty={data ? 'Sin errores registrados.' : 'Cargando…'}
        />
      </Card>

      <DownloadModal backup={download} onClose={() => setDownload(null)} onDone={setToast} />
      <Toast message={toast} onDone={() => setToast(null)} />
    </PlatformLayout>
  )
}
