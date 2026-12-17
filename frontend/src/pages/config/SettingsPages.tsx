import { useCallback, useEffect, useState, type ChangeEvent, type ReactNode } from 'react'
import { Notice } from '../../components/feedback'
import { SelectField, TextField } from '../../components/forms'
import { Button, Card } from '../../components/ui'
import { api } from '../../lib/api'
import type { Appearance } from '../../lib/appearance'
import { applyAppearance } from '../../lib/appearance'
import { notifyAppearanceChanged, useAppearance } from '../../lib/useAppearance'
import { useSubmit } from '../../lib/useSubmit'
import { HelpRespondersCard } from '../../help/QueriesPages'
import { ConfigLayout } from './ConfigLayout'
import { LogoColors } from './LogoColors'

type Settings = {
  organization: { name: string; ruc: string | null; kind: string; slug: string }
  general: { app_name: string; public_url: string | null; timezone: string }
  appearance: Appearance
  labels: { values: Record<string, string>; keys: Record<string, string> }
  modules: { values: Record<string, boolean>; names: Record<string, string> }
  access: { min_length: number; expire_days: number; max_attempts: number; lock_minutes: number; email_code: string; mfa: string }
  mail: { mode: string; host: string | null; port: number; encryption: string; username: string | null; from_address: string | null; from_name: string | null; has_password: boolean }
}

type FormProps = { data: Settings; reload: () => Promise<void> }

const KIND = { interna: 'Uso interno', saas: 'SaaS', dedicada: 'Instalación dedicada' } as Record<string, string>

/**
 * Pide la configuración y, cuando llega, arma el formulario con esos datos.
 * El formulario se monta recién con los datos, así su estado inicial sale de ellos.
 */
function WithSettings({ title, intro, form: Form }: { title: string; intro: string; form: (p: FormProps) => ReactNode }) {
  const [data, setData] = useState<Settings | null>(null)
  const reload = useCallback(async () => {
    const { data } = await api.get<{ data: Settings }>('/org/configuracion')
    setData(data.data)
  }, [])

  useEffect(() => {
    let alive = true
    api.get<{ data: Settings }>('/org/configuracion').then(({ data }) => alive && setData(data.data))
    return () => {
      alive = false
    }
  }, [])

  return (
    <ConfigLayout title={title} intro={intro}>
      {data ? <Form data={data} reload={reload} /> : <p className="muted">Cargando…</p>}
    </ConfigLayout>
  )
}

function SaveRow({ form, onSave, label = 'Guardar' }: { form: ReturnType<typeof useSubmit>; onSave: () => void; label?: string }) {
  return (
    <>
      <Notice tone="ok">{form.ok}</Notice>
      <Notice>{form.error && !Object.keys(form.error.fields).length ? form.error.message : null}</Notice>
      <Button variant="primary" disabled={form.busy} onClick={onSave}>
        {form.busy ? 'Guardando…' : label}
      </Button>
    </>
  )
}

/** Configuración · General: datos de la organización. */
export function GeneralPage() {
  return <WithSettings title="General" intro="Datos de la organización." form={GeneralFormWithResponders} />
}

/** S48 (AYU-03): debajo de los datos, quiénes responden las consultas a una persona. */
function GeneralFormWithResponders(props: FormProps) {
  return <><GeneralForm {...props} /><HelpRespondersCard /></>
}

function GeneralForm({ data }: FormProps) {
  const [v, setV] = useState({ name: data.organization.name, ruc: data.organization.ruc ?? '', app_name: data.general.app_name, public_url: data.general.public_url ?? '', timezone: data.general.timezone })
  const form = useSubmit()

  return (
    <Card title="Organización">
      <div className="grid-form">
        <TextField label="Nombre de la aplicación" value={v.app_name} onChange={(e) => setV({ ...v, app_name: e.target.value })} error={form.field('app_name')} />
        <TextField label="Organización" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} error={form.field('name')} />
        <TextField label="RUC" value={v.ruc} onChange={(e) => setV({ ...v, ruc: e.target.value.replace(/\D/g, '').slice(0, 11) })} inputMode="numeric" error={form.field('ruc')} />
        <TextField label="URL pública" value={v.public_url} onChange={(e) => setV({ ...v, public_url: e.target.value })} placeholder="https://" error={form.field('public_url')} />
        <SelectField label="Zona horaria" value={v.timezone} onChange={(e) => setV({ ...v, timezone: e.target.value })}>
          <option value="America/Lima">America/Lima</option>
          <option value="America/Bogota">America/Bogota</option>
          <option value="America/Mexico_City">America/Mexico_City</option>
          <option value="America/Santiago">America/Santiago</option>
          <option value="UTC">UTC</option>
        </SelectField>
        <TextField label="Tipo de organización" value={KIND[data.organization.kind] ?? data.organization.kind} disabled hint="Lo define la Plataforma." />
      </div>
      <SaveRow form={form} onSave={() => form.run(async () => (await api.put<{ message: string }>('/org/general', v)).data.message)} />
    </Card>
  )
}

