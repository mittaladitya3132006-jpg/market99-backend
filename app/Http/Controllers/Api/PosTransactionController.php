<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Jobs\ProcessPosTransaction;
use App\Jobs\ProcessPosTransactionSync;

class PosTransactionController extends Controller
{
    /* ===============================
       CENTRAL SERVER — POS SYNC ENTRY POINT
       POS Server is job ko hit karta h
    =============================== */
    public function syncTransaction(Request $request)
    {
        try {
            $data = $request->validate([
                'invoice_no' => 'required|string',
                'fy_code'    => 'required|string',
                'head'       => 'required|array',
                'items'      => 'required|array',
                'payments'   => 'required|array',
            ]);

            ProcessPosTransactionSync::dispatch($data)
                ->onQueue('pos_sync');

            return response()->json([
                'success'    => true,
                'invoice_no' => $data['invoice_no'],
                'message'    => 'Queued for sync'
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'VALIDATION_ERROR',
                'errors'     => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {
            return response()->json([
                'success'    => false,
                'error_type' => 'SERVER_ERROR',
                'message'    => $e->getMessage(),
            ], 500);
        }
    }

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
                'created_at'              => 'required_without:pos_bill_saved_at',
                'gst_details'             => 'nullable|array',
                'gst_details.gst_number'  => 'nullable|string',
                'gst_details.gst_address' => 'nullable|string',
            ]);

            $branch        = (string) $request->input('branch');
            $terminal_code = (string) $request->input('counter');
            $gstDetails    = $request->input('gst_details', []);
            $gstNumber     = $gstDetails['gst_number'] ?? null;
            $gstAddress    = $gstDetails['gst_address'] ?? null;
            $userId        = $request->input('user_id') ?? 0;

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
            $customerId    = $request->input('customer_id') ?? 0;
            $docType       = $request->input('doc_type', '1');
            $mod           = $request->input('mod', 'Online');
            $taxRegion     = $request->input('tax_region', 'CGST/SGST');
            $refInvoiceNo  = $request->input('ref_invoice_no');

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

            $totalQty      = (float) ($request->input('summary.qty') ?? 0);
            $totalAmount   = (float) ($request->input('summary.total') ?? 0.0);
            $totalDiscount = (float) ($request->input('summary.total_discount') ?? 0.0);
            $totalTax      = (float) ($request->input('summary.total_tax') ?? 0.0);
            $roundOff      = (float) ($request->input('summary.round_off') ?? 0.0);

            $cart = $request->input('cart', []);
            if (is_string($cart)) {
                $cart = json_decode($cart, true) ?: [];
            }
            $cart = $cart ?? [];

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
                    'invoice_source'    => $request->input('invoice_source', 'central'),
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
                    'round_off'         => round($roundOff, 2), 
                    'taxable_amount'    => round((float) ($request->input('summary.taxable') ?? 0.0), 2), 
                    'tax_amount'        => round((float) ($request->input('summary.tax') ?? 0.0), 2), 
                    'sku_count'         => (int) ($request->input('summary.skuCount') ?? 0), 
                    'print_status'      => 'pending',
                    'print_count'       => 0,
                    'last_printed_at'   => null, 
                    'synced'            => 1,
                    'oracle_sync_status' => 0, 
                    'doc_type'          => $docType,
                    'mod'               => $mod,
                    'tax_region'        => $taxRegion,
                    'gst_number'        => $gstNumber,
                    'gst_address'       => $gstAddress,
                    'gst_mobile'        => $gstDetails['gst_mobile'] ?? null,
                    'gst_email'         => $gstDetails['gst_email'] ?? null,
                    'ref_invoice_no'    => $refInvoiceNo,
                    'tender_mode'       => $request->input('tender_mode'),
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ],

