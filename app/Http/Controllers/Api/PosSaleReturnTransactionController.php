<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Jobs\ProcessPosTransaction;
class PosSaleReturnTransactionController extends Controller
{
    public function push(Request $request)
    {
        $user = $request->user();

        // public route case fallback
        if (!$user) {
            $user = (object)[
                'id' => $request->input('user_id') ?? 0
            ];
        }

        try {
            /* ===============================
               VALIDATION
            =============================== */
            $request->validate([
                'invoice_no'      => 'required',
                'branch'          => 'required',
                'counter'         => 'required',
                'financial_year'  => 'required',
                'fin_year'        => 'required',
                'month_range'     => 'required',
                'hour_range'      => 'required',
                'user_id'         => 'nullable',

                'summary'                 => 'required|array',
                'summary.qty'             => 'required',
                'summary.total'           => 'required',
                'summary.total_tax'       => 'required',
                'summary.total_discount'  => 'nullable',

                'cart'                    => 'required|array|min:1',
                'cart.*.item_code'        => 'required_without:cart.*.itemCode',
                'cart.*.itemCode'         => 'required_without:cart.*.item_code',
                'cart.*.item_name'        => 'required_without:cart.*.itemName',
                'cart.*.itemName'         => 'required_without:cart.*.item_name',
                'cart.*.print_desc'       => 'required_without:cart.*.printDesc',
                'cart.*.printDesc'        => 'required_without:cart.*.print_desc',
                'cart.*.qty'              => 'required',
                'cart.*.rate'             => 'required',
                'cart.*.tax_percent'      => 'required_without:cart.*.tax',
                'cart.*.tax'              => 'required_without:cart.*.tax_percent',
                'cart.*.subtotal'         => 'required',
                'cart.*.scanned_at'       => 'required_without:cart.*.pos_scanned_at',
                'cart.*.pos_scanned_at'   => 'required_without:cart.*.scanned_at',

                'payments'                => 'required|array|min:1',
                'payments.*.mode'         => 'required',
                'payments.*.amount'       => 'required',

                'customer_id'             => 'nullable',
                'device_uid'              => 'nullable|string',
                'pos_bill_saved_at'       => 'required_without:created_at',
                'created_at'             => 'required_without:pos_bill_saved_at',
            ]);

            $branch        = (string) $request->input('branch');
            $terminal_code = (string) $request->input('counter');
            $userId        = $request->input('user_id') ?? 0;

            /* ===============================
               GET ACTIVE SESSION (FY SAFETY)
            =============================== */
            $sessionQuery = DB::table('pos_user_sessions')
                ->where('user_id', $user->id ?? $request->input('user_id'))
                ->where('branch_code', $branch)
                ->where('terminal_code', $terminal_code)
                ->where('active', 1)
                ->orderByDesc('id');

            if ($request->filled('device_uid')) {
                $sessionQuery->where('device_uid', $request->input('device_uid'));
            }

            $session = $sessionQuery->first();

            if (!$session || empty($session->fy_code)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Active session / FY not found'
                ], 422);
            }

            $fyCode = preg_replace('/\D/', '', (string) $session->fy_code);