/** Configuración · Organización y apariencia: marca, ingreso, etiquetas y módulos. */
export function AppearancePage() {
  return <WithSettings title="Organización y apariencia" intro="Logo, colores, tema, pantalla de ingreso, pie de página, nombres del menú y módulos." form={AppearanceForm} />
}

function AppearanceForm({ data, reload }: FormProps) {
  const current = useAppearance()
  const a = data.appearance
  const [v, setV] = useState({ display_name: a.display_name, primary: a.primary, accent: a.accent, theme: a.theme, login_title: a.login_title, login_text: a.login_text ?? '', footer: a.footer ?? '' })
  const [labels, setLabels] = useState<Record<string, string>>(data.labels.values)
  const [modules, setModules] = useState<Record<string, boolean>>(data.modules.values)
  const look = useSubmit()
  const image = useSubmit()
  const lab = useSubmit()
  const mods = useSubmit()
  // Logo recién elegido: de él salen los colores sugeridos (R-3).
  const [logoFile, setLogoFile] = useState<File | null>(null)

  const preview = (patch: Partial<typeof v>) => {
    const next = { ...v, ...patch }
    setV(next)
    applyAppearance({ ...current, primary: next.primary, accent: next.accent, display_name: next.display_name })
  }

  const upload = (kind: 'logo' | 'favicon' | 'fondo', file: File | undefined) =>
    file &&
    image.run(async () => {
      const body = new FormData()
      body.append('file', file)
      const { data } = await api.post<{ message: string }>(`/org/imagen/${kind}`, body)
      if (kind === 'logo') setLogoFile(file)
      notifyAppearanceChanged()
      await reload()
      return data.message
    })

  return (
    <>
      <Card title="Apariencia">
        <div className="grid-form">
          <TextField label="Nombre visible" value={v.display_name} onChange={(e) => preview({ display_name: e.target.value })} error={look.field('display_name')} />
          <TextField label="Color principal" type="color" value={v.primary} onChange={(e) => preview({ primary: e.target.value })} error={look.field('primary')} />
          <TextField label="Color de acento" type="color" value={v.accent} onChange={(e) => preview({ accent: e.target.value })} error={look.field('accent')} />
          <SelectField label="Tema por defecto" value={v.theme} onChange={(e) => setV({ ...v, theme: e.target.value })}>
            <option value="claro">Claro</option>
            <option value="oscuro">Oscuro</option>
            <option value="auto">Automático (el del equipo de cada persona)</option>
          </SelectField>
          <TextField label="Título de la pantalla de ingreso" value={v.login_title} onChange={(e) => setV({ ...v, login_title: e.target.value })} error={look.field('login_title')} />
          <TextField label="Texto de la pantalla de ingreso" value={v.login_text} onChange={(e) => setV({ ...v, login_text: e.target.value })} error={look.field('login_text')} />
          <TextField label="Pie de página" value={v.footer} onChange={(e) => setV({ ...v, footer: e.target.value })} placeholder="Dirección, RUC, teléfono…" error={look.field('footer')} />
        </div>
        <LogoColors logoUrl={data.appearance.logo_url} file={logoFile} primary={v.primary} accent={v.accent} onUse={(primary, accent) => preview({ primary, accent })} />
        <SaveRow form={look} onSave={() => look.run(async () => { const { data } = await api.put<{ message: string }>('/org/apariencia', v); notifyAppearanceChanged(); return data.message })} />
      </Card>

      <Card title="Logo, favicon y fondo del ingreso">
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>
          PNG, JPG o WEBP. Logo y favicon hasta 1 MB; el fondo de la pantalla de ingreso hasta 2 MB y 3000 × 3000 píxeles (se oscurece para que el texto se lea).
        </p>
        <div className="grid-form">
          {(['logo', 'favicon', 'fondo'] as const).map((kind) => {
            const url = kind === 'logo' ? data.appearance.logo_url : kind === 'favicon' ? data.appearance.favicon_url : data.appearance.login_background_url
            const label = kind === 'logo' ? 'Logo' : kind === 'favicon' ? 'Favicon (ícono de la pestaña)' : 'Fondo de la pantalla de ingreso'
            return (
              <div key={kind} className="fl">
                {label}
                {url ? (
                  kind === 'fondo' ? (
                    <span aria-label="Vista previa del fondo" style={{ display: 'block', width: 180, height: 90, borderRadius: 8, border: '1px solid var(--border)', backgroundSize: 'cover', backgroundPosition: 'center', backgroundImage: `linear-gradient(160deg, rgba(10,30,60,.82), rgba(6,20,40,.9)), url(${url})` }} />
                  ) : (
                    <img src={url} alt="" style={{ maxWidth: 120, maxHeight: 60, objectFit: 'contain', background: '#fff', borderRadius: 8, border: '1px solid var(--border)' }} />
                  )
                ) : <span className="muted" style={{ fontWeight: 400 }}>Sin imagen</span>}
                <span className="btn s file-btn">
                  {url ? 'Cambiar imagen' : 'Subir imagen'}
                  <input type="file" accept="image/png,image/jpeg,image/webp" aria-label={kind === 'logo' ? 'Subir logo' : kind === 'favicon' ? 'Subir favicon' : 'Subir fondo del ingreso'} onChange={(e) => void upload(kind, e.target.files?.[0])} />
                </span>
                {url && (
                  <Button small onClick={() => image.run(async () => { await api.delete(`/org/imagen/${kind}`); notifyAppearanceChanged(); await reload(); return 'Imagen quitada.' })}>
                    Quitar
                  </Button>
                )}
              </div>
            )
          })}
        </div>
        <Notice tone="ok">{image.ok}</Notice>
        <Notice>{image.error?.message}</Notice>
      </Card>

      <Card title="Etiquetas">
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>
          Cambia cómo se llaman los menús en tu organización. Vacío = el nombre de fábrica.
        </p>
        <div className="grid-form">
          {Object.entries(data.labels.keys).map(([key, def]) => (
            <TextField key={key} label={def} value={labels[key] ?? ''} placeholder={def} maxLength={40} onChange={(e) => setLabels({ ...labels, [key]: e.target.value })} />
          ))}
        </div>
        <SaveRow form={lab} onSave={() => lab.run(async () => { const { data } = await api.put<{ message: string }>('/org/etiquetas', { labels }); notifyAppearanceChanged(); return data.message })} />
      </Card>

      <Card title="Módulos">
        <p className="muted" style={{ margin: 0, fontSize: 13 }}>
          Apaga lo que tu organización no usa. Al apagar un módulo, sus datos se conservan.
        </p>
        {Object.entries(data.modules.names).map(([key, name]) => (
          <label key={key} className="check">
            <input type="checkbox" checked={modules[key] ?? false} onChange={(e) => setModules({ ...modules, [key]: e.target.checked })} /> {name}
          </label>
        ))}
        <SaveRow form={mods} onSave={() => mods.run(async () => { const { data } = await api.put<{ message: string }>('/org/modulos', { modules }); notifyAppearanceChanged(); return data.message })} />
      </Card>
    </>
  )
}

