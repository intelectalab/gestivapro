<?php

namespace App\Console\Commands;

use App\Support\Billing\Invoices;
use Illuminate\Console\Command;

/** S14-5 · Cada 5 minutos: reenvía a Mifact los comprobantes pendientes y consulta los que SUNAT está procesando. */
class BillingInvoices extends Command
{
    protected $signature = 'tfa:billing-invoices';

    protected $description = 'Reintenta los comprobantes SUNAT pendientes';

    public function handle(Invoices $invoices): int
    {
        $this->line('Comprobantes revisados: '.$invoices->retryDue().'.');

        return self::SUCCESS;
    }
}
