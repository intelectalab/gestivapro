import { Link } from 'react-router'
import { daysUntil, ddmmyyyy } from '../../lib/billing'
import { useSession } from '../../lib/session'
import { useAppearance } from '../../lib/useAppearance'
import './billing.css'

/**
 * S14 · Aviso arriba de cada pantalla: la prueba que vence (últimos 3 días), el pago atrasado y la cuenta
 * en solo lectura. El enlace a «Plan y pagos» aparece solo para quien puede pagar.
 */
export function PlanBanner() {
  const { plan } = useAppearance()
  const { me } = useSession()
  if (!plan?.state) return null
  const canPay = !!me?.permissions.includes('settings_manage')
  const link = (text: string) => (canPay ? <Link to="/plan-y-pagos">{text}</Link> : <span>Avisa al administrador de tu organización.</span>)

  if (plan.read_only) {
    return (
      <div className="plan-banner plan-banner-lectura" role="alert">
        <span>{plan.state === 'cerrada' ? 'La cuenta está cerrada y en solo lectura: se puede ver y exportar, pero no cambiar nada.' : 'Cuenta en solo lectura: no hay un pago vigente. Se puede ver y exportar, pero no crear ni cambiar nada.'}</span>
        {link(plan.state === 'cerrada' ? 'Reactivar' : 'Elegir plan y pagar')}
      </div>
    )
  }
  if (plan.state === 'atrasada') {
    return (
      <div className="plan-banner plan-banner-atrasada" role="status">
        <span>No se pudo cobrar el plan{plan.past_due_since ? ` desde el ${ddmmyyyy(plan.past_due_since)}` : ''}. Si no se paga, la cuenta pasará a solo lectura.</span>
        {link('Revisar el pago')}
      </div>
    )
  }
  if (plan.state === 'prueba' && plan.trial_ends_on) {
    const left = daysUntil(plan.trial_ends_on)
    if (left > 3 || left < 0) return null
    return (
      <div className="plan-banner plan-banner-prueba" role="status">
        <span>Prueba gratuita: termina el {ddmmyyyy(plan.trial_ends_on)}{left === 0 ? ' (hoy)' : ''}.</span>
        {link('Elegir plan')}
      </div>
    )
  }
  return null
}
