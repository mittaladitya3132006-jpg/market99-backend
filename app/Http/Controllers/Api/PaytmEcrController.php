<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use paytm\paytmchecksum\PaytmChecksum;

class PaytmEcrController extends Controller
{
    private function resolveBranchCode(Request $request): string
    {
        $user = $request->user();
        $mapping = $user->activeBranchRole ?? null;

        if ($mapping && $mapping->branch && $mapping->branch->branch_code) {
            return (string) $mapping->branch->branch_code;
        }

        $branch = $request->query('branch_code') ?? $request->input('branchCode');
        if ($branch) return (string) $branch;

        abort(response()->json(['success' => false, 'message' => 'No branch mapping'], 400));
    }

    /* ================================
       🔥 EDC CONFIG FROM DB (mst_edc)
       Lookup by mid + tid, cached per-request
    ================================= */
    private ?object $edcConfig = null;

    private function resolveEdcConfig(string $mid, string $tid, string $branchCode): object
    {
        if ($this->edcConfig) {
            return $this->edcConfig;
        }

        $row = DB::table('mst_edc')
            ->where('mid', $mid)
            ->where('tid', $tid)
            ->where('branch_code', $branchCode)
            ->where('is_active', 1)
            ->first();

        if (!$row) {
            abort(response()->json([
                'success' => false,
                'message' => "No active EDC config found for MID={$mid}, TID={$tid}, Branch={$branchCode}",
            ], 404));
        }

        return $this->edcConfig = $row;
    }

    private function baseUrl(string $mid, string $tid, string $branchCode): string
    {
        return rtrim((string) $this->resolveEdcConfig($mid, $tid, $branchCode)->paytm_base_url, '/');
    }

    private function merchantKey(string $mid, string $tid, string $branchCode): string
    {
        return trim((string) $this->resolveEdcConfig($mid, $tid, $branchCode)->merchant_key);
    }

    private function channelId(string $mid, string $tid, string $branchCode): string
    {
        return trim((string) $this->resolveEdcConfig($mid, $tid, $branchCode)->ecr_channel_id);
    }

    private function appVersion(string $mid, string $tid, string $branchCode): string
    {
        return trim((string) $this->resolveEdcConfig($mid, $tid, $branchCode)->ecr_app_version);
    }

