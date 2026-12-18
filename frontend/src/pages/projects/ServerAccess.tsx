import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router'
import { Modal, Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Chip, type ChipTone } from '../../components/ui'
import { api } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useSession } from '../../lib/session'
import { useSubmit } from '../../lib/useSubmit'

/**
 * D-SSH · Revisión de un servidor por SSH: la ventana del acceso (usuario propio, llave o contraseña, cifrado; se confirma
 * con el segundo factor o, si la persona no lo tiene, con la contraseña de su cuenta), «Probar conexión» y la huella del servidor; y la consola en vivo de cualquier escaneo del runner.
 */

export type SshInfo = {
  has: boolean; user: string | null; port: number; method: 'llave' | 'contrasena' | null
  fingerprint: string | null; confirmed_at: string | null
  pending: null | { fingerprint: string | null; key_type: string | null; connected: boolean; user: string | null; os: string | null; error: string | null; at: string; changed: boolean }
}

const STATUS: Record<string, [string, ChipTone]> = { en_cola: ['En cola', 'gris'], corriendo: ['Corriendo', 'baja'], procesando: ['Procesando', 'baja'], terminado: ['Terminado', 'ok'], fallo: ['Falló', 'crit'], cancelado: ['Cancelado', 'gris'] }
const LIVE = ['en_cola', 'corriendo', 'procesando']

type JobLog = { id: number; status: string; engines: string[]; error: string | null; log: string | null; runner: string | null; asset: { name: string } | null }

/** D-SSH-5 · Consola tipo terminal: los comandos («$ …») y lo que responden, en vivo mientras corre. Sin claves. */
export function ScanConsole({ jobId, onClose }: { jobId: number; onClose: () => void }) {
  const { project } = useProject()
  const [job, setJob] = useState<JobLog | null>(null)
  const [error, setError] = useState<string | null>(null)
  const box = useRef<HTMLPreElement>(null)
  const follow = useRef(true)

  useEffect(() => {
    let alive = true
    let timer: ReturnType<typeof setTimeout> | undefined
    const load = async () => {
      try {
        const { data } = await api.get<{ data: JobLog }>(`/proyectos/${project.key}/seguridad/escaneos/${jobId}`)
        if (!alive) return
        setJob(data.data)
        setError(null)
        if (LIVE.includes(data.data.status)) timer = setTimeout(load, 2000)
      } catch {
        if (alive) { setError('No se pudo leer la consola; se vuelve a intentar.'); timer = setTimeout(load, 4000) }
      }
    }
    void load()
    return () => { alive = false; if (timer) clearTimeout(timer) }
  }, [project.key, jobId])

  // Sigue el final mientras la persona no suba a leer.
  useEffect(() => {
    if (box.current && follow.current) box.current.scrollTop = box.current.scrollHeight
  }, [job?.log])

  const live = job ? LIVE.includes(job.status) : true
  const lines = (job?.log ?? '').split('\n').filter(Boolean)
  return (
    <Modal title={`Consola · escaneo ${jobId}${job?.asset ? ` · ${job.asset.name}` : ''}`} open onClose={onClose} footer={<Button onClick={onClose}>Cerrar</Button>}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap', fontSize: 13 }}>
        {job && <Chip tone={STATUS[job.status]?.[1] ?? 'gris'}>{STATUS[job.status]?.[0] ?? job.status}</Chip>}
        {live && <span className="muted" role="status">En vivo: se actualiza cada 2 segundos.</span>}
        {job?.runner && <span className="muted">Runner: {job.runner}</span>}
      </div>
      <pre ref={box} className="code-block scan-console" aria-label={`Consola del escaneo ${jobId}`} aria-live="polite"
        onScroll={(e) => { const el = e.currentTarget; follow.current = el.scrollHeight - el.scrollTop - el.clientHeight < 40 }}>
        {lines.length === 0 ? (job?.status === 'en_cola' ? 'Esperando que un runner tome el trabajo…' : 'Cargando…') : lines.map((line, i) => {
          const command = /^\d\d:\d\d:\d\d \$ /.test(line)
          return <div key={i} className={command ? 'sc-cmd' : /terminó con código|Error|No se pudo|tiempo máximo|CAMBIÓ/i.test(line) ? 'sc-err' : undefined}>{line}</div>
        })}
      </pre>
      {job?.error && !live && <Notice>{job.error}</Notice>}
      <Notice>{error}</Notice>
      <span className="muted" style={{ fontSize: 12.5 }}>Las claves, contraseñas y llaves nunca se muestran: salen como «••••». La consola queda guardada en el escaneo.</span>
    </Modal>
  )
}

