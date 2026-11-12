import { useState } from 'react'
import { Link } from 'react-router'
import { LoadState, Modal, Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Chip } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useProject } from '../../lib/projects'
import { useApi } from '../../lib/useApi'

/**
 * S35 · ZAP con sesión iniciada (kit 1.8, SEC-21): perfil de acceso de un sitio con hasta 3 usuarios de prueba (roles
 * distintos). Las contraseñas no vuelven a mostrarse: se escriben solo para cambiarlas. Al guardar, el runner DAST prueba
 * el inicio de sesión; ZAP lo usa cuando la prueba pasa. En producción, con sesión solo se escanea en pasivo salvo que el
 * líder autorice el activo por 24 horas.
 */

type Profile = {
  enabled: boolean; method: 'form' | 'json' | 'header' | 'cookie'; login_url: string | null; login_body: string | null; logged_in_regex: string | null; logged_out_regex: string | null
  check_path: string | null; environment: 'pruebas' | 'produccion'; test_status: 'sin_probar' | 'en_prueba' | 'ok' | 'falla'; test_detail: string | null; active_reason: string | null
  exclude_paths: string[]; users: { role: string; username: string | null; has_secret: boolean }[]; tested_at: string | null; active_authorized_until: string | null
}
type Data = { profile: Profile | null; methods: Record<string, string>; can: { manage: boolean; authorize: boolean } }
type UserRow = { role: string; username: string; password: string; value: string; has_secret: boolean }

const TEST: Record<Profile['test_status'], [string, 'ok' | 'crit' | 'media' | 'gris']> = { ok: ['Inicia sesión', 'ok'], falla: ['No inicia sesión', 'crit'], en_prueba: ['Probándose en el runner', 'media'], sin_probar: ['Sin probar', 'gris'] }