/** Configuración · Seguridad de acceso. */
export function AccessPage() {
  return <WithSettings title="Seguridad de acceso" intro="Contraseñas, bloqueo por intentos y verificación en dos pasos." form={AccessForm} />
}

function AccessForm({ data }: FormProps) {
  const [v, setV] = useState<Settings['access']>(data.access)
  const form = useSubmit()
  const num = (k: keyof Settings['access']) => (e: ChangeEvent<HTMLInputElement>) => setV({ ...v, [k]: Number(e.target.value) })

  return (
    <Card title="Política">
      <div className="grid-form">
        <TextField label="Largo mínimo de contraseña" type="number" min={12} max={64} value={v.min_length} onChange={num('min_length')} error={form.field('min_length')} hint="Mínimo 12." />
        <TextField label="Vencimiento (días)" type="number" min={0} max={365} value={v.expire_days} onChange={num('expire_days')} error={form.field('expire_days')} hint="0 = no vence (lo recomendado)." />
        <TextField label="Intentos antes de bloquear" type="number" min={3} max={10} value={v.max_attempts} onChange={num('max_attempts')} error={form.field('max_attempts')} />
        <TextField label="Minutos de bloqueo" type="number" min={5} max={1440} value={v.lock_minutes} onChange={num('lock_minutes')} error={form.field('lock_minutes')} />
        <SelectField label="Código por correo al ingresar" value={v.email_code} onChange={(e) => setV({ ...v, email_code: e.target.value })}>
          <option value="off">Desactivado</option>
          <option value="always">Siempre</option>
          <option value="on_failure">Si falla el ingreso</option>
        </SelectField>
        <SelectField label="App autenticadora (2FA)" value={v.mfa} onChange={(e) => setV({ ...v, mfa: e.target.value })}>
          <option value="optional">Opcional</option>
          <option value="admins">Obligatoria para administradores</option>
          <option value="all">Obligatoria para todos</option>
        </SelectField>
      </div>
      <p className="muted" style={{ margin: 0, fontSize: 13 }}>
        El superadministrador siempre usa segundo factor. Si alguien pertenece a varias organizaciones, se aplica la regla más estricta.
      </p>
      <SaveRow form={form} onSave={() => form.run(async () => (await api.put<{ message: string }>('/org/acceso', v)).data.message)} />
    </Card>
  )
}