/** D-SSH-1 a D-SSH-3 y D-SSH-7 · Acceso SSH del servidor, prueba de conexión y huella. */
export function SshModal({ asset, onClose, onDone, onConsole }: { asset: { id: number; name: string; ref: string; ssh?: SshInfo | null }; onClose: () => void; onDone: (m: string) => void; onConsole: (jobId: number) => void }) {
  const { project } = useProject()
  const { me } = useSession()
  const hasMfa = me?.user.mfa_enabled ?? false
  const proof = (value: string) => (hasMfa ? { code: value } : { account_password: value })
  const ssh = asset.ssh
  const [v, setV] = useState({ user: ssh?.user ?? 'gestivapro', port: String(ssh?.port ?? 22), method: (ssh?.method ?? 'llave') as 'llave' | 'contrasena', private_key: '', password: '', proof: '' })
  const [removeProof, setRemoveProof] = useState('')
  const form = useSubmit()
  const action = useSubmit()
  const base = `/proyectos/${project.key}/seguridad/activos/${asset.id}`
  const pending = ssh?.pending

  const save = () => void form.run(async () => {
    const body = { user: v.user, port: Number(v.port) || 22, method: v.method, ...proof(v.proof), ...(v.method === 'llave' ? { private_key: v.private_key } : { password: v.password }) }
    const m = (await api.put<{ message: string }>(`${base}/credenciales`, body)).data.message
    onDone(m)
  })
  const test = () => void action.run(async () => {
    const { data } = await api.post<{ data: { id: number }; message: string }>(`${base}/ssh/probar`)
    onConsole(data.data.id)
  })
  const confirm = () => void action.run(async () => onDone((await api.post<{ message: string }>(`${base}/ssh/huella`, { fingerprint: pending?.fingerprint })).data.message))
  const remove = () => void action.run(async () => onDone((await api.put<{ message: string }>(`${base}/credenciales`, { remove: true, ...proof(removeProof) })).data.message))

  return (
    <Modal title={`Acceso SSH · ${asset.name}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button><Button variant="primary" disabled={form.busy} onClick={save}>{form.busy ? 'Guardando…' : ssh?.has ? 'Cambiar acceso' : 'Guardar acceso'}</Button></>}>
      <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>GestivaPro entra con un usuario propio, sin privilegios, y solo corre comandos fijos: Lynis (se copia y se borra) y la lectura de la lista de paquetes. Nada se instala en el servidor. El acceso se guarda cifrado, no se vuelve a mostrar y solo lo recibe el runner mientras dura la revisión.</p>

      <details>
        <summary style={{ cursor: 'pointer', fontSize: 13.5 }}>Cómo preparar el servidor (una sola vez)</summary>
        <ol style={{ margin: '8px 0 0', paddingLeft: 18, display: 'grid', gap: 6, fontSize: 13 }}>
          <li>En tu computadora, crea una llave solo para GestivaPro: <code>ssh-keygen -t ed25519 -N "" -f gestivapro</code></li>
          <li>En el servidor, crea el usuario y autoriza la llave pública (<code>gestivapro.pub</code>):
            <pre className="code-block" style={{ marginTop: 6 }}>{`sudo useradd -m -s /bin/bash gestivapro
sudo install -d -m 700 -o gestivapro -g gestivapro /home/gestivapro/.ssh
sudo tee -a /home/gestivapro/.ssh/authorized_keys < gestivapro.pub`}</pre>
          </li>
          <li>Pega aquí la llave privada (<code>gestivapro</code>, sin .pub). No necesita sudo: la revisión corre sin privilegios.</li>
        </ol>
      </details>

      {ssh?.has ? (
        <Notice tone="ok">Acceso guardado: usuario {ssh.user}, puerto {ssh.port}, con {ssh.method === 'llave' ? 'llave' : 'contraseña'}. Para cambiarlo, escribe uno nuevo.</Notice>
      ) : null}
      <div className="grid-form">
        <TextField label="Usuario" value={v.user} onChange={(e) => setV({ ...v, user: e.target.value })} error={form.field('user')} hint="Nunca root" />
        <TextField label="Puerto" type="number" min={1} max={65535} value={v.port} onChange={(e) => setV({ ...v, port: e.target.value })} error={form.field('port')} />
        <SelectField label="Cómo entra" value={v.method} onChange={(e) => setV({ ...v, method: e.target.value as 'llave' | 'contrasena' })}>
          <option value="llave">Llave SSH (recomendada)</option><option value="contrasena">Contraseña (menos segura)</option>
        </SelectField>
      </div>
      {v.method === 'llave' ? (
        <label className="fl">Llave privada
          <textarea className="in" rows={5} spellCheck={false} autoComplete="off" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" value={v.private_key} onChange={(e) => setV({ ...v, private_key: e.target.value })} aria-invalid={form.field('private_key') ? true : undefined} style={{ fontFamily: 'ui-monospace, Consolas, monospace', fontSize: 12 }} />
          {form.field('private_key') && <span className="field-error">{form.field('private_key')}</span>}
        </label>
      ) : (
        <>
          <TextField label="Contraseña" type="password" autoComplete="new-password" value={v.password} onChange={(e) => setV({ ...v, password: e.target.value })} error={form.field('password')} />
          <Notice tone="info">Con contraseña, cualquiera que la conozca entra igual que GestivaPro. Una llave solo para GestivaPro es más segura y se quita sin afectar a nadie.</Notice>
        </>
      )}
      {hasMfa ? (
        <TextField label="Código de tu app autenticadora" inputMode="numeric" autoComplete="one-time-code" value={v.proof} onChange={(e) => setV({ ...v, proof: e.target.value })} error={form.field('code') ?? form.field('account_password')} hint="Se pide para guardar o quitar el acceso" />
      ) : (
        <>
          <TextField label="Tu contraseña de GestivaPro" type="password" autoComplete="current-password" value={v.proof} onChange={(e) => setV({ ...v, proof: e.target.value })} error={form.field('account_password') ?? form.field('code')} hint="La de tu cuenta, no la del servidor: confirma que eres tú" />
          <span className="muted" style={{ fontSize: 12.5 }}>No tienes app autenticadora, por eso se pide tu contraseña. Si quieres más seguridad, <Link to="/mi-cuenta/segundo-factor">activa el segundo factor</Link>.</span>
        </>
      )}
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>

      {ssh?.has && (
        <div className="ssh-host">
          <h3 style={{ margin: 0, fontSize: 15 }}>Huella del servidor</h3>
          {ssh.fingerprint
            ? <span style={{ fontSize: 13.5 }}>Confirmada: <code>{ssh.fingerprint}</code>. Si el servidor presenta otra, la revisión por SSH se detiene.</span>
            : <span className="muted" style={{ fontSize: 13.5 }}>Todavía no hay huella confirmada: pulsa «Probar conexión».</span>}
          {pending && (
            <div className={pending.changed ? 'ssh-pending ssh-changed' : 'ssh-pending'}>
              <b>{pending.changed ? '¡La huella cambió!' : 'Última prueba de conexión'}</b>
              <span>{pending.connected ? `Entró como ${pending.user ?? '?'}${pending.os ? ` · ${pending.os}` : ''}` : `No pudo entrar: ${pending.error ?? 'sin detalle'}`}</span>
              {pending.fingerprint && <span>Huella que presentó el servidor ({pending.key_type}): <code>{pending.fingerprint}</code></span>}
              {pending.changed && <span>Puede ser que reinstalaron el servidor o que otro equipo se hace pasar por él. Confírmala solo si sabes por qué cambió (compárala con <code>ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code> en el servidor).</span>}
              {pending.fingerprint && pending.connected && pending.fingerprint !== ssh.fingerprint && <div><Button small variant="primary" disabled={action.busy} onClick={confirm}>Confirmar esta huella</Button></div>}
            </div>
          )}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Button small disabled={action.busy} onClick={test}>Probar conexión</Button>
            {hasMfa
              ? <TextField label="Código para quitar el acceso" inputMode="numeric" value={removeProof} onChange={(e) => setRemoveProof(e.target.value)} />
              : <TextField label="Tu contraseña para quitar el acceso" type="password" autoComplete="current-password" value={removeProof} onChange={(e) => setRemoveProof(e.target.value)} />}
            <Button small disabled={action.busy || !removeProof} onClick={remove}>Quitar acceso</Button>
          </div>
          <Notice>{action.error?.message ?? null}</Notice>
        </div>
      )}
    </Modal>
  )
}