                'items' => collect($cart)->map(function ($item) use (
                    $invoiceNo, $branch, $terminal_code, $financialYear,
                    $finYear, $session, $monthRange, $hourRange,
                    $customerId, $posBillSavedAt, $refInvoiceNo
                ) {
                    $posScannedAt = $item['scanned_at'] ?? $item['pos_scanned_at'] ?? $posBillSavedAt;

                    return [
                        'invoice_no'          => $invoiceNo,
                        'branch_code'         => $branch,
                        'terminal_code'       => $terminal_code,
                        'customer_id'         => $customerId,
                        'financial_year'      => $financialYear,
                        'fin_year'            => $finYear,
                        'fy_code'             => $session->fy_code,
                        'month_range'         => $monthRange,
                        'hour_range'          => $hourRange,
                        'item_code'           => $item['item_code'] ?? $item['itemCode'] ?? null,
                        'item_name'           => $item['item_name'] ?? $item['itemName'] ?? null,
                        'print_desc'          => $item['print_desc'] ?? $item['printDesc'] ?? null,
                        'qty'                 => (float) ($item['qty'] ?? 0),
                        'rate'                => (float) ($item['rate'] ?? 0.0),
                        'mrp'                 => (float) ($item['mrp'] ?? $item['rate'] ?? 0.0),
                        'tax_percent'         => (float) ($item['tax_percent'] ?? $item['tax'] ?? 0.0),
                        'discount'            => round((float) ($item['discount'] ?? 0.0), 2),
                        'taxable_amount'      => round((float) ($item['taxable_amount'] ?? 0.0), 2), 
                        'tax_amount'          => round((float) ($item['tax_amount'] ?? 0.0), 2), 
                        'subtotal'            => (float) ($item['subtotal'] ?? 0.0),
                        'scheme_code'         => $item['scheme_code'] ?? $item['scheme_group'] ?? null,
                        'scheme_value'        => (float) ($item['scheme_value'] ?? 0),
                        'schm_type'           => $item['schm_type'] ?? 0,
                        'group_name'          => $item['group_name'] ?? null,
                        'saleable_qty'        => (float) ($item['saleable_qty'] ?? 0), 
                        'offer_type'          => (int) ($item['offer_type'] ?? $item['offerType'] ?? 0),
                        'coupon_discount_amt' => round((float) ($item['coupon_discount_amt'] ?? 0.0), 2),
                        'coupon_offer_type'   => (int) ($item['coupon_offer_type'] ?? 0),
                        'ref_invoice_no'      => $item['ref_invoice_no'] ?? $refInvoiceNo ?? null,
                        'pos_scanned_at'      => $posScannedAt,
                        'pos_bill_saved_at'   => $posBillSavedAt,
                        'pos_created_at'      => $this->safeParsePosDateTime(
                            $item['pos_created_at'] ?? $item['created_at']
                                ?? $item['scanned_at'] ?? $item['pos_scanned_at']
                                ?? $posBillSavedAt
                        ),
                        'created_at'          => now(),
                        'updated_at'          => now(),
                    ];
                })->toArray(),