/** Configuración · Correo (SMTP). */
export function MailPage() {
  return <WithSettings title="Correo (SMTP)" intro="Servidor de correo para avisos e invitaciones." form={MailForm} />
}

function MailForm({ data }: FormProps) {
  const m = data.mail
  const [v, setV] = useState({ mode: m.mode, host: m.host ?? '', port: m.port, encryption: m.encryption, username: m.username ?? '', password: '', from_address: m.from_address ?? '', from_name: m.from_name ?? '' })
  const [hasPassword, setHasPassword] = useState(m.has_password)
  const form = useSubmit()
  const test = useSubmit()
  const smtp = v.mode === 'smtp'

  return (
    <Card title="Servidor">
      <SelectField label="Envío" value={v.mode} onChange={(e) => setV({ ...v, mode: e.target.value })}>
        <option value="platform">Correo de la plataforma (recomendado)</option>
        <option value="smtp">Servidor SMTP propio</option>
        <option value="log">Solo registrar (no envía)</option>
      </SelectField>
      <p className="muted" style={{ margin: '4px 0 8px', fontSize: 13 }}>
        {v.mode === 'platform' && 'Los correos salen desde la dirección de la plataforma con el nombre de tu organización. No hay que configurar nada.'}
        {smtp && 'Los correos salen desde tu propio servidor y dominio. Usa «Enviar correo de prueba» antes de guardar.'}
        {v.mode === 'log' && 'No se envía ningún correo: quedan solo en el registro del servidor. Sirve para pruebas; nadie recibe invitaciones ni avisos.'}
      </p>
      {smtp && (
        <div className="grid-form">
          <TextField label="Servidor" value={v.host} onChange={(e) => setV({ ...v, host: e.target.value })} placeholder="smtp.tuempresa.com" error={form.field('host') ?? test.field('host')} />
          <SelectField label="Puerto" value={String(v.port)} onChange={(e) => setV({ ...v, port: Number(e.target.value) })}>
            {[587, 465, 25, 2525].map((p) => <option key={p} value={p}>{p}</option>)}
          </SelectField>
          <SelectField label="Cifrado" value={v.encryption} onChange={(e) => setV({ ...v, encryption: e.target.value })}>
            <option value="tls">TLS</option>
            <option value="ssl">SSL</option>
            <option value="none">Ninguno</option>
          </SelectField>
          <TextField label="Usuario" value={v.username} onChange={(e) => setV({ ...v, username: e.target.value })} autoComplete="off" />
          <TextField label="Contraseña" type="password" value={v.password} onChange={(e) => setV({ ...v, password: e.target.value })} autoComplete="new-password" placeholder={hasPassword ? '•••••••• (guardada)' : ''} hint={hasPassword ? 'Déjala vacía para conservar la guardada. No se vuelve a mostrar.' : undefined} />
          <TextField label="Remitente (correo)" value={v.from_address} onChange={(e) => setV({ ...v, from_address: e.target.value })} error={form.field('from_address')} />
          <TextField label="Remitente (nombre)" value={v.from_name} onChange={(e) => setV({ ...v, from_name: e.target.value })} />
        </div>
      )}
      <Notice tone="ok">{test.ok}</Notice>
      <Notice>{test.error?.message}</Notice>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
        <SaveRow form={form} onSave={() => form.run(async () => { const { data } = await api.put<{ message: string }>('/org/correo', v); if (v.password) setHasPassword(true); setV({ ...v, password: '' }); return data.message })} />
        <Button disabled={test.busy} onClick={() => test.run(async () => (await api.post<{ message: string }>('/org/correo/prueba', v)).data.message)}>
          Enviar correo de prueba
        </Button>
      </div>
    </Card>
  )
}