            if (strlen($fyCode) !== 8) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid fy_code'
                ], 422);
            }

            $headTable = "sl_head{$fyCode}";
            $tranTable = "sl_transaction{$fyCode}";
            $mpmTable  = "sl_mpm{$fyCode}";

            foreach ([$headTable, $tranTable, $mpmTable] as $t) {
                if (!DB::getSchemaBuilder()->hasTable($t)) {
                    return response()->json([
                        'success' => false,
                        'message' => "FY table missing: {$t}"
                    ], 500);
                }
            }

            $invoiceNo     = (string) $request->input('invoice_no');
            $financialYear = (string) $request->input('financial_year');
            $finYear       = (string) $request->input('fin_year');
            $monthRange    = (string) $request->input('month_range');
            $hourRange     = (string) $request->input('hour_range');
            $userId        = $request->input('user_id') ?? 0;
            $customerId    = $request->input('customer_id') ?? null;

            $docType = $request->input('doc_type', '1');
            $mod     = $request->input('mod', 'Online');

            $serverNow = now();

            $posBillSavedRaw = $request->input('pos_bill_saved_at')
                ?? $request->input('created_at')
                ?? null;

            $posBillSavedAt = $this->safeParsePosDateTime($posBillSavedRaw);

            if (!$posBillSavedAt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid pos_bill_saved_at / created_at format'
                ], 422);
            }
            // PREPARE LIGHTWEIGHT PAYLOAD
            // ===============================
            
            // SUMMARY EXTRACTION (FIX)
            // ===============================
            $totalQty      = (float) ($request->input('summary.qty') ?? 0);
            $totalAmount   = (float) ($request->input('summary.total') ?? 0);
            $totalDiscount = (float) ($request->input('summary.total_discount') ?? 0);
            $totalTax      = (float) ($request->input('summary.total_tax') ?? 0);

            $cart = $request->input('cart', []);
            if (is_string($cart)) {
                $cart = json_decode($cart, true) ?: [];
            }
            $cart = $cart ?? [];
            // ===============================
            // PAYMENTS FIX
            // ===============================
            $payments = $request->input('payments', []);

            if (is_string($payments)) {
                $payments = json_decode($payments, true) ?: [];
            }

            $payments = $payments ?? [];

            $jobPayload = [
                'invoice_no' => $invoiceNo,
                'fy_code'    => $session->fy_code,

                'head' => [
                    'invoice_no'        => $invoiceNo,
                    'branch_code'       => $branch,
                    'terminal_code'     => $terminal_code,
                    'user_id'           => (int) $userId,
                    'customer_id'       => $customerId ?? 0,
                    'financial_year'    => $financialYear,
                    'fin_year'          => $finYear,
                    'fy_code'           => $session->fy_code,
                    'month_range'       => $monthRange,
                    'hour_range'        => $hourRange,
                    'pos_bill_saved_at' => $posBillSavedAt,
                    'total_qty'         => $totalQty,
                    'total_amount'      => $totalAmount,
                    'total_discount'    => $totalDiscount,
                    'total_tax'         => $totalTax,
                    'print_status'      => 'pending',
                    'print_count'       => 0,
                    'synced'            => 1,
                    'doc_type'          => $docType,
                    'mod'               => $mod,
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],

                'items' => collect($cart)->map(function ($item) use ($invoiceNo, $branch, $terminal_code, $financialYear, $finYear, $session, $monthRange, $hourRange, $customerId, $posBillSavedAt) {
                    return [
                        'invoice_no'        => $invoiceNo,
                        'branch_code'       => $branch,
                        'terminal_code'     => $terminal_code,
                        'customer_id'       => $customerId,
                        'financial_year'    => $financialYear,
                        'fin_year'          => $finYear,
                        'fy_code'           => $session->fy_code,
                        'month_range'       => $monthRange,
                        'hour_range'        => $hourRange,
                        'item_code'         => $item['item_code'] ?? $item['itemCode'],
                        'item_name'         => $item['item_name'] ?? $item['itemName'],
                        'print_desc'        => $item['print_desc'] ?? $item['printDesc'],
                        'qty'               => (float) $item['qty'],
                        'rate'              => (float) $item['rate'],
                        'tax_percent'       => (float) ($item['tax_percent'] ?? $item['tax']),
                        'subtotal'          => (float) $item['subtotal'],
                        'pos_bill_saved_at' => $posBillSavedAt,
                        'created_at'        => now(),
                        'updated_at'        => now(),
                    ];
                })->toArray(),

                'payments' => collect($payments)->map(function ($payment) use (
                    $invoiceNo, $branch, $terminal_code, $financialYear,
                    $finYear, $session, $monthRange, $hourRange, $customerId, $posBillSavedAt
                ) {
                    $edc  = $payment['edc'] ?? null;
                    $mode = strtolower((string) ($payment['mode'] ?? 'cash'));

                    return [
                        'invoice_no'            => $invoiceNo,
                        'branch_code'           => $branch,
                        'terminal_code'         => $terminal_code,
                        'financial_year'        => $financialYear,
                        'customer_id'           => $customerId,
                        'fin_year'              => $finYear,
                        'fy_code'               => $session->fy_code,
                        'month_range'           => $monthRange,
                        'hour_range'            => $hourRange,

                        'mode'                  => $mode,
                        'amount'                => (float) ($payment['amount'] ?? 0),

                        // 🔥 EDC
                        'edc_terminal_id'       => is_array($edc) ? ($edc['edc_terminal_id'] ?? null) : null,
                        'edc_tid'               => is_array($edc) ? ($edc['tid'] ?? null) : null,
                        'edc_mid'               => is_array($edc) ? ($edc['mid'] ?? null) : null,
                        'upi_vpa'               => ($mode === 'upi' && is_array($edc)) ? ($edc['vpa'] ?? null) : null,

                        // 🔥 PAYTM FIELDS (MAIN FIX)
                        'paytm_merchant_txn_id' => $payment['paytm_merchant_txn_id'] ?? null,
                        'paytm_order_id'        => $payment['paytm_order_id'] ?? null,
                        'paytm_rrn'             => $payment['paytm_rrn'] ?? null,
                        'paytm_response_code'   => $payment['paytm_response_code'] ?? null,
                        'paytm_response_msg'    => $payment['paytm_response_msg'] ?? null,

                        'rrn'                   => $payment['rrn'] ?? null,
                        'auth_code'             => $payment['auth_code'] ?? null,
                        'card_last4'            => $payment['card_last4'] ?? null,

                        'status'                => $payment['status'] ?? 'success',

                        'pos_created_at'        => $posBillSavedAt,
                        'pos_bill_saved_at'     => $posBillSavedAt,

                        'created_at'            => now(),
                        'updated_at'            => now(),
                    ];
                })->toArray(),
            ];
            ProcessPosTransaction::dispatch($jobPayload)->onQueue('pos_transactions');

            return response()->json([
                'success' => true,
                'message' => 'Queued for processing'
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'VALIDATION_ERROR',
                'message'    => 'Validation failed',
                'errors'     => $e->errors(),
            ], 422);
        } catch (QueryException $e) {
            return response()->json([
                'success'          => false,
                'error_type'       => 'DATABASE_ERROR',
                'sql_state'        => $e->errorInfo[0] ?? null,
                'mysql_error_code' => $e->errorInfo[1] ?? null,
                'message'          => $e->errorInfo[2] ?? $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Parse POS datetime strings like:
     * - 2026-02-27T15:10:22+05:30
     * - 2026-02-27 15:10:22
     * Returns Y-m-d H:i:s or null
     */
    private function safeParsePosDateTime($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function pushFailedSync(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        try {
            $request->validate([
                'local_queue_id'           => 'nullable',
                'ref_id'                   => 'required',
                'type'                     => 'required',
                'payload'                  => 'required',
                'local_status'             => 'nullable',
                'retry_count'              => 'required',
                'error_message'            => 'nullable',
                'branch_code'              => 'nullable',
                'terminal_code'            => 'nullable',
                'user_id'                  => 'nullable',
                'customer_id'              => 'nullable',
                'invoice_no'               => 'nullable',
                'failed_reason'            => 'nullable',
                'archived_from_device_uid' => 'nullable|string',
            ]);

            $exists = DB::table('pos_failed_sync_queue')
                ->where('ref_id', $request->input('ref_id'))
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => true,
                    'message' => 'Already archived'
                ]);
            }

            DB::table('pos_failed_sync_queue')->insert([
                'local_queue_id'           => $request->input('local_queue_id'),
                'ref_id'                   => $request->input('ref_id'),
                'type'                     => $request->input('type'),
                'payload'                  => is_string($request->input('payload'))
                    ? $request->input('payload')
                    : json_encode($request->input('payload')),
                'local_status'             => $request->input('local_status'),
                'retry_count'              => (int) $request->input('retry_count'),
                'error_message'            => $request->input('error_message'),
                'branch_code'              => $request->input('branch_code'),
                'terminal_code'            => $request->input('terminal_code'),
                'user_id'                  => $request->input('user_id'),
                'customer_id'              => $request->input('customer_id'),
                'invoice_no'               => $request->input('invoice_no'),
                'failed_reason'            => $request->input('failed_reason'),
                'archived_from_device_uid' => $request->input('archived_from_device_uid'),
                'archived_at'              => now(),
                'created_at'               => now(),
                'updated_at'               => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Failed sync archived successfully'
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'VALIDATION_ERROR',
                'message'    => 'Validation failed',
                'errors'     => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json([
                'success'          => false,
                'error_type'       => 'DATABASE_ERROR',
                'sql_state'        => $e->errorInfo[0] ?? null,
                'mysql_error_code' => $e->errorInfo[1] ?? null,
                'message'          => $e->errorInfo[2] ?? $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    public function failedSyncList(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated'
            ], 401);
        }

        try {
            $query = DB::table('pos_failed_sync_queue')
                ->select(
                    'id', 'local_queue_id', 'ref_id', 'type', 'payload',
                    'local_status', 'retry_count', 'error_message',
                    'branch_code', 'terminal_code', 'user_id', 'customer_id',
                    'invoice_no', 'failed_reason', 'archived_from_device_uid',
                    'synced_to_main', 'synced_to_main_at', 'archived_at',
                    'created_at', 'updated_at'
                )
                ->orderByDesc('id');

            if ($request->filled('ref_id')) {
                $query->where('ref_id', 'like', '%' . $request->input('ref_id') . '%');
            }
            if ($request->filled('invoice_no')) {
                $query->where('invoice_no', 'like', '%' . $request->input('invoice_no') . '%');
            }
            if ($request->filled('branch_code')) {
                $query->where('branch_code', $request->input('branch_code'));
            }

            $limit = (int) ($request->input('limit') ?? 100);
            if ($limit <= 0 || $limit > 500) $limit = 100;

            $rows = $query->limit($limit)->get();

            return response()->json([
                'success' => true,
                'data'    => $rows
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    public function updateFailedSync(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        try {
            $request->validate([
                'payload'       => 'required',
                'error_message' => 'nullable',
                'failed_reason' => 'nullable',
            ]);

            $row = DB::table('pos_failed_sync_queue')->where('id', $id)->first();

            if (!$row) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }

            if ((int) $row->synced_to_main === 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Already synced to main tables. Edit not allowed.'
                ], 422);
            }

            DB::table('pos_failed_sync_queue')->where('id', $id)->update([
                'payload' => is_string($request->input('payload'))
                    ? $request->input('payload')
                    : json_encode($request->input('payload')),
                'error_message' => $request->input('error_message'),
                'failed_reason' => $request->input('failed_reason'),
                'updated_at'    => now(),
            ]);

            return response()->json(['success' => true, 'message' => 'Failed sync row updated successfully']);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false, 'error_type' => 'VALIDATION_ERROR',
                'message' => 'Validation failed', 'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false, 'error_type' => 'SERVER_ERROR', 'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function deleteFailedSync(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        try {
            $row = DB::table('pos_failed_sync_queue')->where('id', $id)->first();

            if (!$row) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }

            if ((int) $row->synced_to_main === 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Already synced to main tables. Delete not allowed.'
                ], 422);
            }

            DB::table('pos_failed_sync_queue')->where('id', $id)->delete();

            return response()->json(['success' => true, 'message' => 'Failed sync row deleted successfully']);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false, 'error_type' => 'SERVER_ERROR', 'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function resyncFailedSync(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        try {
            $archiveRow = DB::table('pos_failed_sync_queue')->where('id', $id)->first();

            if (!$archiveRow) {
                return response()->json(['success' => false, 'message' => 'Record not found'], 404);
            }

            if ((int) $archiveRow->synced_to_main === 1) {
                return response()->json(['success' => true, 'message' => 'Already synced to main tables']);
            }

            $payload = json_decode($archiveRow->payload, true);

            if (!is_array($payload)) {
                return response()->json(['success' => false, 'message' => 'Invalid archived payload'], 422);
            }

            $invoiceNo     = (string) ($payload['invoice_no'] ?? '');
            $branch        = (string) ($payload['branch'] ?? '');
            $terminal_code = (string) ($payload['counter'] ?? '');
            $financialYear = (string) ($payload['financial_year'] ?? '');
            $finYear       = (string) ($payload['fin_year'] ?? '');
            $monthRange    = (string) ($payload['month_range'] ?? '');
            $hourRange     = (string) ($payload['hour_range'] ?? '');
            $customerId    = $payload['customer_id'] ?? null;
            $userId        = $payload['user_id'] ?? 0;

            $docType = $payload['doc_type'] ?? '1';
            $mod     = $payload['mod'] ?? 'Online';

            if (!$invoiceNo || !$branch || !$terminal_code || !$financialYear || !$finYear || !$monthRange || !$hourRange) {
                return response()->json([
                    'success' => false,
                    'message' => 'Archived payload missing required fields'
                ], 422);
            }

            $session = DB::table('pos_user_sessions')
                ->where('branch_code', $branch)
                ->where('terminal_code', $terminal_code)
                ->where('active', 1)
                ->orderByDesc('id')
                ->first();

            if (!$session || empty($session->fy_code)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Active session / FY not found for archived payload'
                ], 422);
            }

            $fyCode = preg_replace('/\D/', '', (string) $session->fy_code);

            if (strlen($fyCode) !== 8) {
                return response()->json(['success' => false, 'message' => 'Invalid fy_code'], 422);
            }

            $headTable = "sl_head{$fyCode}";
            $tranTable = "sl_transaction{$fyCode}";
            $mpmTable  = "sl_mpm{$fyCode}";

            foreach ([$headTable, $tranTable, $mpmTable] as $t) {
                if (!DB::getSchemaBuilder()->hasTable($t)) {
                    return response()->json([
                        'success' => false, 'message' => "FY table missing: {$t}"
                    ], 500);
                }
            }

            $serverNow      = now();
            $posBillSavedAt = $this->safeParsePosDateTime(
                $payload['pos_bill_saved_at'] ?? $payload['created_at'] ?? null
            );

            if (!$posBillSavedAt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid pos_bill_saved_at in archived payload'
                ], 422);
            }

            DB::transaction(function () use (
                $payload, $headTable, $tranTable, $mpmTable,
                $invoiceNo, $branch, $terminal_code,
                $financialYear, $finYear, $monthRange, $hourRange,
                $customerId, $userId, $docType, $mod,
                $serverNow, $posBillSavedAt, $session, $id
            ) {
                $exists = DB::table($headTable)->where('invoice_no', $invoiceNo)->exists();

                if (!$exists) {
                    $summary = $payload['summary'] ?? [];

                    /* HEAD INSERT */
                    DB::table($headTable)->insert([
                        'invoice_no'        => $invoiceNo,
                        'branch_code'       => $branch,
                        'terminal_code'     => $terminal_code,
                        'user_id'           => (int) $userId,
                        'customer_id'       => $customerId ?? 0,
                        'financial_year'    => $financialYear,
                        'fin_year'          => $finYear,
                        'fy_code'           => (string) $session->fy_code,
                        'month_range'       => $monthRange,
                        'hour_range'        => $hourRange,
                        'pos_bill_saved_at' => $posBillSavedAt,
                        'total_qty'         => (float) ($summary['qty'] ?? 0),
                        'total_amount'      => (float) ($summary['total'] ?? 0),
                        'total_discount'    => (float) ($summary['total_discount'] ?? 0),
                        'total_tax'         => (float) ($summary['total_tax'] ?? 0),
                        'print_status'      => 'pending',
                        'print_count'       => 0,
                        'last_printed_at'   => null,
                        'synced'            => 1,
                        'doc_type'          => $docType,  // ✅
                        'mod'               => $mod,       // ✅
                        'created_at'        => $serverNow,
                        'updated_at'        => $serverNow,
                    ]);

                    /* ITEMS INSERT */
                    $cart = $payload['cart'] ?? [];
                    foreach ($cart as $item) {
                        $posScannedAt = $this->safeParsePosDateTime(
                            $item['scanned_at'] ?? $item['pos_scanned_at'] ?? $payload['pos_bill_saved_at'] ?? null
                        );
                        $itemPosCreatedAt = $this->safeParsePosDateTime(
                            $item['pos_created_at'] ?? $item['created_at']
                                ?? $item['scanned_at'] ?? $item['pos_scanned_at']
                                ?? $payload['pos_bill_saved_at']
                        );

                        DB::table($tranTable)->insert([
                            'invoice_no'        => $invoiceNo,
                            'branch_code'       => $branch,
                            'terminal_code'     => $terminal_code,
                            'customer_id'       => $customerId,
                            'financial_year'    => $financialYear,
                            'fin_year'          => $finYear,
                            'fy_code'           => (string) $session->fy_code,
                            'month_range'       => $monthRange,
                            'hour_range'        => $hourRange,
                            'item_code'         => $item['item_code'] ?? $item['itemCode'] ?? null,
                            'item_name'         => $item['item_name'] ?? $item['itemName'] ?? null,
                            'print_desc'        => $item['print_desc'] ?? $item['printDesc'] ?? null,
                            'scheme_code'       => $item['scheme_code'] ?? $item['schemeCode'] ?? ($item['scheme_group'] ?? null),
                            'qty'               => (float) ($item['qty'] ?? 0),
                            'rate'              => (float) ($item['rate'] ?? 0),
                            'tax_percent'       => (float) ($item['tax_percent'] ?? $item['tax'] ?? 0),
                            'discount'          => (float) ($item['discount'] ?? 0),
                            'subtotal'          => (float) ($item['subtotal'] ?? 0),
                            'pos_scanned_at'    => $posScannedAt,
                            'pos_bill_saved_at' => $posBillSavedAt,
                            'pos_created_at'    => $itemPosCreatedAt,
                            'created_at'        => $serverNow,
                            'updated_at'        => $serverNow,
                        ]);
                    }

                    /* PAYMENTS INSERT */
                    $payments = $payload['payments'] ?? [];
                    foreach ($payments as $payment) {
                        $edc  = $payment['edc'] ?? null;
                        $mode = strtolower((string) ($payment['mode'] ?? 'cash'));

                        $paymentPosCreatedAt = $this->safeParsePosDateTime(
                            $payment['pos_created_at'] ?? $payment['created_at']
                                ?? $payment['pos_bill_saved_at'] ?? $payload['pos_bill_saved_at']
                        );

                        DB::table($mpmTable)->insert([
                            'invoice_no'            => $invoiceNo,
                            'customer_id'           => $customerId,
                            'branch_code'           => $branch,
                            'terminal_code'         => $terminal_code,
                            'financial_year'        => $financialYear,
                            'fin_year'              => $finYear,
                            'fy_code'               => (string) $session->fy_code,
                            'month_range'           => $monthRange,
                            'hour_range'            => $hourRange,
                            'mode'                  => $mode,
                            'amount'                => (float) ($payment['amount'] ?? 0),
                            'edc_terminal_id'       => is_array($edc) ? ($edc['edc_terminal_id'] ?? null) : null,
                            'edc_tid'               => is_array($edc) ? ($edc['tid'] ?? null) : null,
                            'edc_mid'               => is_array($edc) ? ($edc['mid'] ?? null) : null,
                            'upi_vpa'               => ($mode === 'upi' && is_array($edc)) ? ($edc['vpa'] ?? null) : null,
                            'paytm_merchant_txn_id' => $payment['paytm_merchant_txn_id'] ?? null,
                            'paytm_order_id'        => $payment['paytm_order_id'] ?? null,
                            'paytm_rrn'             => $payment['paytm_rrn'] ?? null,
                            'paytm_response_code'   => $payment['paytm_response_code'] ?? null,
                            'paytm_response_msg'    => $payment['paytm_response_msg'] ?? null,
                            'rrn'                   => $payment['rrn'] ?? null,
                            'auth_code'             => $payment['auth_code'] ?? null,
                            'card_last4'            => $payment['card_last4'] ?? null,
                            'status'                => $payment['status'] ?? 'success',
                            'synced'                => 1,
                            'pos_created_at'        => $paymentPosCreatedAt,
                            'pos_bill_saved_at'     => $posBillSavedAt,
                            'created_at'            => $serverNow,
                            'updated_at'            => $serverNow,
                        ]);
                    }
                }

                DB::table('pos_failed_sync_queue')->where('id', $id)->update([
                    'synced_to_main'    => 1,
                    'synced_to_main_at' => now(),
                    'updated_at'        => now(),
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Failed sync data pushed to main tables successfully'
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

    public function pushPublic(Request $request)
    {
        try {
            if ($request->header('x-api-key') !== env('POS_PUBLIC_API_KEY')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized (invalid API key)'
                ], 401);
            }

            return $this->push($request);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }
}