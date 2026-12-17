import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Toast } from '../../components/feedback'
import { Markdown } from '../../components/Markdown'
import { Button, Card, Chip, EmptyState, Tabs } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { CATEGORY_TONE, dateTime, PRIORITIES, useProject, type IssueDetail, type SprintInfo } from '../../lib/projects'
import { NewIssueModal } from './NewIssueModal'
import { ProjectShell } from './ProjectRoute'
import { CustomFieldInput, KitTag } from './shared'
import { IssueFiles } from '../collab/CollabPages'
import { IssueDependencies, IssueTime } from './IssuePlanning'
import { FollowButton, MentionTextarea } from '../automation/Mentions'
import { fieldsFor, notifyIssuesChanged, useMembers } from './projectHooks'

/** Proyecto · Incidencia: ficha completa. */
export function IssuePage() {
  const { project, can } = useProject()
  const { number = '' } = useParams()
  const navigate = useNavigate()
  const members = useMembers(project.key)
  const [issue, setIssue] = useState<IssueDetail | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [sprints, setSprints] = useState<SprintInfo[]>([])
  const [tab, setTab] = useState('comentarios')
  const [editingDesc, setEditingDesc] = useState(false)
  const [desc, setDesc] = useState('')
  const [comment, setComment] = useState('')
  const [newCriterion, setNewCriterion] = useState('')
  const [subtask, setSubtask] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const { data } = await api.get<{ data: IssueDetail }>(`/proyectos/${project.key}/incidencias/${number}`)
      setIssue(data.data)
      setError(null)
    } catch (e) {
      setError(readError(e).message)
    }
  }, [project.key, number])

  useEffect(() => {
    let alive = true
    api.get<{ data: IssueDetail }>(`/proyectos/${project.key}/incidencias/${number}`).then(({ data }) => alive && setIssue(data.data)).catch((e) => alive && setError(readError(e).message))
    if (project.methodology === 'scrum') {
      api.get<{ data: { sprints: SprintInfo[] } }>(`/proyectos/${project.key}/incidencias`, { params: { sprint: -1 } }).then(({ data }) => alive && setSprints(data.data.sprints))
    }
    return () => {
      alive = false
    }
  }, [project.key, number, project.methodology])

  const save = async (patch: Record<string, unknown>, message = 'Guardado.') => {
    try {
      await api.patch(`/proyectos/${project.key}/incidencias/${number}`, patch)
      await load()
      notifyIssuesChanged()
      setToast(message)
      return true
    } catch (e) {
      setToast(readError(e).message)
      await load()
      return false
    }
  }

  if (error) {
    return (
      <ProjectShell title="Incidencia">
        <EmptyState title={error}><Link className="btn" to={`/proyectos/${project.key}/lista`}>Ver todas las incidencias</Link></EmptyState>
      </ProjectShell>
    )
  }
  if (!issue) return <ProjectShell title="Incidencia"><p className="muted">Cargando…</p></ProjectShell>

  const edit = issue.can_edit
  const flow = edit || can('approve')
  const state = project.states.find((s) => s.id === issue.status_id)
  const type = project.types.find((t) => t.id === issue.type?.id)
  const fields = fieldsFor(project.fields, type)

  return (
    <ProjectShell title={`${issue.key} · ${issue.title}`}>
      <p className="muted" style={{ margin: 0, fontSize: 14 }}>
        <Link to={`/proyectos/${project.key}/lista`}>Incidencias</Link> › Ficha de la incidencia{issue.parent && <> · subtarea de <Link to={`/proyectos/${project.key}/incidencias/${issue.parent.number}`}>{issue.parent.key}</Link></>}
      </p>
      {issue.kit_code && (
        <p style={{ margin: 0, fontSize: 14, display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          Historia del kit <KitTag issue={issue} />
          {issue.kit_status === 'retirada' && <span className="muted">Ya no viene en el kit; se conserva con todo su trabajo y no cuenta en el avance.</span>}
          {issue.kit_needs_review && <span className="muted">Sus criterios cambiaron en la última versión del kit: una persona debe volver a verificarla.</span>}
        </p>
      )}
      <div className="issue-grid">
        <div style={{ display: 'flex', flexDirection: 'column', gap: 20, minWidth: 0 }}>
          <Card title="Descripción">
            {edit && (
              <input className="in" aria-label="Título" defaultValue={issue.title} key={issue.title} maxLength={200} onBlur={(e) => e.target.value.trim() !== issue.title && e.target.value.trim().length >= 2 && void save({ title: e.target.value.trim() })} />
            )}
            {editingDesc ? (
              <>
                <textarea className="in" rows={8} value={desc} onChange={(e) => setDesc(e.target.value)} aria-label="Descripción" />
                <div style={{ display: 'flex', gap: 8 }}>
                  <Button variant="primary" small onClick={async () => (await save({ description: desc })) && setEditingDesc(false)}>Guardar</Button>
                  <Button small onClick={() => setEditingDesc(false)}>Cancelar</Button>
                </div>
              </>
            ) : (
              <>
                <Markdown text={issue.description} />
                {edit && <div><Button small onClick={() => { setDesc(issue.description ?? ''); setEditingDesc(true) }}>Editar descripción</Button></div>}
              </>
            )}
            <h3 style={{ fontSize: 14, marginTop: 6 }}>Criterios de aceptación {project.require_acceptance && <span className="muted" style={{ fontWeight: 400, fontSize: 12.5 }}>(obligatorios para cerrar)</span>}</h3>
            {issue.acceptance_criteria.length === 0 && <p className="muted" style={{ margin: 0, fontSize: 13.5 }}>Sin criterios.</p>}
            {issue.acceptance_criteria.map((c, idx) => (
              <label key={idx} className="check">
                <input type="checkbox" checked={c.done} disabled={!flow} onChange={(e) => void save({ acceptance_criteria: issue.acceptance_criteria.map((x, j) => (j === idx ? { ...x, done: e.target.checked } : x)) })} />
                <span style={{ textDecoration: c.done ? 'line-through' : undefined }}>{c.text}</span>
              </label>
            ))}
            {edit && (
              <form style={{ display: 'flex', gap: 8 }} onSubmit={(e) => { e.preventDefault(); if (newCriterion.trim()) void save({ acceptance_criteria: [...issue.acceptance_criteria, { text: newCriterion.trim(), done: false }] }).then((ok) => ok && setNewCriterion('')) }}>
                <input className="in" style={{ flex: 1 }} placeholder="Agregar un criterio…" aria-label="Nuevo criterio de aceptación" value={newCriterion} onChange={(e) => setNewCriterion(e.target.value)} maxLength={300} />
                <Button small type="submit">Agregar</Button>
              </form>
            )}
          </Card>

          <Card>
            <Tabs
              items={[
                { key: 'comentarios', label: `Comentarios (${issue.comments.length})` },
                { key: 'subtareas', label: `Subtareas (${issue.subtasks.length})` },
                { key: 'tiempo', label: 'Tiempo' },
                { key: 'actividad', label: 'Actividad' },
              ]}
              current={tab}
              onChange={setTab}
            />
            {tab === 'comentarios' && (
              <>
                {issue.comments.map((c) => (
                  <div key={c.id} style={{ borderBottom: '1px solid var(--line)', paddingBottom: 10 }}>
                    <div style={{ fontSize: 12.5, display: 'flex', gap: 8 }}>
                      <b>{c.user ?? 'Persona eliminada'}</b>
                      <span className="muted">· {dateTime(c.at)}{c.edited ? ' · editado' : ''}</span>
                      <span style={{ flex: 1 }} />
                      {c.mine && <button type="button" className="tb" style={{ padding: 0, fontSize: 12 }} onClick={async () => { await api.delete(`/proyectos/${project.key}/incidencias/${number}/comentarios/${c.id}`); await load() }}>Borrar</button>}
                    </div>
                    <Markdown text={c.body} />
                  </div>
                ))}
                {can('comment') ? (
                  <form style={{ display: 'flex', flexDirection: 'column', gap: 8 }} onSubmit={async (e) => { e.preventDefault(); if (!comment.trim()) return; try { await api.post(`/proyectos/${project.key}/incidencias/${number}/comentarios`, { body: comment }); setComment(''); await load() } catch (err) { setToast(readError(err).message) } }}>
                    <MentionTextarea value={comment} onChange={setComment} people={issue.mentionable ?? []} />
                    <div><Button variant="primary" small type="submit" disabled={!comment.trim()}>Comentar</Button></div>
                  </form>
                ) : (
                  <p className="muted" style={{ margin: 0, fontSize: 13 }}>Tu rol no permite comentar en este proyecto.</p>
                )}
              </>
            )}
            {tab === 'subtareas' && (
              <>
                <div className="t-wrap">
                  <table className="t">
                    <thead><tr><th>Clave</th><th>Título</th><th>Estado</th><th>Responsable</th></tr></thead>
                    <tbody>
                      {issue.subtasks.map((s) => (
                        <tr key={s.number} className={s.done ? 'done' : undefined}>
                          <td><Link to={`/proyectos/${project.key}/incidencias/${s.number}`}>{s.key}</Link></td>
                          <td className="tt">{s.title}</td>
                          <td>{s.status}</td>
                          <td>{s.assignee ?? '—'}</td>
                        </tr>
                      ))}
                      {issue.subtasks.length === 0 && <tr><td colSpan={4} className="muted">Sin subtareas.</td></tr>}
                    </tbody>
                  </table>
                </div>
                {can('create') && !issue.parent && <div><Button small onClick={() => setSubtask(true)}>+ Subtarea</Button></div>}
              </>
            )}
            {tab === 'tiempo' && <IssueTime issue={issue} onChanged={async (m) => { setToast(m); await load() }} />}
            {tab === 'actividad' && (
              <div className="t-wrap">
                <table className="t">
                  <thead><tr><th>Cuándo</th><th>Quién</th><th>Cambio</th></tr></thead>
                  <tbody>{issue.activity.map((a, k) => <tr key={k}><td>{dateTime(a.at)}</td><td>{a.user}</td><td>{a.summary}</td></tr>)}</tbody>
                </table>
              </div>
            )}
          </Card>
        </div>

        <div style={{ display: 'flex', flexDirection: 'column', gap: 20, minWidth: 0 }}>
        <Card title="Detalles">
          <table className="t details">
            <tbody>
              <tr>
                <td>Estado</td>
                <td>
                  {flow ? (
                    <select className="in" aria-label="Estado" value={issue.status_id} onChange={(e) => void save({ status_id: Number(e.target.value) }, 'Estado cambiado.')}>
                      {project.states.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                  ) : state && <Chip tone={CATEGORY_TONE[state.category]}>{state.name}</Chip>}
                </td>
              </tr>
              <tr>
                <td>Tipo</td>
                <td>{edit ? <select className="in" aria-label="Tipo" value={issue.type?.id} onChange={(e) => void save({ type_id: Number(e.target.value) })}>{project.types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}</select> : issue.type?.name}</td>
              </tr>
              <tr>
                <td>Prioridad</td>
                <td>{edit ? <select className="in" aria-label="Prioridad" value={issue.priority} onChange={(e) => void save({ priority: e.target.value })}>{PRIORITIES.map((p) => <option key={p.key} value={p.key}>{p.label}</option>)}</select> : PRIORITIES.find((p) => p.key === issue.priority)?.label}</td>
              </tr>
              <tr>
                <td>Responsable</td>
                <td>{edit ? <select className="in" aria-label="Responsable" value={issue.assignee?.id ?? ''} onChange={(e) => void save({ assignee_id: e.target.value ? Number(e.target.value) : null })}><option value="">Sin asignar</option>{members.map((m) => <option key={m.user_id} value={m.user_id}>{m.name}</option>)}</select> : (issue.assignee?.name ?? '—')}</td>
              </tr>
              {project.methodology === 'scrum' && (
                <tr>
                  <td>Sprint</td>
                  <td>{edit && !issue.parent ? <select className="in" aria-label="Sprint" value={issue.sprint_id ?? ''} onChange={(e) => void save({ sprint_id: e.target.value ? Number(e.target.value) : null })}><option value="">Backlog</option>{sprints.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select> : (issue.sprint ?? 'Backlog')}</td>
                </tr>
              )}
              <tr>
                <td>Versión</td>
                <td>{edit ? <select className="in" aria-label="Versión" value={issue.version?.id ?? ''} onChange={(e) => void save({ version_id: e.target.value ? Number(e.target.value) : null })}><option value="">Sin versión</option>{issue.version_options.map((v) => <option key={v.id} value={v.id}>{v.name}{v.status === 'liberada' ? ' (liberada)' : ''}</option>)}</select> : (issue.version?.name ?? '—')}</td>
              </tr>
              {issue.type?.key === 'requisito' ? (
                <tr>
                  <td>Lo cubren</td>
                  <td>{issue.covered_by.length ? issue.covered_by.map((r, n) => <span key={r.key}>{n > 0 && ', '}<Link to={`/proyectos/${project.key}/incidencias/${r.number}`}>{r.key}</Link></span>) : <span className="muted">Ninguna incidencia todavía</span>}</td>
                </tr>
              ) : (
                <tr>
                  <td>Cubre el requisito</td>
                  <td>
                    {edit && issue.requirement_options.length > 0 ? (
                      <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                        {issue.requirement_options.map((r) => {
                          const on = issue.requirements.some((x) => x.id === r.id)
                          return (
                            <button key={r.id} type="button" className={`chip ${on ? 'c-baja' : 'c-gris'}`} style={{ border: 0, cursor: 'pointer', opacity: on ? 1 : 0.7 }} aria-pressed={on} title={r.title} onClick={() => void save({ requirement_ids: on ? issue.requirements.filter((x) => x.id !== r.id).map((x) => x.id) : [...issue.requirements.map((x) => x.id), r.id] })}>
                              {r.key}
                            </button>
                          )
                        })}
                      </div>
                    ) : issue.requirements.length ? issue.requirements.map((r, n) => <span key={r.key}>{n > 0 && ', '}<Link to={`/proyectos/${project.key}/incidencias/${r.number}`} title={r.title}>{r.key}</Link></span>) : <span className="muted">—</span>}
                  </td>
                </tr>
              )}
              <tr>
                <td>Puntos</td>
                <td>{edit ? <input className="in" type="number" min={0} max={100} aria-label="Puntos" defaultValue={issue.points ?? ''} key={`p${issue.points}`} onBlur={(e) => String(issue.points ?? '') !== e.target.value && void save({ points: e.target.value === '' ? null : Number(e.target.value) })} /> : (issue.points ?? '—')}</td>
              </tr>
              <tr>
                <td>Inicio</td>
                <td>{edit ? <input className="in" type="date" aria-label="Inicio" value={issue.start_on ?? ''} onChange={(e) => void save({ start_on: e.target.value || null })} /> : (issue.start_on ?? '—')}</td>
              </tr>
              <tr>
                <td>Vence</td>
                <td>{edit ? <input className="in" type="date" aria-label="Vence" value={issue.due_on ?? ''} onChange={(e) => void save({ due_on: e.target.value || null })} /> : (issue.due_on ?? '—')}</td>
              </tr>
              <tr>
                <td>Horas estimadas</td>
                <td>{edit ? <input className="in" type="number" min={0} max={999} step={0.5} aria-label="Horas estimadas" defaultValue={issue.estimate_hours ?? ''} key={`h${issue.estimate_hours}`} onBlur={(e) => String(issue.estimate_hours ?? '') !== e.target.value && void save({ estimate_hours: e.target.value === '' ? null : Number(e.target.value) })} /> : (issue.estimate_hours ?? '—')}</td>
              </tr>
              <tr>
                <td>Etiquetas</td>
                <td>
                  {edit ? (
                    <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                      {project.labels.map((l) => {
                        const on = issue.labels.some((x) => x.id === l.id)
                        return (
                          <button key={l.id} type="button" className={`chip ${on ? '' : 'c-gris'}`} style={on ? { background: l.color, color: '#fff', border: 0, cursor: 'pointer' } : { border: 0, cursor: 'pointer', opacity: 0.7 }} aria-pressed={on} onClick={() => void save({ label_ids: on ? issue.labels.filter((x) => x.id !== l.id).map((x) => x.id) : [...issue.labels.map((x) => x.id), l.id] })}>
                            {l.name}
                          </button>
                        )
                      })}
                    </div>
                  ) : (issue.labels.map((l) => l.name).join(', ') || '—')}
                </td>
              </tr>
              {project.components.length > 0 && (
                <tr>
                  <td>Componente</td>
                  <td>{edit ? <select className="in" aria-label="Componente" value={issue.component_id ?? ''} onChange={(e) => void save({ component_id: e.target.value ? Number(e.target.value) : null })}><option value="">—</option>{project.components.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select> : (project.components.find((c) => c.id === issue.component_id)?.name ?? '—')}</td>
                </tr>
              )}
              {fields.map((f) => (
                <tr key={f.id}>
                  <td>{f.name}{f.required ? ' *' : ''}</td>
                  <td><CustomFieldInput field={{ ...f, name: f.name }} value={issue.custom_values[String(f.id)]} disabled={!edit} onChange={(x) => void save({ custom_values: { ...issue.custom_values, [String(f.id)]: x } })} /></td>
                </tr>
              ))}
              {issue.code && (
                <tr>
                  <td>Rama y PR</td>
                  <td>
                    {issue.code.pull_requests.map((p) => <div key={p.number}>{p.url ? <a href={p.url} target="_blank" rel="noreferrer noopener">#{p.number}</a> : `#${p.number}`} {p.title} <Chip tone={p.state === 'fusionado' ? 'lila' : p.state === 'abierto' ? 'baja' : 'gris'}>{p.state}</Chip></div>)}
                    {issue.code.commits.length > 0 && <div className="muted" style={{ fontSize: 12.5 }}>{issue.code.commits.length} commit{issue.code.commits.length === 1 ? '' : 's'}: {issue.code.commits.slice(0, 3).map((c) => c.short).join(', ')}</div>}
                    {issue.code.pull_requests.length === 0 && issue.code.commits.length === 0 && <span className="muted" style={{ fontSize: 12.5 }}>Sin commits ni PR. Usa «{issue.key}» en la rama, el commit o el título del PR.</span>}
                  </td>
                </tr>
              )}
              <tr><td>Creada</td><td>{dateTime(issue.created_at)} por {issue.reporter ?? '—'}</td></tr>
            </tbody>
          </table>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <FollowButton projectKey={project.key} number={issue.number} following={issue.following} followers={issue.followers} onChange={() => void load()} onError={setToast} />
            {can('create') && <Button small onClick={async () => { try { const { data } = await api.post<{ data: { number: number } }>(`/proyectos/${project.key}/incidencias/${number}/clonar`); notifyIssuesChanged(); navigate(`/proyectos/${project.key}/incidencias/${data.data.number}`) } catch (e) { setToast(readError(e).message) } }}>Clonar</Button>}
            {edit && <Button small onClick={async () => { if (!window.confirm(`¿Enviar ${issue.key} a la papelera?`)) return; try { await api.delete(`/proyectos/${project.key}/incidencias/${number}`); notifyIssuesChanged(); navigate(`/proyectos/${project.key}/lista`) } catch (e) { setToast(readError(e).message) } }}>Enviar a la papelera</Button>}
          </div>
        </Card>
        <IssueDependencies issue={issue} canEdit={can('edit_all') && project.status !== 'archivado'} onChanged={async (m) => { setToast(m); await load() }} />
        <IssueFiles number={issue.number} />
        </div>
      </div>
      {subtask && <NewIssueModal parentId={issue.id} onClose={() => { setSubtask(false); void load() }} />}
      <Toast message={toast} onDone={() => setToast(null)} />
    </ProjectShell>
  )
}
