<?php

namespace App\Console\Commands;

use App\Support\Billing\Invoices;
use App\Support\Ops\PlatformMode;
use Illuminate\Console\Command;

/** S14-5 · Cada 5 minutos: reenvía a Mifact los comprobantes pendientes y consulta los que SUNAT está procesando. */
class BillingInvoices extends Command
{
    protected $signature = 'tfa:billing-invoices';

    protected $description = 'Reintenta los comprobantes SUNAT pendientes';

    public function handle(Invoices $invoices): int
    {
        if (PlatformMode::isInternal()) {
            $this->line('Modo interno: no se cobra nada (S46, OPI-01). Cambia el modo en Plataforma › General para volver a cobrar.');

            return self::SUCCESS;
        }
        $this->line('Comprobantes revisados: '.$invoices->retryDue().'.');

        return self::SUCCESS;
    }
}
