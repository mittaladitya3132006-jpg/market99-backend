<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;

class OracleInvoicePushController extends Controller
{
    public function pushInvoices(Request $request)
    {
        // ── 1. TNS_ADMIN set karo ─────────────────────────────────────────────
        putenv('TNS_ADMIN=D:/oracle/wallet/adb_wallet');

        // ── 2. Payload extract karo ───────────────────────────────────────────
        $data   = $request->input('data');
        $header = $data['header'] ?? [];
        $lines  = $data['lines']  ?? [];

        if (empty($header) || empty($lines)) {
            return response()->json(['error' => 'Header or lines missing'], 422);
        }

        // ── header fields ─────────────────────────────────────────────────────
        $posWindowId     = $header['posWindowId'];      // timestamp batch id
        $storeCode       = $header['storeCode'];        // branch code
        $invoiceNumber   = $header['invoiceNumber'];
        $transactionDate = $header['transactionDate'];
        $invoiceTotal    = $header['invoiceTotal'];
        $taxTotal        = $header['taxTotal'];
        $crossReference  = $header['crossReference'];
        $receiptCount    = $header['receiptCount'];

        // ── payment fields ────────────────────────────────────────────────────
        $receiptNumber  = $header['payment']['receiptNumber'];
        $paymentMethod  = $header['payment']['method'];
        $paymentBreakup = $header['payment']['breakup'];
        $paymentTotal   = $header['payment']['total'];

        $transactionDateOnly = date('Y-m-d', strtotime($transactionDate));

        // ── 3. Financial year se sl_head table name ───────────────────────────
        $currentYear  = date('Y');
        $currentMonth = date('m');

        if ($currentMonth >= 4) {
            $financialYear = $currentYear . '-' . ($currentYear + 1);
        } else {
            $financialYear = ($currentYear - 1) . '-' . $currentYear;
        }

        $tableSuffix = str_replace('-', '', $financialYear);
        $headTable   = "sl_head{$tableSuffix}";

        // ── 4. Batch ID — posWindowId timestamp hai ───────────────────────────
        $batchId = (int) $posWindowId;

        // ── 5. Duplicate check — batch_id + branch_code se exact check ────────
        $alreadyPushed = DB::connection('sqlsrv')
            ->table($headTable)
            ->where('batch_id', $batchId)
            ->where('branch_code', $storeCode)
            ->where('oracle_sync_status', 1)
            ->exists();

        if ($alreadyPushed) {
            return response()->json([
                'success' => false,
                'message' => "Batch {$batchId} for branch {$storeCode} already pushed to Oracle",
            ]);
        }

        // ── 6. Payment breakup parse karo ─────────────────────────────────────
        // "Cash:258;Card:991;Upi:209;Credit note:500"
        $upiReceived  = 10;
        $cardReceived = 10;
        $cashReceived = 10;
 
        foreach (explode(';', $paymentBreakup) as $part) {
            [$mode, $amount] = array_pad(explode(':', $part), 2, 0);
            $mode   = strtolower(trim($mode));
            $amount = floatval($amount);

            if ($mode === 'upi')  $upiReceived  += $amount;
            if ($mode === 'card') $cardReceived += $amount;
            if ($mode === 'cash') $cashReceived += $amount;
        }

        // ── 7a. Fields common to BOTH header and line tables ──────────────────
        $sharedFields = [
            'TRANSACTION_TYPE'   => 'Invoice',
            'ACCOUNTING_DATE'    => $transactionDateOnly,
            'TRANSACTION_NUMBER' => $posWindowId,
            'POS_LOG_ID'         => $batchId,
        ];

        $oracleConn = DB::connection('oracle');

        // ── 8. Header table insert — XX_AR_INVOICE_STG (23 columns) ──────────
        try {
            $oracleConn->table('XX_AR_INVOICE_STG')->insert(array_merge($sharedFields, [
                'BUSINESS_UNIT'           => 'M99 BU',
                'TRANSACTION_SOURCE'      => 'POS_SOURCE',
                'BILL_TO_CUSTOMER_NUMBER' => $storeCode,
                'TRANSACTION_DATE'        => $transactionDateOnly,
                'INVOICE_CURRENCY_CODE'   => 'INR',
                'BILL_TO_SITE'            => $storeCode,
                'PAYMENT_TERMS'           => 'IMMEDIATE',
                'UPI_RECEIVED'            => $upiReceived,
                'CASH_RECEIVED'           => $cashReceived,
                'CARD_RECEIVED'           => $cardReceived,
                'INVOICE_CREATED'         => null, // TODO: value confirm karo
                'INVOICE_DEPLETED'        => null, // TODO: value confirm karo
                'ERROR_MESSAGE'           => null, // TODO: value confirm karo
                'REFUND_AMOUNT'           => null, // TODO: value confirm karo
                // 'INSTANCE_ID'             => null, // TODO: value confirm karo
                'ORGANIZATION_NAME'       => null, // TODO: value confirm karo
                'AMOUNT'                  => $invoiceTotal,
                'REMAINING_AMOUNT'        => null, // TODO: value confirm karo
                'SETTALED_FLAG'           => null, // TODO: value confirm karo
            ]));
        } catch (\Exception $e) {
            Log::error('Oracle Header Insert Failed', [
                'batchId'    => $batchId,
                'branchCode' => $storeCode,
                'error'      => $e->getMessage(),
            ]);

            DB::connection('sqlsrv')
                ->table($headTable)
                ->where('branch_code', $storeCode)
                ->where('oracle_sync_status', 0)
                ->update([
                    'oracle_sync_status'  => 2,
                    'oracle_last_sync_at' => now(),
                    'batch_id'            => $batchId,
                ]);

            return response()->json([
                'error'      => 'Oracle header insert failed',
                'branch'     => $storeCode,
                'message'    => $e->getMessage(),
            ], 500);
        }

        // ── 9. Lines table insert — XX_AR_INVOICE_STG_LINES (27 columns) ─────
        $linesFailed = [];

        foreach ($lines as $line) {
            try {
                $oracleConn->table('XX_AR_INVOICE_STG_LINES')->insert(array_merge($sharedFields, [
                    'ITEM_NUMBER'                  => $line['itemNumber'],
                    'DESCRIPTION'                  => $line['description'],
                    'LINE_NUMBER'                  => $line['lineNumber'],
                    'QUANTITY'                     => (float) $line['quantity'],
                    'UNIT_SELLING_PRICE'           => $line['unitSellingPrice'],
                    'UNIT_OF_MEASURE'              => $line['uom'],
                    'ACCOUNT_CLASS'                => 'Revenue',
                    'ACCOUNT_COMBINATION'          => null,
                    'SUBINVENTORY_STORE'           => null, // TODO: value confirm karo
                    'LOCATOR'                      => null, // TODO: value confirm karo
                    'LINE_DEPLETED'                => null, // TODO: value confirm karo
                    'ERROR_MESSAGE'                => null, // TODO: value confirm karo
                    'LOT_NUMBER'                   => null, // TODO: value confirm karo
                    // 'INSTANCE_ID'                  => null, // TODO: value confirm karo
                    'IGST_RATE_CODE'               => null, // TODO: value confirm karo
                    'SGST_RATE_CODE'               => null, // TODO: value confirm karo
                    'CGST_RATE_CODE'               => null, // TODO: value confirm karo
                    'IGST_AMOUNT'                  => null, // TODO: value confirm karo
                    'CGST_AMOUNT'                  => null, // TODO: value confirm karo
                    'SGST_AMOUNT'                  => null, // TODO: value confirm karo
                    'MEMO_LINE_NAME'               => null, // TODO: value confirm karo
                    'MEMO_LINE_ITEM_NUMBER'        => null, // TODO: value confirm karo
                    'MEMO_LINE_ITEM_CATEGORY_CODE' => null, // TODO: value confirm karo
                ]));
            } catch (\Exception $e) {
                Log::error('Oracle Line Insert Failed', [
                    'batchId'    => $batchId,
                    'branchCode' => $storeCode,
                    'lineNumber' => $line['lineNumber'] ?? '?',
                    'itemNumber' => $line['itemNumber'] ?? '?',
                    'error'      => $e->getMessage(),
                ]);
                $linesFailed[] = $line['lineNumber'] ?? '?';
            }
        }

        // ── 10. Lines mein kuch fail hue ─────────────────────────────────────
        if (!empty($linesFailed)) {
            DB::connection('sqlsrv')
                ->table($headTable)
                ->where('branch_code', $storeCode)
                ->where('oracle_sync_status', 0)
                ->update([
                    'oracle_sync_status'  => 2,
                    'oracle_last_sync_at' => now(),
                    'batch_id'            => $batchId,
                ]);

            return response()->json([
                'error'        => 'Some lines failed to insert in Oracle',
                'branch'       => $storeCode,
                'failed_lines' => $linesFailed,
                'batch_id'     => $batchId,
            ], 500);
        }

        // ── 11. Success — oracle_sync_status = 1, oracle_last_sync_at = now ──
        try {
            $currentHour = (int) date('H');
            $ranges = [];
            for ($i = 2; $i >= 0; $i--) {
                $h = $currentHour - $i;
                if ($h < 0) $h += 24;
                $ranges[] = $h . '-' . ($h + 1);
            }

            DB::connection('sqlsrv')
                ->table($headTable)
                ->where('branch_code', $storeCode)
                ->whereIn('hour_range', $ranges)
                ->where('oracle_sync_status', 0)
                ->update([
                    'oracle_sync_status'  => 1,
                    'oracle_last_sync_at' => now(),
                    'batch_id'            => $batchId,
                ]);

        } catch (\Exception $e) {
            Log::error('SQL Server Oracle Flag Update Failed', [
                'batchId'    => $batchId,
                'branchCode' => $storeCode,
                'error'      => $e->getMessage(),
            ]);

            return response()->json([
                'warning'      => 'Oracle insert OK but SQL Server flag update failed',
                'branch'       => $storeCode,
                'batch_id'     => $batchId,
                'lines_pushed' => count($lines),
                'message'      => $e->getMessage(),
            ], 207);
        }

        // ── 12. Success response ──────────────────────────────────────────────
        return response()->json([
            'success'      => true,
            'batch_id'     => $batchId,
            'branch'       => $storeCode,
            'lines_pushed' => count($lines),
            'payment'      => [
                'method'  => $paymentMethod,
                'breakup' => $paymentBreakup,
                'total'   => $paymentTotal,
                'upi'     => $upiReceived,
                'card'    => $cardReceived,
                'cash'    => $cashReceived,
            ],
            'message'      => 'Invoices pushed to Oracle ADB successfully',
        ]);
    }