export function ZapSessionModal({ assetId, assetName, onClose, onDone }: { assetId: number; assetName: string; onClose: () => void; onDone: (m: string) => void }) {
  const { project } = useProject()
  const page = useApi<Data>(`/proyectos/${project.key}/seguridad/activos/${assetId}/sesion`)
  const d = page.data
  const p = d?.profile
  const [v, setV] = useState<null | { method: Profile['method']; login_url: string; login_body: string; logged_in_regex: string; logged_out_regex: string; check_path: string; environment: Profile['environment']; exclude: string; users: UserRow[] }>(null)
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const cur = v ?? (d ? {
    method: p?.method ?? 'form', login_url: p?.login_url ?? '', login_body: p?.login_body ?? 'email={%username%}&password={%password%}', logged_in_regex: p?.logged_in_regex ?? '', logged_out_regex: p?.logged_out_regex ?? '',
    check_path: p?.check_path ?? '', environment: p?.environment ?? 'pruebas', exclude: (p?.exclude_paths ?? []).join('\n'),
    users: p?.users.length ? p.users.map((u) => ({ role: u.role, username: u.username ?? '', password: '', value: '', has_secret: u.has_secret })) : [{ role: 'cliente', username: '', password: '', value: '', has_secret: false }],
  } : null)
  const set = (patch: Partial<NonNullable<typeof cur>>) => cur && setV({ ...cur, ...patch })
  const login = cur?.method === 'form' || cur?.method === 'json'
  const can = !!d?.can.manage

  const save = async () => {
    if (!cur) return
    setError(null)
    try {
      const r = await api.put<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${assetId}/sesion`, {
        method: cur.method, login_url: login ? cur.login_url : null, login_body: login ? cur.login_body : null, logged_in_regex: cur.logged_in_regex || null, logged_out_regex: cur.logged_out_regex || null,
        check_path: cur.check_path || null, environment: cur.environment, exclude_paths: cur.exclude.split('\n').map((s) => s.trim()).filter(Boolean),
        users: cur.users.map((u) => login ? { role: u.role, username: u.username, password: u.password } : { role: u.role, value: u.value }),
      })
      onDone(r.data.message)
    } catch (e) { setError(readError(e).message) }
  }
  const post = async (url: string, body: object = {}) => {
    setError(null)
    try { onDone((await api.post<{ message: string }>(url, body)).data.message) } catch (e) { setError(readError(e).message) }
  }

  return (
    <Modal title={`Sesión de ZAP · ${assetName}`} open onClose={onClose} footer={<><Button onClick={onClose}>Cerrar</Button>{can && cur && <Button variant="primary" onClick={() => void save()}>Guardar y probar</Button>}</>}>
      {!d || !cur ? <LoadState loading={page.loading} error={page.error} /> : (
        <>
          <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Para que ZAP revise también lo que está detrás del inicio de sesión. El runner inicia sesión con cada usuario de prueba y le pasa la sesión a ZAP. No se puede automatizar un inicio de sesión con segundo factor o captcha: usa una cuenta de prueba sin ellos o una cabecera fija. <Link to="/ayuda/zap-con-sesion">Cómo funciona</Link></p>
          {p && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', fontSize: 13.5 }}>
              <Chip tone={TEST[p.test_status][1]}>{TEST[p.test_status][0]}</Chip>
              {p.test_detail && <span className="muted">{p.test_detail}</span>}
              {can && <Button small onClick={() => void post(`/proyectos/${project.key}/seguridad/activos/${assetId}/sesion/probar`)}>Probar inicio de sesión</Button>}
            </div>
          )}
          <SelectField label="Cómo se inicia sesión" disabled={!can} value={cur.method} onChange={(e) => set({ method: e.target.value as Profile['method'] })}>
            {Object.entries(d.methods).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </SelectField>
          {login && (
            <>
              <TextField label="Dirección del inicio de sesión (https)" disabled={!can} value={cur.login_url} onChange={(e) => set({ login_url: e.target.value })} placeholder="https://qa.cliente.pe/login" />
              <TextField label={cur.method === 'json' ? 'Cuerpo JSON (con {%username%} y {%password%})' : 'Cuerpo del formulario (con {%username%} y {%password%})'} disabled={!can} value={cur.login_body} onChange={(e) => set({ login_body: e.target.value })} />
            </>
          )}
          <div className="ia-grid2">
            <TextField label="Página que solo se ve con sesión" disabled={!can} value={cur.check_path} onChange={(e) => set({ check_path: e.target.value })} placeholder="/mi-cuenta" />
            <TextField label="Texto que aparece con la sesión iniciada" disabled={!can} value={cur.logged_in_regex} onChange={(e) => set({ logged_in_regex: e.target.value })} placeholder="Cerrar sesión" />
          </div>
          <TextField label="Texto que aparece al cerrar la sesión (opcional)" disabled={!can} value={cur.logged_out_regex} onChange={(e) => set({ logged_out_regex: e.target.value })} placeholder="Ingresar" />
          <label className="fl">Rutas que ZAP no debe tocar (una por línea; «cerrar sesión» se excluye solo)<textarea className="in" rows={2} disabled={!can} value={cur.exclude} onChange={(e) => set({ exclude: e.target.value })} placeholder="/admin/borrar-*" /></label>
          <div style={{ display: 'grid', gap: 6 }}>
            <b style={{ fontSize: 14 }}>Usuarios de prueba (hasta 3, con roles distintos)</b>
            {cur.users.map((u, i) => (
              <div key={i} className="ia-grid2" style={{ alignItems: 'end' }}>
                <TextField label="Rol" disabled={!can} value={u.role} onChange={(e) => set({ users: cur.users.map((x, k) => (k === i ? { ...x, role: e.target.value } : x)) })} />
                {login ? (
                  <>
                    <TextField label="Usuario" disabled={!can} autoComplete="off" value={u.username} onChange={(e) => set({ users: cur.users.map((x, k) => (k === i ? { ...x, username: e.target.value } : x)) })} />
                    <TextField label={u.has_secret ? 'Contraseña (guardada; escribe solo para cambiarla)' : 'Contraseña'} type="password" autoComplete="new-password" disabled={!can} value={u.password} onChange={(e) => set({ users: cur.users.map((x, k) => (k === i ? { ...x, password: e.target.value } : x)) })} />
                  </>
                ) : (
                  <TextField label={u.has_secret ? `${cur.method === 'cookie' ? 'Cookie' : 'Cabecera'} (guardada; escribe solo para cambiarla)` : cur.method === 'cookie' ? 'Cookie (nombre=valor)' : 'Cabecera (por ejemplo «Bearer …»)'} type="password" autoComplete="off" disabled={!can} value={u.value} onChange={(e) => set({ users: cur.users.map((x, k) => (k === i ? { ...x, value: e.target.value } : x)) })} />
                )}
                {can && cur.users.length > 1 && <Button small onClick={() => set({ users: cur.users.filter((_, k) => k !== i) })} aria-label="Quitar usuario">Quitar</Button>}
              </div>
            ))}
            {can && cur.users.length < 3 && <div><Button small onClick={() => set({ users: [...cur.users, { role: '', username: '', password: '', value: '', has_secret: false }] })}>Agregar usuario de prueba</Button></div>}
          </div>
          <SelectField label="Entorno" disabled={!can} value={cur.environment} onChange={(e) => set({ environment: e.target.value as Profile['environment'] })}>
            <option value="pruebas">Entorno de pruebas</option>
            <option value="produccion">Producción (con sesión, solo escaneo pasivo salvo autorización del líder)</option>
          </SelectField>
          {p?.environment === 'produccion' && (
            <div style={{ display: 'grid', gap: 6 }}>
              {p.active_authorized_until && new Date(p.active_authorized_until) > new Date()
                ? <Notice tone="info">Escaneo activo autorizado hasta {new Date(p.active_authorized_until).toLocaleString('es-PE')}: {p.active_reason}</Notice>
                : <span className="muted" style={{ fontSize: 13 }}>El escaneo activo con un usuario puede cambiar o borrar datos reales: necesita la autorización del líder.</span>}
              {d.can.authorize && (
                <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', flexWrap: 'wrap' }}>
                  <TextField label="Motivo para autorizar el activo por 24 horas" value={reason} onChange={(e) => setReason(e.target.value)} />
                  <Button disabled={reason.trim().length < 10} onClick={() => void post(`/proyectos/${project.key}/seguridad/activos/${assetId}/sesion/autorizar-activo`, { reason })}>Autorizar</Button>
                </div>
              )}
            </div>
          )}
          {can && p && <div><Button small onClick={async () => { if (!window.confirm('¿Quitar el perfil de acceso? ZAP vuelve a escanear sin sesión.')) return; try { onDone((await api.delete<{ message: string }>(`/proyectos/${project.key}/seguridad/activos/${assetId}/sesion`)).data.message) } catch (e) { setError(readError(e).message) } }}>Quitar el perfil de acceso</Button></div>}
          {error && <Notice>{error}</Notice>}
        </>
      )}
    </Modal>
  )
}
