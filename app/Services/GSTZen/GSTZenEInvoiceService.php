<?php

namespace App\Services\GSTZen;

use App\Services\ApiConfigService;
use Illuminate\Support\Facades\Log;
use Exception;

class GSTZenEInvoiceService
{
    protected const API_CODE = 'GSTZEN_E-INVOICE';

    protected ApiConfigService $apiConfigService;

    public function __construct(ApiConfigService $apiConfigService)
    {
        $this->apiConfigService = $apiConfigService;
    }

    /**
     * Generate IRN by posting invoice JSON to GSTZen via the shared ApiConfigService.
     *
     * @param array $invoicePayload  The full e-invoice JSON
     * @return array  GSTZen response (Irn, AckNo, AckDt, SignedQRCode, etc.)
     */
    public function generateIRN(array $invoicePayload): array
    {
        $result = $this->apiConfigService->call(self::API_CODE, $invoicePayload);

        if (!$result['success']) {
            Log::error('GSTZen IRN generation failed', [
                'status_code' => $result['status_code'],
                'response'    => $result['response'],
            ]);
            throw new Exception(
                'GSTZen IRN generation failed (status ' . $result['status_code'] . '): '
                . (is_array($result['response']) ? json_encode($result['response']) : $result['response'])
            );
        }

        // $result['response'] is already decoded JSON (array) when GSTZen returns JSON
        return is_array($result['response']) ? $result['response'] : [];
    }
}