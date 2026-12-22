<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Jobs\ProcessPosTransaction;

class PosTransactionMssqlController extends Controller
{
    public function push(Request $request)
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
            $gstMobile = $gstDetails['gst_mobile'] ?? null;
            $gstEmail  = $gstDetails['gst_email'] ?? null;
            $userId        = $request->input('user_id') ?? $user->id ?? 0;

            
            $session = DB::connection('sqlsrv')
                ->table('pos_user_sessions')
                ->where('branch_code', $branch)
                ->where('active', 1)
                ->orderByDesc('id')
                ->first();

            if (!$session || empty($session->fy_code)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Active session / FY not found for this branch and counter'
                ], 422);
            }

            $fyCodeRaw = (string) $session->fy_code;
            $fyCode    = preg_replace('/\D/', '', $fyCodeRaw);

            if (strlen($fyCode) !== 8) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid fy_code in session'
                ], 422);
            }

            $headTable = "sl_head{$fyCode}";
            $tranTable = "sl_transaction{$fyCode}";
            $mpmTable  = "sl_mpm{$fyCode}";

            foreach ([$headTable, $tranTable, $mpmTable] as $t) {
                if (!DB::connection('sqlsrv')->getSchemaBuilder()->hasTable($t)) {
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
            $customerId    = $request->input('customer_id') ?? null;
            $docType       = $request->input('doc_type', '1');
            $mod           = $request->input('mod', 'Online');
            $taxRegion     = $request->input('tax_region', null);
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
            $totalAmount   = (float) ($request->input('summary.total') ?? 0);
            $totalDiscount = (float) ($request->input('summary.total_discount') ?? 0);
            $totalTax      = (float) ($request->input('summary.total_tax') ?? 0);
            $roundOff      = (float) ($request->input('summary.round_off') ?? 0);
            $totalSgst     = (float) ($request->input('summary.total_sgst') ?? 0);
            $totalCgst     = (float) ($request->input('summary.total_cgst') ?? 0);
            $totalIgst     = (float) ($request->input('summary.total_igst') ?? 0);

            $cart = $request->input('cart', []);
            if (is_string($cart)) {
                $cart = json_decode($cart, true) ?: [];
            }

            $payments = $request->input('payments', []);
            if (is_string($payments)) {
                $payments = json_decode($payments, true) ?: [];
            }

            $serverNow = now();

            DB::connection('sqlsrv')->transaction(function () use (
                $headTable, $tranTable, $mpmTable,
                $invoiceNo, $branch, $terminal_code,
                $financialYear, $finYear, $fyCodeRaw,
                $monthRange, $hourRange,
                $customerId, $userId, $docType, $mod, $taxRegion,
                $gstNumber, $gstAddress, $gstMobile, $gstEmail, $refInvoiceNo,
                $totalQty, $totalAmount, $totalDiscount, $totalTax, $roundOff, $totalSgst, $totalCgst, $totalIgst,
                $cart, $payments, $posBillSavedAt, $serverNow,
                $request
            ) {
                $exists = DB::connection('sqlsrv')
                    ->table($headTable)
                    ->where('invoice_no', $invoiceNo)
                    ->exists();

                if (!$exists) {
                    
                    DB::connection('sqlsrv')->table($headTable)->insert([
                        'invoice_no'        => $invoiceNo,
                        'invoice_source'    => $request->input('invoice_source', 'central'),
                        'branch_code'       => $branch,
                        'terminal_code'     => $terminal_code,
                        'user_id'           => (int) $userId,
                        'customer_id'       => $customerId ?? 0,
                        'financial_year'    => $financialYear,
                        'fin_year'          => $finYear,
                        'fy_code'           => $fyCodeRaw,
                        'month_range'       => $monthRange,
                        'hour_range'        => $hourRange,
                        'pos_bill_saved_at' => $posBillSavedAt,
                        'total_qty'         => $totalQty,
                        'total_amount'      => $totalAmount,
                        'total_discount'    => $totalDiscount,
                        'total_tax'         => $totalTax,
                        'round_off'         => round($roundOff, 2),
                        'total_sgst'        => round($totalSgst, 2),
                        'total_cgst'        => round($totalCgst, 2),
                        'total_igst'        => round($totalIgst, 2),
                        'taxable_amount'    => round((float) ($request->input('summary.taxable') ?? 0), 2),
                        'tax_amount'        => round((float) ($request->input('summary.tax') ?? 0), 2),
                        'sku_count'         => (int) ($request->input('summary.skuCount') ?? 0),
                        'print_status'      => 'pending',
                        'print_count'       => 0,
                        'last_printed_at'   => null,
                        'synced'            => 1,
                        'oracle_sync_status'         => 0,
                        'doc_type'          => $docType,
                        'mod'               => $mod,
                        'tax_region'        => $taxRegion,
                        'gst_number'        => $gstNumber,
                        'gst_address'       => $gstAddress,
                        'gst_mobile'  => $gstMobile,
                        'gst_email'   => $gstEmail,
                        'ref_invoice_no'    => $refInvoiceNo,
                        'tender_mode'       => $request->input('tender_mode'),
                        'created_at'        => $serverNow,
                        'updated_at'        => $serverNow,
                    ]);

                    // ✅ ITEMS INSERT
                    foreach ($cart as $item) {
                        $posScannedAt = $this->safeParsePosDateTime(
                            $item['scanned_at'] ?? $item['pos_scanned_at'] ?? $posBillSavedAt
                        );
                        $itemPosCreatedAt = $this->safeParsePosDateTime(
                            $item['pos_created_at'] ?? $item['created_at']
                                ?? $item['scanned_at'] ?? $item['pos_scanned_at']
                                ?? $posBillSavedAt
                        );

                        DB::connection('sqlsrv')->table($tranTable)->insert([
                            'invoice_no'        => $invoiceNo,
                            'branch_code'       => $branch,
                            'terminal_code'     => $terminal_code,
                            'customer_id'       => $customerId,
                            'financial_year'    => $financialYear,
                            'fin_year'          => $finYear,
                            'fy_code'           => $fyCodeRaw,
                            'month_range'       => $monthRange,
                            'hour_range'        => $hourRange,
                            'item_code'         => $item['item_code'] ?? $item['itemCode'] ?? null,
                            'item_name'         => $item['item_name'] ?? $item['itemName'] ?? null,
                            'print_desc'        => $item['print_desc'] ?? $item['printDesc'] ?? null,
                            'scheme_code'       => $item['scheme_code'] ?? null,
                            'qty'               => (float) ($item['qty'] ?? 0),
                            'rate'              => (float) ($item['rate'] ?? 0),
                            'mrp'               => (float) ($item['mrp'] ?? 0),
                            'tax_percent'       => (float) ($item['tax_percent'] ?? $item['tax'] ?? 0),
                            'discount'          => (float) ($item['discount'] ?? 0),
                            'taxable_amount'    => round((float) ($item['taxable_amount'] ?? 0), 2),
                            'tax_amount'        => round((float) ($item['tax_amount'] ?? 0), 2),
                            'scheme_value'      => (float) ($item['scheme_value'] ?? 0),
                            'schm_type'         => $item['schm_type'] ?? 0,
                            'group_name'        => $item['group_name'] ?? null,
                            'saleable_qty'      => (float) ($item['saleable_qty'] ?? 0),
                            'subtotal'          => (float) ($item['subtotal'] ?? 0),
                            'ref_invoice_no'    => $item['ref_invoice_no'] ?? $refInvoiceNo,
                            'offer_type'        => (int) ($item['offer_type'] ?? $item['offerType'] ?? 0),
                            'coupon_discount_amt' => round((float) ($item['coupon_discount_amt'] ?? 0),2),   
                            'coupon_offer_type'   => (int) ($item['coupon_offer_type'] ?? 0),
                            'sgst_amount'         => (float) ($item['sgst_amount'] ?? 0),
                            'cgst_amount'         => (float) ($item['cgst_amount'] ?? 0),
                            'igst_amount'         => (float) ($item['igst_amount'] ?? 0),        
                            'pos_scanned_at'    => $posScannedAt,
                            'pos_bill_saved_at' => $posBillSavedAt,
                            'pos_created_at'    => $itemPosCreatedAt,
                            'created_at'        => $serverNow,
                            'updated_at'        => $serverNow,
                        ]);
                    }

                    // ✅ PAYMENTS INSERT
                    $creditNoteInvoiceNos = [];

                    foreach ($payments as $payment) {
                        $mode = strtolower((string) ($payment['mode'] ?? 'cash'));

                        $paymentPosCreatedAt = $this->safeParsePosDateTime(
                            $payment['pos_created_at'] ?? $payment['created_at']
                                ?? $payment['pos_bill_saved_at'] ?? $posBillSavedAt
                        );

                        $refInvoiceNoField = $payment['ref_invoice_no'] ?? null;
                        $cnAdjAmount       = (float) ($payment['cn_adj_amount'] ?? 0);

                        if ($refInvoiceNoField && $cnAdjAmount > 0) {
                            $refs = array_filter(array_map('trim', explode(',', $refInvoiceNoField)));
                            $creditNoteInvoiceNos = array_merge($creditNoteInvoiceNos, $refs);
                        }

                        DB::connection('sqlsrv')->table($mpmTable)->insert([
                            'invoice_no'            => $invoiceNo,
                            'customer_id'           => $customerId,
                            'branch_code'           => $branch,
                            'terminal_code'         => $terminal_code,
                            'financial_year'        => $financialYear,
                            // 'fin_year'              => $finYear,
                            // 'fy_code'               => $fyCodeRaw,
                            // 'month_range'           => $monthRange,
                            // 'hour_range'            => $hourRange,
                            'mode'                  => $mode,
                            'amount'                => (float) ($payment['amount'] ?? 0),
                            'cn_adj_amount'         => $cnAdjAmount,
                            'edc_terminal_id'       => $payment['edc_terminal_id'] ?? $request->input('selected_edc.id'),
                            'edc_tid'               => $payment['edc_tid'] ?? $request->input('selected_edc.tid'),
                            'edc_mid'               => $payment['edc_mid'] ?? $request->input('selected_edc.mid'),
                            'upi_vpa'               => $payment['upi_vpa'] ?? $request->input('selected_edc.vpa'),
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

                    // CREDIT NOTE — doc_type 3
                    if ((string) $docType === '3') {
                        foreach ($cart as $item) {
                            $itemCode      = $item['item_code'] ?? $item['itemCode'] ?? null;
                            $itemRefInvoice = $item['ref_invoice_no'] ?? $refInvoiceNo ?? null;

                            if ($itemCode && $itemRefInvoice) {
                                DB::connection('sqlsrv')
                                    ->table($tranTable)
                                    ->where('invoice_no', $itemRefInvoice)
                                    ->where('item_code', $itemCode)
                                    ->update([
                                        'cn_status'      => 1,
                                        'ref_invoice_no' => $invoiceNo,
                                        'updated_at'     => $serverNow,
                                    ]);
                            }
                        }
                    }

                    // CREDIT NOTE PAYMENTS UPDATE
                    $creditNoteInvoiceNos = array_values(array_unique($creditNoteInvoiceNos));
                    if (!empty($creditNoteInvoiceNos)) {
                        DB::connection('sqlsrv')
                            ->table($mpmTable)
                            ->whereIn('invoice_no', $creditNoteInvoiceNos)
                            ->update([
                                'ref_invoice_no' => $invoiceNo,
                                'cn_adj_status'  => 1,
                                'updated_at'     => $serverNow,
                            ]);
                    }
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Transaction saved successfully'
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
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }
}