<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;

/**
 * ── CENTRAL SALE SYNC → ORACLE PUSH CONTROLLER ───────────────────────────
 * Purpose: dbo.Central_Sale_Sync_AR_Header / _AR_Line (jo hum
 * Central_Sale_Report_Sync se banate hain) — usse pending records
 * uthake REAL Oracle ADB me push karta hai.
 *
 * Source: MSSQL (sqlsrv) — Central_Sale_Sync_AR_Header / _AR_Line
 * Destination: Oracle (oracle) — XX_AR_INVOICE_STG / XX_AR_INVOICE_STG_LINES
 * ─────────────────────────────────────────────────────────────────────────
 */
class PushCentralSaleSyncToOracleController extends Controller
{
    public function pushPendingToOracle(Request $request)
    {
        set_time_limit(300);

        putenv('TNS_ADMIN=D:/oracle/wallet/adb_wallet');

        $mssql  = DB::connection('sqlsrv');
        $oracle = DB::connection('oracle');

        // ── 1. Pending headers uthao ─────────────────────────────────
        // (INVOICE_CREATED = 'N' ya NULL matlab abhi tak Oracle me push
        // nahi hua) — optional ?branch_code= aur ?date= (YYYY-MM-DD)
        // se filter kiya ja sakta hai.
        $query = $mssql->table('Central_Sale_Sync_AR_Header')
            ->where(function ($q) {
                $q->where('INVOICE_CREATED', 'N')
                  ->orWhereNull('INVOICE_CREATED');
            });

        if ($branchCode = $request->query('branch_code')) {
            $query->where('Branch_Code', $branchCode);
        }

        if ($date = $request->query('date')) {
            $query->whereDate('TRANSACTION_DATE', $date);
        }

        $pendingHeaders = $query->get();

        if ($pendingHeaders->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'There is no pending bill found...',
            ]);
        }

        $results = [];

        foreach ($pendingHeaders as $header) {

            $transactionNumber = $header->TRANSACTION_NUMBER;
            $posLogId           = $header->POS_LOG_ID;

            try {
                // ── 2. Header ke Oracle-matching columns nikaalo ────────
                $headerData = [
                    'BUSINESS_UNIT'           => $header->BUSINESS_UNIT,
                    'TRANSACTION_SOURCE'      => $header->TRANSACTION_SOURCE,
                    'TRANSACTION_TYPE'        => $header->TRANSACTION_TYPE,
                    'BILL_TO_CUSTOMER_NUMBER' => $header->BILL_TO_CUSTOMER_NUMBER,
                    'TRANSACTION_DATE'        => $header->TRANSACTION_DATE,
                    'INVOICE_CURRENCY_CODE'   => $header->INVOICE_CURRENCY_CODE,
                    'ACCOUNTING_DATE'         => $header->ACCOUNTING_DATE,
                    'BILL_TO_SITE'            => $header->BILL_TO_SITE,
                    'PAYMENT_TERMS'           => $header->PAYMENT_TERMS,
                    'TRANSACTION_NUMBER'      => $header->TRANSACTION_NUMBER,
                    'UPI_RECEIVED'            => (float) $header->UPI_RECEIVED,
                    'CASH_RECEIVED'           => (float) $header->CASH_RECEIVED,
                    'CARD_RECEIVED'           => (float) $header->CARD_RECEIVED,
                    'POS_LOG_ID'              => $header->POS_LOG_ID,
                    'INVOICE_CREATED'         => null, 
                    'INVOICE_DEPLETED'        => null,
                    'ERROR_MESSAGE'           => null,
                    'REFUND_AMOUNT'           => (float) $header->REFUND_AMOUNT,
                    'ROUND_OFF'               => (float) $header->ROUND_OFF_AMOUNT,
                    // 'INSTANCE_ID'             => null,
                    'ORGANIZATION_NAME'       => $header->ORGANIZATION_NAME,
                    'AMOUNT'                  => (float) $header->AMOUNT,
                    'REMAINING_AMOUNT'        => (float) $header->REMAINING_AMOUNT,
                    'ORGANIZATION_ID'        => $header->ORGANIZATION_ID,
                    'SETTALED_FLAG'           => null,
                ];

                // ── 3. Duplicate check — Oracle me already exist to nahi karta ──
                $alreadyInOracle = $oracle->table('XX_AR_INVOICE_STG')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->exists();

                if ($alreadyInOracle) {
                    $results[] = [
                        'transaction_number' => $transactionNumber,
                        'success'  => false,
                        'message'  => 'Already exists in Oracle — skipped',
                    ];
                    continue;
                }

                // ── 4. Header Oracle me insert karo ─────────────────────
                $oracle->table('XX_AR_INVOICE_STG')->insert($headerData);

                // ── 5. Matching lines MSSQL se uthao ────────────────────
                $lines = $mssql->table('Central_Sale_Sync_AR_Line')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->get();

                $lineRows = [];
                foreach ($lines as $line) {
                    $lineRows[] = [
                        'TRANSACTION_TYPE'        => $line->TRANSACTION_TYPE,
                        'ACCOUNTING_DATE'         => $line->ACCOUNTING_DATE,
                        'TRANSACTION_NUMBER'      => $line->TRANSACTION_NUMBER,
                        'ITEM_NUMBER'             => $line->ITEM_NUMBER,
                        'DESCRIPTION'             => $line->DESCRIPTION,
                        'LINE_NUMBER'             => (float) $line->LINE_NUMBER,
                        'QUANTITY'                => $line->QUANTITY,
                        'UNIT_SELLING_PRICE'      => (float) $line->UNIT_SELLING_PRICE,
                        'UNIT_OF_MEASURE'         => $line->UNIT_OF_MEASURE,
                        'ACCOUNT_CLASS'           => $line->ACCOUNT_CLASS,
                        'ACCOUNT_COMBINATION'     => null,
                        'POS_LOG_ID'              => $line->POS_LOG_ID,
                        'SUBINVENTORY_STORE'      => $line->SUBINVENTORY_STORE,
                        'LOCATOR'                 => $line->LOCATOR,
                        'LINE_DEPLETED'           => null,
                        'ERROR_MESSAGE'           => null,
                        'LOT_NUMBER'              => $line->LOT_NUMBER,
                        // 'INSTANCE_ID'             => null,
                        'IGST_RATE_CODE'          => $line->IGST_RATE_CODE,
                        'SGST_RATE_CODE'          => $line->SGST_RATE_CODE,
                        'CGST_RATE_CODE'          => $line->CGST_RATE_CODE,
                        'IGST_AMOUNT'             => (float) $line->IGST_AMOUNT,
                        'CGST_AMOUNT'             => (float) $line->CGST_AMOUNT,
                        'SGST_AMOUNT'             => (float) $line->SGST_AMOUNT,
                        'MEMO_LINE_NAME'          => $line->MEMO_LINE_NAME,
                        'MEMO_LINE_ITEM_NUMBER'   => $line->MEMO_LINE_ITEM_NUMBER,
                        'MEMO_LINE_ITEM_CATEGORY_CODE' => $line->MEMO_LINE_ITEM_CATEGORY_CODE,
                        'GLOBAL_DISCOUNT'         => (float) $line->GLOBAL_DISCOUNT,
                        'STORE_DISCOUNT'          => (float) $line->STORE_DISCOUNT,
                        'SUPER_SAVER'             => (float) $line->SUPER_SAVER,
                        'DISCOUNT_COUPON'         => (float) $line->DISCOUNT_SAVER,
                        'FUTURE_DISCOUNT'         => (float) $line->FUTURE_DISCOUNT,
                        'ROUND_OFF'               => (float) $line->ROUND_OFF_AMOUNT,
                    ];
                }

                // ── 6. Lines Oracle me chunks me insert karo ────────────
                $chunkSize = 100;
                foreach (array_chunk($lineRows, $chunkSize) as $chunk) {
                    $oracle->table('XX_AR_INVOICE_STG_LINES')->insert($chunk);
                }

                // ── 7. Success — MSSQL (source table) me flag 'Y' karo ──
                // taaki agli baar ye dobara Oracle me push na ho
                $mssql->table('Central_Sale_Sync_AR_Header')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->update([
                        'INVOICE_CREATED'  => 'Y',
                        'INVOICE_DEPLETED' => 'Y',
                    ]);

                $mssql->table('Central_Sale_Sync_AR_Line')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->update([
                        'LINE_DEPLETED' => 'Y',
                    ]);

                $results[] = [
                    'transaction_number' => $transactionNumber,
                    'success'      => true,
                    'lines_pushed' => count($lineRows),
                    'message'      => 'Pushed to Oracle successfully',
                ];

            } catch (\Exception $e) {
                Log::error('Push Central Sale Sync To Oracle Failed', [
                    'transaction_number' => $transactionNumber,
                    'error'              => $e->getMessage(),
                ]);

                // Record the error on our side so it's visible for
                // investigation/retry — this row's INVOICE_CREATED
                // stays NULL, so the next run will pick it up again.
                $mssql->table('Central_Sale_Sync_AR_Header')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->update([
                        'ERROR_MESSAGE' => substr($e->getMessage(), 0, 500),
                    ]);

                $results[] = [
                    'transaction_number' => $transactionNumber,
                    'success' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        $successCount = count(array_filter($results, fn($r) => $r['success']));

        return response()->json([
            'success'        => true,
            'total_invoices' => count($results),
            'pushed_ok'      => $successCount,
            'pushed_failed'  => count($results) - $successCount,
            'results'        => $results,
        ]);
    }
}