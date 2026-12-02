import { ARTICLES, articleBySlug, gotoFor, helpFor, searchArticles } from './articles'

// Los 21 puntos del Estándar mínimo (help_slug de database/seeds/delivery_standard.json).
const STANDARD_SLUGS = [
  'entrega-s1-secretos-expuestos', 'entrega-s2-https-y-cabeceras', 'entrega-s3-cookies', 'entrega-s4-inyeccion-sql',
  'entrega-s5-xss', 'entrega-s6-csrf', 'entrega-s7-idor', 'entrega-s8-limite-de-intentos', 'entrega-s9-contrasenas',
  'entrega-s10-subida-de-archivos', 'entrega-s11-errores', 'entrega-s12-dependencias', 'entrega-s13-cors-y-directorios',
  'entrega-s14-aislamiento-saas', 'entrega-f1-pruebas-criticas', 'entrega-f2-carga', 'entrega-f3-copias',
  'entrega-f4-monitoreo', 'entrega-f5-validacion', 'entrega-f6-navegadores', 'entrega-f7-manuales',
]

describe('Centro de ayuda', () => {
  it('tiene un artículo por cada punto del Estándar mínimo', () => {
    const slugs = new Set(ARTICLES.map((a) => a.slug))
    expect(STANDARD_SLUGS.filter((s) => !slugs.has(s))).toEqual([])
  })

  it('no repite slugs y cada artículo tiene pasos y «si algo falla»', () => {
    const slugs = ARTICLES.map((a) => a.slug)
    expect(new Set(slugs).size).toBe(slugs.length)
    for (const a of ARTICLES) {
      expect(a.steps.length, a.slug).toBeGreaterThanOrEqual(2)
      expect(a.fail.length, a.slug).toBeGreaterThan(10)
    }
  })

  it('abre el artículo de la pantalla y vuelve al mismo proyecto', () => {
    expect(helpFor('/proyectos/PCL/seguridad/hallazgos')?.slug).toBe('hallazgos')
    expect(helpFor('/proyectos/PCL/seguridad/hallazgos/12')?.slug).toBe('atender-hallazgo')
    expect(helpFor('/proyectos/PCL/entrega')?.slug).toBe('estandar-minimo')
    expect(helpFor('/configuracion/acceso')?.slug).toBe('config-acceso')
    expect(helpFor('/configuracion/asistente-ia')?.slug).toBe('config-ia')
    const art = ARTICLES.find((a) => a.slug === 'entrega-s4-inyeccion-sql')!
    expect(gotoFor(art, '/proyectos/PCL/seguridad')).toBe('/proyectos/PCL/entrega')
    expect(gotoFor(art, null)).toBe('/proyectos')
  })

  it('tiene las guías de las versiones 4.6 y 4.7 del kit (S36)', () => {
    const kit = ['evaluar-apis-movil-y-llm', 'modelado-de-amenazas', 'nube-y-datos-personales', 'segundo-factor-y-firma', 'exportar-o-cerrar-cuenta', 'metricas-del-negocio', 'planes-y-pagos', 'registro-y-prueba']
    expect(kit.filter((s) => !articleBySlug(s))).toEqual([])
    expect(articleBySlug('planes-y-pagos')?.slug).toBe('plan-y-pagos')
    expect(articleBySlug('metricas-del-negocio')?.slug).toBe('negocio-y-planes')
    expect(helpFor('/proyectos/PCL/seguridad/cobertura')?.slug).toBe('evaluar-apis-movil-y-llm')
    expect(helpFor('/proyectos/PCL/modelo-amenazas')?.slug).toBe('modelado-de-amenazas')
    expect(helpFor('/mi-cuenta/segundo-factor')?.slug).toBe('segundo-factor-y-firma')
    expect(helpFor('/mi-cuenta')?.slug).toBe('mi-cuenta')
    expect(helpFor('/proyectos/PCL/seguridad')?.slug).toBe('seguridad-resumen')
    expect(gotoFor(articleBySlug('nube-y-datos-personales')!, '/proyectos/PCL/seguridad')).toBe('/proyectos/PCL/seguridad/cobertura?area=nube')
  })

  it('busca sin tildes ni mayúsculas', () => {
    expect(searchArticles(ARTICLES, 'INYECCION sql').map((a) => a.slug)).toContain('entrega-s4-inyeccion-sql')
  })
})
