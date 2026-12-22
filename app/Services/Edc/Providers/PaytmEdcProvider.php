<?php

namespace App\Services\Edc\Providers;

use App\Services\Edc\Contracts\EdcProviderInterface;
use App\Models\MstEdc;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use paytm\paytmchecksum\PaytmChecksum;

class PaytmEdcProvider implements EdcProviderInterface
{
    private MstEdc $edc;

    public function __construct(MstEdc $edc)
    {
        $this->edc = $edc;
    }

    /* ================================
       BASE URL (DB se, config fallback)
    ================================= */
    private function baseUrl(): string
    {
        $url = $this->edc->paytm_base_url ?: config('paytm.base_prod');
        return rtrim((string) $url, '/');
    }

    /* ================================
       MERCHANT KEY (DB se decrypt karke)
    ================================= */
    private function merchantKey(): string
    {
        if (!$this->edc->merchant_key) {
            throw new \Exception("Merchant key not configured for MID: {$this->edc->mid}");
        }
        return trim(Crypt::decryptString($this->edc->merchant_key));
    }

    /* ================================
       CHECKSUM GENERATION
    ================================= */
    private function generateChecksum(array $body): string
    {
        $params = [];
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $params[$key] = implode('|', array_values($value));
            } else {
                $params[$key] = $value;
            }
        }

        Log::info("PAYTM_CHECKSUM_PARAMS", $params);

        return PaytmChecksum::generateSignature($params, $this->merchantKey());
    }

    /* =====================================================
       PAYMENT REQUEST
    ===================================================== */
    public function requestPayment(array $data): array
    {
        $timestamp = now()->format('Y-m-d H:i:s');

        $body = [
            "paytmMid"              => trim($data['mid']),
            "paytmTid"               => trim($data['tid']),
            "transactionDateTime"    => $timestamp,
            "merchantTransactionId"  => trim($data['merchantTransactionId']),
            "merchantReferenceNo"    => trim($data['invoiceNo']),
            "transactionAmount"      => trim($data['transactionAmount']),
            "merchantExtendedInfo"   => [
                "PaymentMode" => strtoupper($data['paymentMode']),
                "autoAccept"  => "True",
            ]
        ];

        $checksum = $this->generateChecksum($body);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => "EDC",
                "checksum" => $checksum,
                "version" => "3.035.00"
            ],
            "body" => $body
        ];

        $url = $this->baseUrl() . '/ecr/payment/request';

        return $this->callPaytm($url, $payload);
    }

    /* =====================================================
       STATUS CHECK
    ===================================================== */
    public function checkStatus(array $data): array
    {
        $timestamp = now()->format('Y-m-d H:i:s');

        $body = [
            "paytmMid"              => trim($data['mid']),
            "paytmTid"               => trim($data['tid']),
            "transactionDateTime"    => $timestamp,
            "merchantTransactionId"  => trim($data['merchantTransactionId']),
        ];

        $checksum = $this->generateChecksum($body);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => "EDC",
                "checksum" => $checksum,
                "version" => "3.035.00"
            ],
            "body" => $body
        ];

        $url = $this->baseUrl() . '/ecr/V2/payment/status';

        return $this->callPaytm($url, $payload);
    }

    /* =====================================================
       VOID / CANCEL
    ===================================================== */
    public function voidTransaction(array $data): array
    {
        $timestamp = now()->format('Y-m-d H:i:s');

        $body = [
            "paytmMid"              => trim($data['mid']),
            "paytmTid"               => trim($data['tid']),
            "merchantTransactionId"  => trim($data['merchantTransactionId']),
            "transactionDateTime"    => $timestamp,
        ];

        $checksum = $this->generateChecksum($body);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => "EDC",
                "checksum" => $checksum,
                "version" => "3.035.00"
            ],
            "body" => $body
        ];

        $url = $this->baseUrl() . '/ecr/void';

        Log::info('PAYTM_VOID_REQUEST', $payload);

        return $this->callPaytm($url, $payload, 'PAYTM_VOID_RESPONSE');
    }

    /* =====================================================
       COMMON HTTP CALL + RESPONSE PARSING
    ===================================================== */
    private function callPaytm(string $url, array $payload, ?string $logLabel = null): array
    {
        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->withOptions([
                'verify' => false,
                'timeout' => 30,
            ])->post($url, $payload);

            $responseData = $response->json();

            if ($logLabel) {
                Log::info($logLabel, (array) $responseData);
            }

            if (isset($responseData['body']['resultInfo']['resultStatus'])) {
                $status = $responseData['body']['resultInfo']['resultStatus'];
                $msg = $responseData['body']['resultInfo']['resultMsg'] ?? '';

                return [
                    'success' => in_array($status, ['SUCCESS', 'ACCEPTED_SUCCESS']),
                    'message' => $msg,
                    'status'  => $status,
                    'data'    => $responseData,
                ];
            }

            return [
                'success' => false,
                'message' => 'Invalid response from Paytm',
                'data'    => $responseData,
            ];

        } catch (\Exception $e) {
            Log::error('PAYTM_EXCEPTION', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}