                'payments' => collect($payments)->map(function ($payment) use (
                    $invoiceNo, $branch, $terminal_code, $financialYear,
                    $finYear, $session, $monthRange, $hourRange,
                    $customerId, $posBillSavedAt, $refInvoiceNo
                ) {
                    $edc  = $payment['edc'] ?? null;
                    $mode = strtolower((string) ($payment['mode'] ?? 'cash'));

                    return [
                        'invoice_no'            => $invoiceNo,
                        'customer_id'           => $customerId,
                        'branch_code'           => $branch,
                        'terminal_code'         => $terminal_code,
                        'financial_year'        => $financialYear,
                        'fin_year'              => $finYear, 
                        'fy_code'               => $session->fy_code, 
                        'month_range'           => $monthRange, 
                        'hour_range'            => $hourRange, 
                        'mode'                  => $mode,
                        'amount'                => (float) ($payment['amount'] ?? 0.0),
                        'cn_adj_amount'         => (float) ($payment['cn_adj_amount'] ?? 0.0),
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
                        'issuer_masked_card_no' => $payment['issuer_masked_card_no'] ?? null, 
                        'issuing_bank_name'     => $payment['issuing_bank_name'] ?? null, 
                        'pay_method'            => $payment['pay_method'] ?? null, 
                        'status'                => $payment['status'] ?? 'success',
                        'synced'                => 1,
                        'ref_invoice_no'        => $payment['ref_invoice_no'] ?? null,
                        'cn_adj_status'         => (int) ($payment['cn_adj_status'] ?? 0),
                        'pos_created_at'        => $this->safeParsePosDateTime(
                            $payment['pos_created_at'] ?? $payment['created_at']
                                ?? $payment['pos_bill_saved_at'] ?? $posBillSavedAt
                        ),
                        'pos_bill_saved_at'     => $posBillSavedAt,
                        'created_at'            => now(),
                        'updated_at'            => now(),
                    ];
                })->toArray(),
            ];

            if ((string) $docType === '3') {
                $updates = collect($cart)
                    ->map(function ($item) use ($refInvoiceNo) {
                        return [
                            'item_code'      => $item['item_code'] ?? $item['itemCode'] ?? null,
                            'ref_invoice_no' => $item['ref_invoice_no'] ?? $refInvoiceNo ?? null,
                        ];
                    })
                    ->filter(fn($i) => $i['item_code'] && $i['ref_invoice_no']);

                foreach ($updates as $u) {
                    DB::table($tranTable)
                        ->where('invoice_no', $u['ref_invoice_no'])
                        ->where('item_code', $u['item_code'])
                        ->update([
                            'cn_status'      => 1,
                            'ref_invoice_no' => $invoiceNo,
                            'updated_at'     => now(),
                        ]);
                }
            }

            $creditNoteInvoiceNos = [];
            foreach ($jobPayload['payments'] as $payment) {
                $refInvoiceNoField = $payment['ref_invoice_no'] ?? null;
                $cnAdjAmount       = isset($payment['cn_adj_amount']) ? (float) $payment['cn_adj_amount'] : 0;

                if ($refInvoiceNoField && $cnAdjAmount > 0) {
                    $refs                 = array_filter(array_map('trim', explode(',', $refInvoiceNoField)));
                    $creditNoteInvoiceNos = array_merge($creditNoteInvoiceNos, $refs);
                }
            }

            $creditNoteInvoiceNos = array_values(array_unique($creditNoteInvoiceNos));
            if (!empty($creditNoteInvoiceNos)) {
                DB::table($mpmTable)
                    ->whereIn('invoice_no', $creditNoteInvoiceNos)
                    ->update([
                        'ref_invoice_no' => $invoiceNo,
                        'cn_adj_status'  => 1,
                        'updated_at'     => now(),
                    ]);
            }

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

    private function safeParsePosDateTime($value): ?string
    {
        if (!$value) return null;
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
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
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
                return response()->json(['success' => true, 'message' => 'Already archived']);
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

            return response()->json(['success' => true, 'message' => 'Failed sync archived successfully']);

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
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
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

            return response()->json(['success' => true, 'data' => $rows]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false, 'error_type' => 'SERVER_ERROR', 'message' => $e->getMessage(),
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
                'payload'       => is_string($request->input('payload'))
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
        return response()->json([
            'success' => false,
            'message' => 'Unauthenticated'
        ], 401);
    }

    try {

        $archiveRow = DB::table('pos_failed_sync_queue')
            ->where('id', $id)
            ->first();

        if (!$archiveRow) {
            return response()->json([
                'success' => false,
                'message' => 'Record not found'
            ], 404);
        }

        if ((int) $archiveRow->synced_to_main === 1) {
            return response()->json([
                'success' => true,
                'message' => 'Already synced to main tables'
            ]);
        }

        $payload = json_decode($archiveRow->payload, true);

        if (!is_array($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid archived payload'
            ], 422);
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
        $docType       = $payload['doc_type'] ?? '1';
        $mod           = $payload['mod'] ?? 'Online';

        if (
            !$invoiceNo ||
            !$branch ||
            !$terminal_code ||
            !$financialYear ||
            !$finYear ||
            !$monthRange ||
            !$hourRange
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Archived payload missing required fields'
            ], 422);
        }

        $fyCodeRaw = $payload['fy_code'] ?? $payload['financial_year'] ?? null;

        if (!$fyCodeRaw) {
            return response()->json([
                'success' => false,
                'message' => 'fy_code missing in archived payload'
            ], 422);
        }

        $fyCode = preg_replace('/\D/', '', (string) $fyCodeRaw);

        if (strlen($fyCode) !== 8) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid fy_code in archived payload'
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

        $serverNow = now();

        $posBillSavedAt = $this->safeParsePosDateTime(
            $payload['pos_bill_saved_at']
                ?? $payload['created_at']
                ?? null
        );

        if (!$posBillSavedAt) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid pos_bill_saved_at in archived payload'
            ], 422);
        }

        DB::transaction(function () use (
            $payload,
            $headTable,
            $tranTable,
            $mpmTable,
            $invoiceNo,
            $branch,
            $terminal_code,
            $financialYear,
            $finYear,
            $monthRange,
            $hourRange,
            $customerId,
            $userId,
            $docType,
            $mod,
            $serverNow,
            $posBillSavedAt,
            $fyCodeRaw,
            $id
        ) {

            $exists = DB::table($headTable)
                ->where('invoice_no', $invoiceNo)
                ->exists();

            if (!$exists) {

                $summary = $payload['summary'] ?? [];

                // HEAD INSERT with ALL columns
                DB::table($headTable)->insert([
                    'invoice_no'         => $invoiceNo,
                    'invoice_source'     => $payload['invoice_source'] ?? 'central', 
                    'branch_code'        => $branch,
                    'terminal_code'      => $terminal_code,
                    'user_id'            => (int) $userId,
                    'customer_id'        => $customerId ?? 0,
                    'financial_year'     => $financialYear,
                    'fin_year'           => $finYear,
                    'fy_code'            => (string) $fyCodeRaw,
                    'month_range'        => $monthRange,
                    'hour_range'         => $hourRange,
                    'pos_bill_saved_at'  => $posBillSavedAt,
                    'total_qty'          => (float) ($summary['qty'] ?? 0),
                    'total_amount'       => (float) ($summary['total'] ?? 0.0),
                    'total_discount'     => (float) ($summary['total_discount'] ?? 0.0),
                    'total_tax'          => (float) ($summary['total_tax'] ?? 0.0),
                    'round_off'          => round((float) ($summary['round_off'] ?? 0.0), 2), 
                    'taxable_amount'     => round((float) ($summary['taxable'] ?? 0.0), 2), 
                    'tax_amount'         => round((float) ($summary['tax'] ?? 0.0), 2), 
                    'sku_count'          => (int) ($summary['skuCount'] ?? 0), 
                    'print_status'       => 'pending',
                    'print_count'        => 0,
                    'last_printed_at'    => null, 
                    'synced'             => 1,
                    'oracle_sync_status' => 0, 
                    'doc_type'           => $docType,
                    'mod'                => $mod,
                    'tax_region'         => $payload['tax_region'] ?? null,
                    'gst_number'         => $payload['gst_details']['gst_number'] ?? null,
                    'gst_address'        => $payload['gst_details']['gst_address'] ?? null,
                    'gst_mobile'         => $payload['gst_details']['gst_mobile'] ?? null,
                    'gst_email'          => $payload['gst_details']['gst_email'] ?? null,
                    'ref_invoice_no'     => $payload['ref_invoice_no'] ?? null,
                    'tender_mode'        => $payload['tender_mode'] ?? null, 
                    'created_at'         => $serverNow,
                    'updated_at'         => $serverNow,
                ]);

                $cart = $payload['cart'] ?? [];

                foreach ($cart as $item) {

                    $posScannedAt = $this->safeParsePosDateTime(
                        $item['scanned_at']
                            ?? $item['pos_scanned_at']
                            ?? $payload['pos_bill_saved_at']
                            ?? null
                    );

                    $itemPosCreatedAt = $this->safeParsePosDateTime(
                        $item['pos_created_at']
                            ?? $item['created_at']
                            ?? $item['scanned_at']
                            ?? $item['pos_scanned_at']
                            ?? $payload['pos_bill_saved_at']
                    );

                    // TRANSACTION INSERT with ALL columns
                    DB::table($tranTable)->insert([
                        'invoice_no'          => $invoiceNo,
                        'branch_code'         => $branch,
                        'terminal_code'       => $terminal_code,
                        'customer_id'         => $customerId,
                        'financial_year'      => $financialYear,
                        'fin_year'            => $finYear,
                        'fy_code'             => (string) $fyCodeRaw,
                        'month_range'         => $monthRange,
                        'hour_range'          => $hourRange,
                        'item_code'           => $item['item_code'] ?? $item['itemCode'] ?? null,
                        'item_name'           => $item['item_name'] ?? $item['itemName'] ?? null,
                        'print_desc'          => $item['print_desc'] ?? $item['printDesc'] ?? null,
                        'scheme_code'         => $item['scheme_code'] ?? $item['schemeCode'] ?? $item['scheme_group'] ?? null,
                        'qty'                 => (float) ($item['qty'] ?? 0),
                        'rate'                => (float) ($item['rate'] ?? 0.0),
                        'mrp'                 => (float) ($item['mrp'] ?? $item['rate'] ?? 0.0),
                        'tax_percent'         => (float) ($item['tax_percent'] ?? $item['tax'] ?? 0.0),
                        'discount'            => round((float) ($item['discount'] ?? 0.0), 2),
                        'taxable_amount'      => round((float) ($item['taxable_amount'] ?? 0.0), 2), 
                        'tax_amount'          => round((float) ($item['tax_amount'] ?? 0.0), 2), 
                        'scheme_value'        => (float) ($item['scheme_value'] ?? 0.0),
                        'schm_type'           => $item['schm_type'] ?? 0,
                        'group_name'          => $item['group_name'] ?? null,
                        'saleable_qty'        => (float) ($item['saleable_qty'] ?? 0), 
                        'subtotal'            => (float) ($item['subtotal'] ?? 0.0),
                        'ref_invoice_no'      => $item['ref_invoice_no'] ?? $payload['ref_invoice_no'] ?? null,
                        'offer_type'          => (int) ($item['offer_type'] ?? $item['offerType'] ?? 0),
                        'coupon_discount_amt' => round((float) ($item['coupon_discount_amt'] ?? 0.0), 2),
                        'coupon_offer_type'   => (int) ($item['coupon_offer_type'] ?? 0),
                        'pos_scanned_at'      => $posScannedAt,
                        'pos_bill_saved_at'   => $posBillSavedAt,
                        'pos_created_at'      => $itemPosCreatedAt,
                        'created_at'          => $serverNow,
                        'updated_at'          => $serverNow,
                    ]);
                }

                $payments = $payload['payments'] ?? [];

                $creditNoteInvoiceNos = [];

                foreach ($payments as $payment) {

                    $edc  = $payment['edc'] ?? null;
                    $mode = strtolower((string) ($payment['mode'] ?? 'cash'));

                    $paymentPosCreatedAt = $this->safeParsePosDateTime(
                        $payment['pos_created_at']
                            ?? $payment['created_at']
                            ?? $payment['pos_bill_saved_at']
                            ?? $payload['pos_bill_saved_at']
                    );

                    $refInvoiceNoField = $payment['ref_invoice_no'] ?? null;

                    $cnAdjAmount = (float) ($payment['cn_adj_amount'] ?? 0);

                    if ($refInvoiceNoField && $cnAdjAmount > 0) {

                        $refs = array_filter(
                            array_map(
                                'trim',
                                explode(',', $refInvoiceNoField)
                            )
                        );

                        $creditNoteInvoiceNos = array_merge(
                            $creditNoteInvoiceNos,
                            $refs
                        );
                    }

                    // MPM INSERT with ALL columns
                    DB::table($mpmTable)->insert([
                        'invoice_no'            => $invoiceNo,
                        'customer_id'           => $customerId,
                        'branch_code'           => $branch,
                        'terminal_code'         => $terminal_code,
                        'financial_year'        => $financialYear,
                        'fin_year'              => $finYear, 
                        'fy_code'               => (string) $fyCodeRaw, 
                        'month_range'           => $monthRange, 
                        'hour_range'            => $hourRange, 
                        'mode'                  => $mode,
                        'amount'                => (float) ($payment['amount'] ?? 0.0),
                        'cn_adj_amount'         => $cnAdjAmount,
                        'edc_terminal_id'       => is_array($edc) ? ($edc['edc_terminal_id'] ?? null) : null,
                        'edc_tid'               => is_array($edc) ? ($edc['tid'] ?? null) : null,
                        'edc_mid'               => is_array($edc) ? ($edc['mid'] ?? null) : null,
                        'upi_vpa'               => ($mode === 'upi' && is_array($edc))
                            ? ($edc['vpa'] ?? null)
                            : null,
                        'paytm_merchant_txn_id' => $payment['paytm_merchant_txn_id'] ?? null,
                        'paytm_order_id'        => $payment['paytm_order_id'] ?? null,
                        'paytm_rrn'             => $payment['paytm_rrn'] ?? null,
                        'paytm_response_code'   => $payment['paytm_response_code'] ?? null,
                        'paytm_response_msg'    => $payment['paytm_response_msg'] ?? null,
                        'rrn'                   => $payment['rrn'] ?? null,
                        'auth_code'             => $payment['auth_code'] ?? null,
                        'card_last4'            => $payment['card_last4'] ?? null,
                        'issuer_masked_card_no' => $payment['issuer_masked_card_no'] ?? null, 
                        'issuing_bank_name'     => $payment['issuing_bank_name'] ?? null, 
                        'pay_method'            => $payment['pay_method'] ?? null, 
                        'status'                => $payment['status'] ?? 'success',
                        'synced'                => 1,
                        'ref_invoice_no'        => $refInvoiceNoField,
                        'cn_adj_status'         => (int) ($payment['cn_adj_status'] ?? 0),
                        'pos_created_at'        => $paymentPosCreatedAt,
                        'pos_bill_saved_at'     => $posBillSavedAt,
                        'created_at'            => $serverNow,
                        'updated_at'            => $serverNow,
                    ]);
                }

                $creditNoteInvoiceNos = array_values(array_unique($creditNoteInvoiceNos));

                if (!empty($creditNoteInvoiceNos)) {

                    DB::table($mpmTable)
                        ->whereIn('invoice_no', $creditNoteInvoiceNos)
                        ->update([
                            'ref_invoice_no' => $invoiceNo,
                            'cn_adj_status'  => 1,
                            'updated_at'     => now(),
                        ]);
                }
            }

            DB::table('pos_failed_sync_queue')
                ->where('id', $id)
                ->update([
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

    public function getInvoices(Request $request)
    {
        $currentDate  = date('Y-m-d');
        $currentYear  = date('Y');
        $currentMonth = date('m');
    
        if ($currentMonth >= 4) {
            $financialYear = $currentYear . '-' . ($currentYear + 1);
        } else {
            $financialYear = ($currentYear - 1) . '-' . $currentYear;
        }
    
        $tableSuffix = str_replace('-', '', $financialYear);
    
        $headTable        = "sl_head{$tableSuffix}";
        $mpmTable         = "sl_mpm{$tableSuffix}";
        $transactionTable = "sl_transaction{$tableSuffix}";
    
        $currentHour = (int) date('H');
    
        $ranges = [];
    
        for ($i = 2; $i >= 0; $i--) {
            $h = $currentHour - $i;
            if ($h < 0) $h += 24;
            $ranges[] = $h . '-' . ($h + 1);
        }
    
        $placeholders = implode(',', array_fill(0, count($ranges), '?'));
    
        $heads = \DB::select("
            SELECT *
            FROM {$headTable}
            WHERE hour_range IN ({$placeholders})
            AND oracle_sync_status = 0
            ORDER BY branch_code ASC, pos_bill_saved_at ASC
        ", $ranges);
    
        if (empty($heads)) {
            return response()->json([
                'message' => 'No invoices found in last 3 hours',
                'data'    => [],
            ]);
        }

        // ── Branch wise group karo ────────────────────────────────────────────
        $branchGroups = [];
        foreach ($heads as $head) {
            $branchGroups[$head->branch_code][] = $head;
        }

        $allBranchPayloads = [];

        foreach ($branchGroups as $branchCode => $branchHeads) {

            // ── Branch name fetch karo ────────────────────────────────────────
            $branchs = \DB::select("
                SELECT TOP 1 branch_name
                FROM branches
                WHERE branch_code = ?
            ", [$branchCode]);

            $branchName = $branchs[0]->branch_name ?? '';

            $allLines       = [];
            $groupedItems   = [];
            $lineNumber     = 1;
            $invoiceTotal   = 0;
            $taxTotal       = 0;
            $paymentTotal   = 0;
            $paymentMethods = [];
            $paymentBreakup = [];
            $receiptCount   = count($branchHeads);
            $invoiceLastDigits = [];
            $minLastDigits  = null;
            $maxLastDigits  = null;

            $firstBillDate = substr(
                $branchHeads[0]->pos_bill_saved_at ?? $branchHeads[0]->created_at,
                0,
                10
            );

            // ── Batch ID — timestamp format YYYYMMDDHHmmss ────────────────────
            
            $batchId = (int) date('YmdHis') . sprintf('%03d', crc32($branchCode) % 1000);

            foreach ($branchHeads as $head) {

                $invoice_no    = $head->invoice_no;
                $lastTwoDigits = (int) substr($invoice_no, -2);
                $invoiceLastDigits[] = $lastTwoDigits;

                if ($minLastDigits === null || $lastTwoDigits < $minLastDigits) $minLastDigits = $lastTwoDigits;
                if ($maxLastDigits === null || $lastTwoDigits > $maxLastDigits) $maxLastDigits = $lastTwoDigits;

                $invoiceTotal += floatval($head->total_amount ?? 0);
                $taxTotal     += floatval($head->total_tax    ?? 0);

                $payments = \DB::select("
                    SELECT *
                    FROM {$mpmTable}
                    WHERE invoice_no = ?
                ", [$invoice_no]);

                foreach ($payments as $p) {
                    $mode   = ucfirst(strtolower($p->mode ?? 'Cash'));
                    $amount = floatval($p->amount ?? 0);

                    if (!isset($paymentBreakup[$mode])) $paymentBreakup[$mode] = 0;
                    $paymentBreakup[$mode] += $amount;
                    $paymentTotal          += $amount;
                    $paymentMethods[]       = $mode;
                }

                $items = \DB::select("
                    SELECT *
                    FROM {$transactionTable}
                    WHERE invoice_no = ?
                    ORDER BY id ASC
                ", [$invoice_no]);

                foreach ($items as $item) {

                    $taxPercent  = floatval($item->tax_percent ?? 0);
                    $subtotal    = floatval($item->subtotal    ?? 0);
                    $qty         = floatval($item->qty         ?? 1);
                    $rate        = floatval($item->rate        ?? 0);
                    $discount    = $item->discount    ?? null;
                    $scheme_code = $item->scheme_code ?? null;

                    $taxable = $taxPercent > 0
                        ? ($subtotal * 100) / (100 + $taxPercent)
                        : $subtotal;

                    $taxAmt     = $subtotal - $taxable;
                    $taxRegion  = strtoupper($head->tax_region ?? 'SGST/CGST');
                    $isIgst     = ($taxRegion === 'IGST');
                    $halfTax    = round($taxAmt / 2, 2);
                    $gstRateKey = 'GST' . intval($taxPercent);
                    $itemCode   = $item->item_code ?? '';

                    if (!isset($groupedItems[$itemCode])) {
                        $groupedItems[$itemCode] = [
                            'itemNumber'       => $itemCode,
                            'description'      => $item->item_name ?? $item->print_desc ?? '',
                            'quantity'         => 0,
                            'unitSellingPrice' => round($rate, 2),
                            'uom'              => 'Each',
                            'lineAmount'       => 0,
                            'subinventory'     => $branchName,
                            'locator'          => 'L1.1.1',
                            'tax' => [
                                'regimeCode'   => 'IN GST',
                                'cgstRateCode' => $isIgst ? null : ($gstRateKey . '_CGST'),
                                'cgstAmount'   => $isIgst ? null : 0,
                                'sgstRateCode' => $isIgst ? null : ($gstRateKey . '_SGST'),
                                'sgstAmount'   => $isIgst ? null : 0,
                                'igstRateCode' => $isIgst ? ($gstRateKey . '_IGST') : null,
                                'igstAmount'   => $isIgst ? 0 : null,
                            ],
                            'schemes' => [],
                        ];
                    }

                    $groupedItems[$itemCode]['quantity']   += intval($qty);
                    $groupedItems[$itemCode]['lineAmount']  += round($subtotal, 2);

                    if ($isIgst) {
                        $groupedItems[$itemCode]['tax']['igstAmount'] += round($taxAmt, 2);
                    } else {
                        $groupedItems[$itemCode]['tax']['cgstAmount'] += $halfTax;
                        $groupedItems[$itemCode]['tax']['sgstAmount'] += $halfTax;
                    }

                    if (!isset($groupedItems[$itemCode]['_scheme_set'])) {
                        $groupedItems[$itemCode]['_scheme_set'] = true;
                        $groupedItems[$itemCode]['schemes'] = [
                            'schm_camp_grp'   => $scheme_code,
                            'discount_amount' => floatval($discount ?? 0),
                            'group_name'      => null,
                        ];
                    } else {
                        $groupedItems[$itemCode]['schemes']['discount_amount'] += floatval($discount ?? 0);
                    }
                }
            }

            foreach ($groupedItems as $gItem) {
                $gItem['lineNumber'] = $lineNumber++;
                $gItem['lineAmount'] = round($gItem['lineAmount'], 2);

                if ($gItem['quantity'] > 0) {
                    $gItem['unitSellingPrice'] = round($gItem['lineAmount'] / $gItem['quantity'], 2);
                }

                if ($gItem['tax']['cgstAmount'] !== null) $gItem['tax']['cgstAmount'] = round($gItem['tax']['cgstAmount'], 2);
                if ($gItem['tax']['sgstAmount'] !== null) $gItem['tax']['sgstAmount'] = round($gItem['tax']['sgstAmount'], 2);
                if ($gItem['tax']['igstAmount'] !== null) $gItem['tax']['igstAmount'] = round($gItem['tax']['igstAmount'], 2);

                $gItem['schemes']['discount_amount'] = round($gItem['schemes']['discount_amount'] ?? 0, 2);

                unset($gItem['_scheme_set']);
                $allLines[] = $gItem;
            }

            $breakupParts = [];
            foreach ($paymentBreakup as $mode => $amt) {
                $breakupParts[] = $mode . ':' . round($amt, 2);
            }

            $methodStr = count(array_unique($paymentMethods)) > 1
                ? 'POS Mixed'
                : ($paymentMethods[0] ?? 'Cash');

            sort($invoiceLastDigits);
            $lastTwoDigitsRange = '';
            if ($minLastDigits !== null && $maxLastDigits !== null) {
                if ($minLastDigits == $maxLastDigits) {
                    $lastTwoDigitsRange = str_pad($minLastDigits, 2, '0', STR_PAD_LEFT);
                } else {
                    $lastTwoDigitsRange = str_pad($minLastDigits, 2, '0', STR_PAD_LEFT)
                        . '-'
                        . str_pad($maxLastDigits, 2, '0', STR_PAD_LEFT);
                }
            }

            // ── Is branch ka payload ──────────────────────────────────────────
            $allBranchPayloads[] = [
                'header' => [
                    'posWindowId'     => $batchId,
                    'storeCode'       => $branchCode,
                    'invoiceNumber'   => $lastTwoDigitsRange,
                    'transactionDate' => date('Y-m-d H:i:s'),
                    'windowStart'     => date('Y-m-d H:i:s'),
                    'windowEnd'       => date('Y-m-d H:i:s'),
                    'receiptCount'    => $receiptCount,
                    'crossReference'  => $batchId,
                    'invoiceTotal'    => round($invoiceTotal, 2),
                    'taxTotal'        => round($taxTotal, 2),
                    'payment' => [
                        'receiptNumber' => $batchId,
                        'method'        => $methodStr,
                        'breakup'       => implode(';', $breakupParts),
                        'total'         => round($paymentTotal, 2),
                    ],
                ],
                'lines' => $allLines,
            ];
        }

        return response()->json([
            'data' => $allBranchPayloads,  // array of branch-wise payloads
        ]);
    }

}