    /* ================================
        FINAL CHECKSUM (HYBRID LOGIC)
    ================================= */
    private function generateChecksum(array $body, string $mid, string $tid, string $branchCode): string
    {
        // merchantExtendedInfo ko string mein convert karo
        $params = [];
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                // Array ko pipe-joined string banao
                $params[$key] = implode('|', array_values($value));
            } else {
                $params[$key] = $value;
            }
        }

        // \Log::info("CHECKSUM_PARAMS", $params);

        return PaytmChecksum::generateSignature($params, $this->merchantKey($mid, $tid, $branchCode));
    }

    /* =====================================================
        PAYMENT REQUEST (FINAL WORKING)
    ===================================================== */
    public function requestPayment(Request $request)
    {
        $request->validate([
            'paytmMid'            => 'required|string',
            'paytmTid'            => 'required|string',
            'merchantTransactionId' => 'required|string',
            'merchantReferenceNo' => 'required|string',
            'transactionAmount'   => 'required|string',
            'paymentMode'         => 'required|string|in:ALL,CARD,QR',
        ]);

        $branchCode = $this->resolveBranchCode($request);
        $mid = trim($request->paytmMid);
        $tid = trim($request->paytmTid);

        $timestamp = now()->format('Y-m-d H:i:s');

        $body = [
            "paytmMid"             => $mid,
            "paytmTid"             => $tid,
            "transactionDateTime"  => $timestamp,
            "merchantTransactionId"=> trim($request->merchantTransactionId),
            "merchantReferenceNo"  => trim($request->merchantReferenceNo),
            "transactionAmount"    => trim($request->transactionAmount),
            "merchantExtendedInfo" => [
                "PaymentMode" => strtoupper($request->paymentMode),
                "autoAccept" => "True",
            ]
        ];

        $checksum = $this->generateChecksum($body, $mid, $tid, $branchCode);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => $this->channelId($mid, $tid, $branchCode),
                "checksum" => $checksum,
                "version" => $this->appVersion($mid, $tid, $branchCode)
            ],
            "body" => $body
        ];

        $url = $this->baseUrl($mid, $tid, $branchCode) . '/ecr/payment/request';

        // 🔍 TEMP DEBUG LOG — remove after 404 issue is resolved
        // \Log::info('PAYTM_ECR_REQUEST_DEBUG', ['url' => $url, 'payload' => $payload]);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->withOptions([
                'verify' => false,
                'timeout' => 30,
            ])->post($url, $payload);

            $responseData = $response->json();

            if (isset($responseData['body']['resultInfo']['resultStatus'])) {

                $status = $responseData['body']['resultInfo']['resultStatus'];
                $msg = $responseData['body']['resultInfo']['resultMsg'] ?? '';

                return response()->json([
                    'success' => in_array($status, ['SUCCESS', 'ACCEPTED_SUCCESS']),
                    'message' => $msg,
                    'status' => $status,
                    'data' => $responseData
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Invalid response from Paytm',
                'data' => $responseData
            ], 500);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /* =====================================================
       STATUS CHECK (FINAL)
    ===================================================== */
    public function checkStatus(Request $request)
    {
        $request->validate([
            'paytmMid' => 'required|string',
            'paytmTid' => 'required|string',
            'merchantTransactionId' => 'required|string',
        ]);

        $branchCode = $this->resolveBranchCode($request);
        $mid = trim($request->paytmMid);
        $tid = trim($request->paytmTid);

        $timestamp = now()->format('Y-m-d H:i:s');
        $body = [
            "paytmMid" => $mid,
            "paytmTid" => $tid,
            "transactionDateTime" => $timestamp,
            "merchantTransactionId" => $request->merchantTransactionId
        ];

        $checksum = $this->generateChecksum($body, $mid, $tid, $branchCode);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => $this->channelId($mid, $tid, $branchCode),
                "checksum" => $checksum,
                "version" => $this->appVersion($mid, $tid, $branchCode)
            ],
            "body" => $body
        ];

        $url = $this->baseUrl($mid, $tid, $branchCode) . '/ecr/V2/payment/status';

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->withOptions([
                'verify' => false,
                'timeout' => 30,
            ])->post($url, $payload);

            return response()->json([
                'success' => $response->successful(),
                'data' => $response->json()
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /* =====================================================
        VOID TRANSACTION (FINAL)
    ===================================================== */
    public function voidTransaction(Request $request)
    {
        $request->validate([
            'paytmMid'              => 'required|string',
            'paytmTid'              => 'required|string',
            'merchantTransactionId' => 'required|string',
        ]);

        $branchCode = $this->resolveBranchCode($request);
        $mid = trim($request->paytmMid);
        $tid = trim($request->paytmTid);

        $timestamp = now()->format('Y-m-d H:i:s');

        $body = [
            "paytmMid"              => $mid,
            "paytmTid"              => $tid,
            "transactionDateTime"   => $timestamp,
            "merchantTransactionId" => trim($request->merchantTransactionId),
        ];

        $checksum = $this->generateChecksum($body, $mid, $tid, $branchCode);

        $payload = [
            "head" => [
                "requestTimeStamp" => $timestamp,
                "channelId" => $this->channelId($mid, $tid, $branchCode),
                "checksum" => $checksum,
                "version" => $this->appVersion($mid, $tid, $branchCode)
            ],
            "body" => $body
        ];

        // ⚠️ Confirm exact void endpoint path from Paytm ECR API docs
        $url = $this->baseUrl($mid, $tid, $branchCode) . '/ecr/void';

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->withOptions([
                'verify' => false,
                'timeout' => 30,
            ])->post($url, $payload);

            $responseData = $response->json();

            if (isset($responseData['body']['resultInfo']['resultStatus'])) {
                $status = $responseData['body']['resultInfo']['resultStatus'];
                $msg = $responseData['body']['resultInfo']['resultMsg'] ?? '';

                return response()->json([
                    'success' => in_array($status, ['SUCCESS', 'ACCEPTED_SUCCESS']),
                    'message' => $msg,
                    'status' => $status,
                    'data' => $responseData
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Invalid response from Paytm',
                'data' => $responseData
            ], 500);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
}