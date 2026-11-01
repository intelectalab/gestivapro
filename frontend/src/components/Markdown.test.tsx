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
})
