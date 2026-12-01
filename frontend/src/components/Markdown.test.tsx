import { render } from '@testing-library/react'
import { Markdown } from './Markdown'

describe('texto con formato', () => {
  it('muestra negrita y listas', () => {
    const { container } = render(<Markdown text={'**importante**\n\n- uno\n- dos'} />)
    expect(container.querySelector('strong')?.textContent).toBe('importante')
    expect(container.querySelectorAll('li')).toHaveLength(2)
  })

  it('no ejecuta HTML ni scripts escritos en el texto', () => {
    const { container } = render(<Markdown text={'<img src=x onerror="alert(1)"><script>alert(2)</script> hola'} />)
    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('script')).toBeNull()
  })

  it('no acepta enlaces javascript:', () => {
    const { container } = render(<Markdown text={'[clic](javascript:alert(1))'} />)
    expect(container.querySelector('a')?.getAttribute('href') ?? '').not.toContain('javascript')
  })

  it('con images={false} no dibuja imágenes (respuestas de la IA)', () => {
    const md = '![foto](https://ejemplo.invalid/x.png) texto'
    expect(render(<Markdown text={md} />).container.querySelector('img')).not.toBeNull()
    expect(render(<Markdown text={md} images={false} />).container.querySelector('img')).toBeNull()
  })
})