    public function triggerPush(Request $request)
    {
        // ── 1. getInvoices — branch wise payloads array aayega ───────────────
        $invoiceController = new \App\Http\Controllers\Api\PosTransactionController();
        $invoiceResponse   = $invoiceController->getInvoices($request);
        $invoiceData       = json_decode($invoiceResponse->getContent(), true);

        // ── 2. Koi pending data nahi ─────────────────────────────────────────
        if (empty($invoiceData['data'])) {
            return response()->json([
                'success' => false,
                'message' => $invoiceData['message'] ?? 'No pending invoices found',
            ]);
        }

        // ── 3. Har branch ke liye alag pushInvoices call karo ─────────────────
        $results = [];

        foreach ($invoiceData['data'] as $branchPayload) {

            $branchCode = $branchPayload['header']['storeCode'] ?? 'unknown';

            $pushRequest = Request::create(
                '/api/oracle/push-invoices',
                'POST',
                [],
                [],
                [],
                [],
                json_encode(['data' => $branchPayload])
            );
            $pushRequest->headers->set('Content-Type', 'application/json');

            $response = $this->pushInvoices($pushRequest);
            $responseData = json_decode($response->getContent(), true);

            $results[] = [
                'branch'   => $branchCode,
                'batch_id' => $responseData['batch_id'] ?? null,
                'success'  => $responseData['success'] ?? false,
                'message'  => $responseData['message'] ?? $responseData['error'] ?? '',
            ];
        }

        // ── 4. Summary response ───────────────────────────────────────────────
        $successCount = count(array_filter($results, fn($r) => $r['success']));
        $totalCount   = count($results);

        return response()->json([
            'success'        => $successCount === $totalCount,
            'branches_total' => $totalCount,
            'branches_ok'    => $successCount,
            'branches_failed'=> $totalCount - $successCount,
            'results'        => $results,
        ]);
    }
}