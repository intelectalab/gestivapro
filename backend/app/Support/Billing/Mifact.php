<?php

namespace App\Support\Billing;

use App\Models\BillingInvoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente de Mifact, el PSE elegido para los comprobantes SUNAT (D-03, S14-5). API JSON documentada en
 * github.com/mifact/apijson: SendInvoice (envía y devuelve PDF, XML y CDR), GetEstatusInvoice y GetInvoice.
 * estado_documento: 101 en proceso, 102 aceptado, 103 aceptado con observación, 104 rechazado, 105 anulado,
 * 108 baja solicitada.
 */
class Mifact
{
    public const STATES = ['101' => 'enviado', '102' => 'aceptado', '103' => 'observado', '104' => 'rechazado', '105' => 'anulado', '108' => 'anulado'];

    public function configured(): bool
    {
        return filled(config('billing.mifact.token'));
    }

    /**
     * Envía el comprobante a SUNAT a través de Mifact.
     *
     * @param  BillingInvoice|null  $reference  comprobante que corrige una nota de crédito
     * @return array{code: string, message: string, pdf: ?string, xml: ?string, cdr: ?string} archivos ya decodificados
     */
    public function send(BillingInvoice $invoice, ?BillingInvoice $reference = null): array
    {
        $issuer = config('billing.issuer');
        $body = [
            'TOKEN' => (string) config('billing.mifact.token'),
            'COD_TIP_NIF_EMIS' => '6',
            'NUM_NIF_EMIS' => $issuer['ruc'],
            'NOM_RZN_SOC_EMIS' => $issuer['name'],
            'NOM_COMER_EMIS' => $issuer['trade_name'],
            'COD_UBI_EMIS' => $issuer['ubigeo'],
            'TXT_DMCL_FISC_EMIS' => $issuer['address'],
            'COD_TIP_NIF_RECP' => $invoice->customer_doc_type,
            'NUM_NIF_RECP' => $invoice->customer_doc ?: '-',
            'NOM_RZN_SOC_RECP' => $invoice->customer_name,
            'TXT_DMCL_FISC_RECEP' => $invoice->customer_address ?: '-',
            'FEC_EMIS' => $invoice->issued_on->toDateString(),
            'FEC_VENCIMIENTO' => $invoice->issued_on->toDateString(),
            'COD_TIP_CPE' => $invoice->sunatType(),
            'NUM_SERIE_CPE' => $invoice->series,
            'NUM_CORRE_CPE' => str_pad((string) $invoice->number, 8, '0', STR_PAD_LEFT),
            'COD_MND' => $invoice->currency,
            'TXT_CORREO_ENVIO' => '', // el correo lo envía TaskFlow con los archivos
            'COD_PRCD_CARGA' => '001',
            'MNT_TOT_GRAVADO' => $this->money($invoice->subtotal),
            'MNT_TOT_TRIB_IGV' => $this->money($invoice->igv),
            'MNT_TOT' => $this->money($invoice->total),
            'COD_PTO_VENTA' => (string) config('billing.mifact.sale_point'),
            'ENVIAR_A_SUNAT' => 'true',
            'RETORNA_XML_ENVIO' => 'true',
            'RETORNA_XML_CDR' => 'true',
            'RETORNA_PDF' => 'true',
            'COD_FORM_IMPR' => (string) config('billing.mifact.pdf_format'),
            'TXT_VERS_UBL' => '2.1',
            'TXT_VERS_ESTRUCT_UBL' => '2.0',
            'COD_ANEXO_EMIS' => '0000',
            'COD_TIP_OPE_SUNAT' => '0101',
            'items' => [[
                'COD_ITEM' => 'TFA-PLAN',
                'COD_UNID_ITEM' => 'ZZ', // servicio
                'CANT_UNID_ITEM' => '1',
                'VAL_UNIT_ITEM' => $this->money($invoice->subtotal),
                'PRC_VTA_UNIT_ITEM' => $this->money($invoice->total),
                'VAL_VTA_ITEM' => $this->money($invoice->subtotal),
                'MNT_BRUTO' => $this->money($invoice->subtotal),
                'MNT_PV_ITEM' => $this->money($invoice->total),
                'COD_TIP_PRC_VTA' => '01',
                'COD_TIP_AFECT_IGV_ITEM' => '10', // gravado, operación onerosa
                'COD_TRIB_IGV_ITEM' => '1000',
                'POR_IGV_ITEM' => (string) config('billing.igv_percent'),
                'MNT_IGV_ITEM' => $this->money($invoice->igv),
                'TXT_DESC_ITEM' => mb_substr($invoice->description, 0, 250),
            ]],
        ];
        if ($invoice->type === 'nota_credito' && $reference) {
            $body['COD_TIP_NC'] = '01'; // anulación de la operación
            $body['TXT_DESC_MTVO'] = mb_substr((string) $invoice->reason, 0, 250);
            $body['docs_referenciado'] = [[
                'COD_TIP_DOC_REF' => $reference->sunatType(),
                'NUM_SERIE_CPE_REF' => $reference->series,
                'NUM_CORRE_CPE_REF' => str_pad((string) $reference->number, 8, '0', STR_PAD_LEFT),
                'FEC_DOC_REF' => $reference->issued_on->toDateString(),
            ]];
        }

        $r = $this->post('SendInvoice', $body);

        return [
            'code' => (string) ($r['estado_documento'] ?? ''),
            'message' => trim((string) (($r['errors'] ?? '') ?: ($r['sunat_description'] ?? ''))),
            'pdf' => $this->decode($r['pdf_bytes'] ?? null),
            'xml' => $this->decode($r['xml_enviado'] ?? null),
            'cdr' => $this->decode($r['cdr_sunat'] ?? null),
        ];
    }

