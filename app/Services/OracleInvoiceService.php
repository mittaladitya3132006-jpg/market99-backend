<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class OracleInvoiceService
{
    protected OracleAuthService $authService;

    public function __construct(OracleAuthService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Create AR Sales Invoice in Oracle Fusion via REST API
     * 
     * @param array $billDetails Array containing sale bill header and line items
     * @return array Oracle API Response JSON
     */
    public function createSalesInvoice(array $billDetails): array
    {
        $endpoints = $this->authService->getConfigParam('endpoints', []);
        $endpoint = $endpoints['receivables_invoices'] ?? config('oracle.endpoints.receivables_invoices');
        $url = rtrim($this->authService->getBaseUrl(), '/') . '/' . ltrim($endpoint, '/');

        $lines = [];
        $lineNumber = 1;

        foreach ($billDetails['items'] as $item) {
            $taxLines = [];
            
            if (!empty($item['tax_rate_code'])) {
                $taxLines[] = [
                    'TaxRegimeCode'         => $item['tax_regime_code'] ?? 'INDIA GST',
                    'Tax'                   => $item['tax_name'] ?? 'IGST',
                    'TaxStatusCode'         => 'STANDARD',
                    'TaxJurisdictionCode'   => $item['tax_jurisdiction'] ?? 'IGST',
                    'TaxRateCode'           => $item['tax_rate_code'], // e.g. IGST_5%
                    'TaxRate'               => (float)($item['tax_rate'] ?? 5),
                    'TaxAmount'             => (float)($item['tax_amount'] ?? 0),
                    'TaxInclusiveIndicator' => $item['tax_inclusive'] ?? 'No'
                ];
            }

            $lines[] = [
                'LineNumber'                   => $lineNumber++,
                'Description'                  => $item['description'] ?? 'Item Description',
                'ItemNumber'                   => (string)($item['item_number'] ?? ''),
                'UnitOfMeasure'                => $item['uom'] ?? 'Each',
                'Quantity'                     => (float)$item['quantity'],
                'UnitSellingPrice'             => (float)$item['unit_price'],
                'LineAmount'                   => (float)($item['line_amount'] ?? ($item['quantity'] * $item['unit_price'])),
                'TaxClassificationCode'        => null,
                'TransacationBusinessCategory' => 'Sales Transaction',
                'receivablesInvoiceLineTaxLines' => $taxLines
            ];
        }

        $payload = [
            'BusinessUnit'         => config('oracle.defaults.business_unit', 'M99 BU'),
            'TransactionSource'    => config('oracle.defaults.transaction_source', 'POS_B2B'),
            'TransactionType'      => config('oracle.defaults.transaction_type', 'B2B & Wholesale POS'),
            'TransactionNumber'    => (string)$billDetails['invoice_number'],
            'TransactionDate'      => $billDetails['invoice_date'] ?? date('Y-m-d'),
            'AccountingDate'       => $billDetails['accounting_date'] ?? date('Y-m-d'),
            'InvoiceCurrencyCode'  => $billDetails['currency'] ?? config('oracle.defaults.currency_code', 'INR'),
            'BillToCustomerNumber' => (string)$billDetails['customer_number'],
            'receivablesInvoiceLines' => $lines
        ];

        Log::info("Posting AR Sales Invoice for TransactionNumber: {$payload['TransactionNumber']}");

        $response = $this->authService->restClient()->post($url, $payload);

        if (!$response->successful()) {
            Log::error("createSalesInvoice Failed [{$response->status()}]: " . $response->body());
            throw new \Exception("Oracle AR Sales Invoice REST API failed: " . $response->body());
        }

        $responseData = $response->json();

        Log::info("AR Sales Invoice created successfully! CustomerTransactionId: " . ($responseData['CustomerTransactionId'] ?? 'N/A'));

        return $responseData;
    }
}
