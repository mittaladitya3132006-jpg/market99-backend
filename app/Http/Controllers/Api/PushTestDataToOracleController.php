<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;

/**
 * ── TEST-DATA-TO-ORACLE MIGRATION CONTROLLER ─────────────────────────────
 * Purpose: Jo dummy/test data hum MSSQL test tables (XX_AR_INVOICE_STG /
 * XX_AR_INVOICE_STG_LINES) me daal chuke h, usko yaha se uthake REAL Oracle
 * ADB me push karta h. 
 *
 * Source: MSSQL (sqlsrv) — apna test table
 * Destination: Oracle (oracle) — asli Oracle staging table
 *
 * NOTE: Ye sirf abhi ke testing phase ke liye h. Jab live jaana ho, source
 * MSSQL test table ki jagah sl_head (asli POS head table) ho jayega —
 * us waqt ye controller retire ho jayega aur OracleInvoicePushController
 * (jo POS payload leke directly Oracle me insert karta h) use hoga.
 * ─────────────────────────────────────────────────────────────────────────
 */
class PushTestDataToOracleController extends Controller
{
    public function pushPendingToOracle(Request $request)
    {
        set_time_limit(300);

        putenv('TNS_ADMIN=D:/oracle/wallet/adb_wallet');

        $mssql  = DB::connection('sqlsrv');
        $oracle = DB::connection('oracle');

        // ── 1. MSSQL test table se pending headers uthao ────────────────
        // (INVOICE_CREATED = 'N' ya NULL matlab abhi tak Oracle me push
        // nahi hua — manually xlsx se insert ki hui rows me ye column
        // NULL/blank tha, isliye NULL ko bhi pending treat kar rahe h)
        $pendingHeaders = $mssql->table('XX_AR_INVOICE_STG')
            ->where(function ($q) {
                $q->where('INVOICE_CREATED', 'N')
                  ->orWhereNull('INVOICE_CREATED');
            })
            ->get();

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
                // ── 2. Header ke exact Oracle-matching 23 columns nikaalo ──
                // (ID/CREATED_AT jaise MSSQL-only tracking columns exclude)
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
                    'INVOICE_CREATED'         => '', // Oracle khud process karke apni taraf se 'Y' karega
                    'INVOICE_DEPLETED'        => '',
                    'ERROR_MESSAGE'           => '',
                    'REFUND_AMOUNT'           => (float) $header->REFUND_AMOUNT,
                    'INSTANCE_ID'             => '',
                    'ORGANIZATION_NAME'       => $header->ORGANIZATION_NAME,
                    'AMOUNT'                  => (float) $header->AMOUNT,
                    'REMAINING_AMOUNT'        => (float) $header->REMAINING_AMOUNT,
                    'SETTALED_FLAG'           => '',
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
                $lines = $mssql->table('XX_AR_INVOICE_STG_LINES')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->get();

                $lineRows = [];
                foreach ($lines as $line) {
                    $lineRows[] = [
                        'TRANSACTION_TYPE'              => $line->TRANSACTION_TYPE,
                        'ACCOUNTING_DATE'                => $line->ACCOUNTING_DATE,
                        'TRANSACTION_NUMBER'             => $line->TRANSACTION_NUMBER,
                        'ITEM_NUMBER'                     => $line->ITEM_NUMBER,
                        'DESCRIPTION'                     => $line->DESCRIPTION,
                        'LINE_NUMBER'                     => (float) $line->LINE_NUMBER,
                        'QUANTITY'                        => $line->QUANTITY,
                        'UNIT_SELLING_PRICE'              => (float) $line->UNIT_SELLING_PRICE,
                        'UNIT_OF_MEASURE'                 => $line->UNIT_OF_MEASURE,
                        'ACCOUNT_CLASS'                   => $line->ACCOUNT_CLASS,
                        'ACCOUNT_COMBINATION'             => '',
                        'POS_LOG_ID'                      => $line->POS_LOG_ID,
                        'SUBINVENTORY_STORE'              => $line->SUBINVENTORY_STORE,
                        'LOCATOR'                         => $line->LOCATOR,
                        'LINE_DEPLETED'                   => '',
                        'ERROR_MESSAGE'                   => '',
                        'LOT_NUMBER'                      => $line->LOT_NUMBER,
                        'INSTANCE_ID'                     => '',
                        'IGST_RATE_CODE'                  => $line->IGST_RATE_CODE,
                        'SGST_RATE_CODE'                  => $line->SGST_RATE_CODE,
                        'CGST_RATE_CODE'                  => $line->CGST_RATE_CODE,
                        'IGST_AMOUNT'                     => (float) $line->IGST_AMOUNT,
                        'CGST_AMOUNT'                     => (float) $line->CGST_AMOUNT,
                        'SGST_AMOUNT'                     => (float) $line->SGST_AMOUNT,
                        'MEMO_LINE_NAME'                  => $line->MEMO_LINE_NAME,
                        'MEMO_LINE_ITEM_NUMBER'           => $line->MEMO_LINE_ITEM_NUMBER,
                        'GLOBAL_DISCOUNT'    => '0',
                        'STORE_DISCOUNT'    => '0',
                        'SUPER_SAVER'    => '0',
                        'DISCOUNT_COUPON'    => '0',
                        'FUTURE_DISCOUNT'    => '0',
                    ];
                }

                // ── 6. Lines Oracle me chunks me insert karo ────────────
                $chunkSize = 100;
                foreach (array_chunk($lineRows, $chunkSize) as $chunk) {
                    $oracle->table('XX_AR_INVOICE_STG_LINES')->insert($chunk);
                }

                // ── 7. Success — MSSQL (local test table) me flag 'Y' karo ──
                // taaki agli baar ye dobara Oracle me push na ho
                $mssql->table('XX_AR_INVOICE_STG')
                    ->where('TRANSACTION_NUMBER', $transactionNumber)
                    ->where('POS_LOG_ID', $posLogId)
                    ->update([
                        'INVOICE_CREATED'  => 'Y',
                        'INVOICE_DEPLETED' => 'Y',
                    ]);

                $mssql->table('XX_AR_INVOICE_STG_LINES')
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
                Log::error('Push Test Data To Oracle Failed', [
                    'transaction_number' => $transactionNumber,
                    'error'              => $e->getMessage(),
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