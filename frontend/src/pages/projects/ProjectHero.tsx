import { Link } from 'react-router'
import { Seal } from '../../components/Seal'
import type { ProjectDetail, ProjectHeader } from '../../lib/projects'
import { useAppearance } from '../../lib/useAppearance'

const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`

/** Lo que dice la cabecera en una frase: si la versión puede pasar a Producción y, si no, por qué. */
export function heroSentence(project: ProjectDetail, header: ProjectHeader | null): { text: string; bad: boolean } {
  const st = header?.standard
  if (!st) {
    if (header?.findings) return { text: 'Este proyecto no aplica el Estándar mínimo de entrega.', bad: false }
    return { text: project.description?.split('\n')[0]?.slice(0, 180) || `Avance del proyecto: ${project.summary.progress} %.`, bad: false }
  }
  const version = st.version ? `La versión ${st.version}` : 'La próxima versión'
  if (st.light === 'verde' && st.allows_production) return { text: `${version} cumple los ${st.total} puntos del Estándar mínimo: puede pasar a Producción.`, bad: false }
  if (!st.allows_production) {
    const why = [st.fail_count ? count(st.fail_count, 'punto del Estándar mínimo falla', 'puntos del Estándar mínimo fallan') : '', st.blocking_count ? count(st.blocking_count, 'hallazgo la bloquea', 'hallazgos la bloquean') : ''].filter(Boolean)
    return { text: `${version} no puede pasar a Producción${why.length ? `: ${why.join(' y ')}` : ''}.`, bad: true }
  }
  return { text: `A ${version.toLowerCase()} le falta evidencia en ${count(st.missing_count, 'punto', 'puntos')} del Estándar mínimo.`, bad: false }
}

function sealFor(header: ProjectHeader) {
  const st = header.standard!
  if (st.light === 'rojo') {
    return st.fail_count > 0
      ? { value: `${st.fail_count}/${st.total}`, caption: st.fail_count === 1 ? 'punto falla' : 'puntos fallan' }
      : { value: String(st.blocking_count), caption: st.blocking_count === 1 ? 'hallazgo bloquea' : 'hallazgos bloquean' }
  }
  return { value: `${st.pass_count}/${st.total}`, caption: 'puntos cumplen' }
}

const shortDate = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'short' }).replace('.', '')

/** Rediseño «sello» (16/12/2026): cabecera de todas las pantallas del proyecto, con el sello del Estándar. */
export function ProjectHero({ project, header }: { project: ProjectDetail; header: ProjectHeader | null }) {
  const look = useAppearance()
  const say = heroSentence(project, header)
  const f = header?.findings
  const showSeal = header?.standard && look.modules.delivery !== false
  const s = project.summary

  const facts = f
    ? [
        { value: f.critical, label: f.critical === 1 ? 'crítico abierto' : 'críticos abiertos', bad: f.critical > 0 },
        { value: f.overdue, label: 'hallazgos fuera de plazo', bad: f.overdue > 0 },
        { value: header?.standard?.version ?? '—', label: 'versión en curso', bad: false },
        { value: f.last_scan_at ? shortDate(f.last_scan_at) : '—', label: 'último escaneo', bad: false },
      ]
    : [
        { value: `${s.progress} %`, label: 'de avance', bad: false },
        { value: s.open, label: 'incidencias abiertas', bad: false },
        { value: s.overdue, label: 'vencidas', bad: s.overdue > 0 },
        { value: s.sprint?.name ?? '—', label: 'sprint activo', bad: false },
      ]

  return (
    <section className="p-hero" aria-label={`Estado de ${project.name}`}>
      <div className="p-hero-main">
        <div className="p-hero-key">{project.key}</div>
        <p className="p-hero-name">{project.name}</p>
        <p className={`p-hero-say${say.bad ? ' bad' : ''}`}>{say.text}</p>
        <ul className="p-hero-facts">
          {facts.map((x) => (
            <li key={x.label}>
              <b className={x.bad ? 'bad' : undefined}>{x.value}</b>
              <span>{x.label}</span>
            </li>
          ))}
        </ul>
      </div>
      {showSeal && header && (
        <Link className="seal-link" to={`/proyectos/${project.key}/entrega`} title="Ver el Estándar mínimo de la versión">
          <Seal tone={header.standard!.light} size={132} label={`Estándar mínimo: ${say.text}`} {...sealFor(header)} />
        </Link>
      )}
    </section>
  )
}
