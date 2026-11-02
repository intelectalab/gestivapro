import { useEffect, useState, type CSSProperties } from 'react'
import { Notice } from '../../components/feedback'
import { Button } from '../../components/ui'
import { darken, textOn } from '../../lib/appearance'
import { extractPalette, type Suggestion } from '../../lib/logoColors'
import './logo-colors.css'

/** Variables de color solo para la vista previa (no cambian el resto de la pantalla). */
function previewVars(primary: string, accent: string): CSSProperties {
  return { '--brand': primary, '--brand-dark': darken(primary, 0.36), '--accent': accent, '--on-accent': textOn(accent) } as CSSProperties
}

/**
 * Colores sugeridos a partir del logo (R-3, R-5): aparecen al subir un logo o con «Sugerir colores del logo».
 * «Usar estos colores» solo llena los campos de color; se guarda con el botón Guardar de Apariencia.
 */
export function LogoColors({ logoUrl, file, primary, accent, onUse }: { logoUrl: string | null; file: File | null; primary: string; accent: string; onUse: (primary: string, accent: string) => void }) {
  const [suggestions, setSuggestions] = useState<Suggestion[] | null>(null)
  const [picked, setPicked] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const suggest = async (source: File | string) => {
    setBusy(true)
    setError(null)
    setPicked(null)
    try {
      setSuggestions(await extractPalette(source))
    } catch (e) {
      setError(e instanceof Error ? e.message : 'No se pudo leer el logo.')
      setSuggestions(null)
    } finally {
      setBusy(false)
    }
  }

  // Al elegir un logo nuevo, las sugerencias salen solas.
  useEffect(() => {
    if (file) void suggest(file)
  }, [file])

  const shown = picked !== null && suggestions?.[picked] ? suggestions[picked] : { primary, accent }

  return (
    <section className="lc" aria-labelledby="lc-title">
      <div className="lc-head">
        <h3 id="lc-title">Colores sugeridos a partir del logo</h3>
        {logoUrl && (
          <Button small disabled={busy} onClick={() => void suggest(file ?? logoUrl)}>
            {busy ? 'Leyendo el logo…' : 'Sugerir colores del logo'}
          </Button>
        )}
      </div>
      {!logoUrl && !file && <p className="muted lc-note">Sube el logo y te sugerimos combinaciones de colores tomadas de él. También puedes elegir los colores a mano.</p>}
      <Notice>{error}</Notice>
      {suggestions && suggestions.length === 0 && <Notice tone="info">El logo no tiene colores suficientes: elige los colores a mano.</Notice>}
      <div className="lc-body">
        {suggestions && suggestions.length > 0 && (
          <div className="lc-list">
            {suggestions.map((s, i) => (
              <button key={`${s.primary}${s.accent}`} type="button" className={`lc-card${picked === i ? ' on' : ''}`} aria-pressed={picked === i} onClick={() => setPicked(i)}>
                <span className="lc-sw" aria-hidden="true">
                  <i style={{ background: s.primary }} />
                  <i style={{ background: s.accent }} />
                </span>
                <span className="lc-txt">
                  <b>{s.name}</b>
                  <small className="muted">
                    {s.primary} · {s.accent}
                  </small>
                  {s.adjusted && <small className="lc-adj">Se oscureció para que el texto blanco se lea.</small>}
                </span>
              </button>
            ))}
            <Button variant="primary" disabled={picked === null} onClick={() => picked !== null && onUse(suggestions[picked].primary, suggestions[picked].accent)}>
              Usar estos colores
            </Button>
            <p className="muted lc-note">Se aplican al pulsar «Guardar» en Apariencia.</p>
          </div>
        )}
        <div className="lc-preview" style={previewVars(shown.primary, shown.accent)} aria-label="Vista previa de los colores">
          <div className="lc-side">
            <span className="lc-item">Dashboard</span>
            <span className="lc-item on">Proyectos</span>
            <span className="lc-item">
              Entregas <em>Nuevo</em>
            </span>
            <span className="lc-btn">+ Nueva incidencia</span>
          </div>
          <div className="lc-login">
            <b>Bienvenido</b>
            <span>Ingresa a tu organización</span>
          </div>
        </div>
      </div>
    </section>
  )
}