    /** @return array{code: string, message: string} estado actual en Mifact y SUNAT */
    public function status(BillingInvoice $invoice): array
    {
        $r = $this->post('GetEstatusInvoice', $this->key($invoice));

        return ['code' => (string) ($r['estado_documento'] ?? ''), 'message' => trim((string) (($r['errors'] ?? '') ?: ($r['sunat_description'] ?? '')))];
    }

    /** @return array{pdf: ?string, xml: ?string, cdr: ?string} */
    public function files(BillingInvoice $invoice): array
    {
        $r = $this->post('GetInvoice', $this->key($invoice) + ['RETORNA_XML_ENVIO' => 'true', 'RETORNA_XML_CDR' => 'true', 'RETORNA_PDF' => 'true', 'COD_FORM_IMPR' => (string) config('billing.mifact.pdf_format')]);

        return ['pdf' => $this->decode($r['pdf_bytes'] ?? null), 'xml' => $this->decode($r['xml_enviado'] ?? null), 'cdr' => $this->decode($r['cdr_sunat'] ?? null)];
    }

    private function key(BillingInvoice $invoice): array
    {
        return [
            'TOKEN' => (string) config('billing.mifact.token'),
            'NUM_NIF_EMIS' => config('billing.issuer.ruc'),
            'COD_TIP_CPE' => $invoice->sunatType(),
            'NUM_SERIE_CPE' => $invoice->series,
            'NUM_CORRE_CPE' => str_pad((string) $invoice->number, 8, '0', STR_PAD_LEFT),
            'FEC_EMIS' => $invoice->issued_on->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function post(string $method, array $body): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('La facturación electrónica todavía no está configurada (falta el token de Mifact).');
        }
        try {
            $response = Http::timeout((int) config('billing.mifact.timeout'))->acceptJson()->asJson()
                ->withOptions(array_filter(['verify' => config('billing.ca_bundle')]))
                ->post(rtrim((string) config('billing.mifact.base_url'), '/').'/'.$method, $body);
        } catch (ConnectionException) {
            throw new RuntimeException('No pudimos conectar con Mifact. Se reintentará solo.');
        }
        if ($response->failed()) {
            throw new RuntimeException("Mifact respondió con error {$response->status()}. Se reintentará solo.");
        }
        $json = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $response->body()), true);
        if (! is_array($json)) {
            throw new RuntimeException('Mifact devolvió una respuesta que no se entiende. Se reintentará solo.');
        }

        return $json;
    }

    private function decode(?string $base64): ?string
    {
        if ($base64 === null || $base64 === '') {
            return null;
        }
        $raw = base64_decode($base64, true);

        return $raw === false ? null : $raw;
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
