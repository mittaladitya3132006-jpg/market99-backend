<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleReportController extends Controller
{
public function summary(Request $request)
{
    $request->validate([
        'branch_code'  => [$this->isAdmin($request) ? 'nullable' : 'required', 'string'],
        'from_date'    => 'nullable|date',
        'to_date'      => 'nullable|date',
        'invoice_from' => 'nullable|integer',
        'invoice_to'   => 'nullable|integer',
        'invoice_no'   => 'nullable|string',
        'cashier_id'   => 'nullable|integer',
        // page/per_page hata diye — ab zaroorat nahi
    ]);

    $fy = $this->currentFy();
    $headTable = "sl_head{$fy}";
    $paymentTable = "sl_mpm{$fy}";

    $paymentAgg = DB::table($paymentTable)
        ->select([
            'invoice_no',
            'branch_code',
            DB::raw("SUM(CASE WHEN mode = 'cash' THEN amount ELSE 0 END) as cash_amount"),
            DB::raw("SUM(CASE WHEN mode = 'card' THEN amount ELSE 0 END) as card_amount"),
            DB::raw("SUM(CASE WHEN mode = 'upi' THEN amount ELSE 0 END) as upi_amount"),
            DB::raw("SUM(CASE WHEN mode = 'cn' THEN amount ELSE 0 END) as credit_amount"),
            DB::raw("SUM(CASE WHEN mode = 'gv' THEN amount ELSE 0 END) as cheque_amount"),
        ])
        ->groupBy('invoice_no', 'branch_code');

    $query = DB::table("{$headTable} as h")
        ->leftJoin('users as u', 'h.user_id', '=', 'u.id')
        ->leftJoinSub($paymentAgg, 'p', function ($join) {
            $join->on('h.invoice_no', '=', 'p.invoice_no')
                 ->on('h.branch_code', '=', 'p.branch_code');
        })
        ->select([
            'h.invoice_no',
            'h.erp_invoice_no',
            'h.terminal_code',
            'h.pos_bill_saved_at',
            'h.branch_code',
            'h.user_id',
            DB::raw('u.name as cashier_name'),
            'h.doc_type',
            'h.total_qty',
            'h.sku_count',
            'h.taxable_amount',
            'h.total_discount',
            'h.round_off',
            'h.total_sgst',
            'h.total_cgst',
            'h.total_igst',
            'h.tax_amount',
            'h.total_amount',
            'h.print_status',
            'h.print_count',
            'h.sync_status',
            'h.cn_status',
            'h.ref_invoice_no',
            DB::raw('COALESCE(p.cash_amount, 0) as cash_amount'),
            DB::raw('COALESCE(p.card_amount, 0) as card_amount'),
            DB::raw('COALESCE(p.upi_amount, 0) as upi_amount'),
            DB::raw('COALESCE(p.credit_amount, 0) as credit_amount'),
            DB::raw('COALESCE(p.cheque_amount, 0) as cheque_amount'),
        ]);

    if (!$this->isAdmin($request)) {
        $query->where('h.branch_code', $request->branch_code);
    } elseif ($request->filled('branch_code') && strtolower($request->branch_code) !== 'all') {
        $query->where('h.branch_code', $request->branch_code);
    }

    if ($request->filled('from_date')) {
        $query->whereDate('h.pos_bill_saved_at', '>=', $request->from_date);
    }
    if ($request->filled('to_date')) {
        $query->whereDate('h.pos_bill_saved_at', '<=', $request->to_date);
    }

    if ($request->filled('invoice_from') && $request->filled('invoice_to')) {
        $query->whereRaw(
            "CAST(SUBSTRING(h.invoice_no, 8, LEN(h.invoice_no) - 7) AS BIGINT) BETWEEN ? AND ?",
            [(int) $request->invoice_from, (int) $request->invoice_to]
        );
    }

    if ($request->filled('invoice_no')) {
        $query->where('h.invoice_no', 'like', '%' . $request->invoice_no . '%');
    }

    if ($request->filled('cashier_id')) {
        $query->where('h.user_id', $request->cashier_id);
    }

    $query->orderByDesc('h.pos_bill_saved_at');

    // ── Pagination hata diya — poora filtered set ek saath return ──
    $rows = $query->get();

    // Aggregate totals (same filter set)
    $totals = (clone $query)->reorder()->select([
        DB::raw('COUNT(DISTINCT h.invoice_no) as total_bills'),
        DB::raw('SUM(h.total_amount) as total_amount'),
        DB::raw('SUM(h.taxable_amount) as total_taxable'),
        DB::raw('SUM(h.tax_amount) as total_tax'),
        DB::raw('SUM(h.total_discount) as total_discount'),
        DB::raw('SUM(h.total_qty) as total_qty'),
    ])->first();

    return response()->json([
        'data'   => $rows,
        'totals' => $totals,
    ]);
}

    /**
     * GET /api/sale-report/{invoice_no}/items
     * Item-wise + payment-wise breakdown for a single invoice
     * branch_code required for non-admins, optional for admins.
     */
    public function items(Request $request, string $invoiceNo)
    {
        $request->validate([
            'branch_code' => [$this->isAdmin($request) ? 'nullable' : 'required', 'string'],
        ]);

        $fy = $this->currentFy();
        $headTable = "sl_head{$fy}";
        $itemTable = "sl_transaction{$fy}";
        $paymentTable = "sl_mpm{$fy}";

        $headerQuery = DB::table("{$headTable} as h")
            ->leftJoin('users as u', 'h.user_id', '=', 'u.id')
            ->where('h.invoice_no', $invoiceNo)
            ->select('h.*', DB::raw('u.name as cashier_name'));

        if (!$this->isAdmin($request)) {
            $headerQuery->where('h.branch_code', $request->branch_code);
        } elseif ($request->filled('branch_code') && strtolower($request->branch_code) !== 'all') {
            $headerQuery->where('h.branch_code', $request->branch_code);
        }

        $header = $headerQuery->first();

        if (!$header) {
            return response()->json(['message' => 'Invoice not found'], 404);
        }

        // Use the resolved header's branch_code so items/payments always match
        // the exact branch of the invoice we just found (important for admins
        // who may not have passed branch_code at all).
        $resolvedBranchCode = $header->branch_code;

        $items = DB::table($itemTable)
            ->where('invoice_no', $invoiceNo)
            ->where('branch_code', $resolvedBranchCode)
            ->select([
                'item_code',
                'item_name',
                'print_desc',
                'mrp',
                'qty',
                'saleable_qty',
                'rate',
                'tax_percent',
                'taxable_amount',
                'sgst_amount',
                'cgst_amount',
                'igst_amount',
                'tax_amount',
                'discount',
                'coupon_discount_amt',
                'coupon_offer_type',
                'subtotal',
                'scheme_code',
                'scheme_value',
                'offer_type',
                'schm_type',
                'group_name',
            ])
            ->get();

        $payments = DB::table($paymentTable)
            ->where('invoice_no', $invoiceNo)
            ->where('branch_code', $resolvedBranchCode)
            ->select(['mode', 'pay_method', 'amount', 'rrn', 'auth_code', 'card_last4', 'status'])
            ->get();

        return response()->json([
            'header'   => $header,
            'items'    => $items,
            'payments' => $payments,
        ]);
    }

    /**
     * Whether the current authenticated user is an admin.
     * Admin = role_id 1 on the users table.
     */
    private function isAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user && (int) $user->role_id === 1;
    }

    /**
     * FY table suffix — matches sl_head20262027 pattern (startYear + endYear, no truncation).
     * April 2026 - March 2027 => "20262027"
     */
    private function currentFy(): string
    {
        $month = now()->month;
        $year  = now()->year;
        $startYear = $month >= 4 ? $year : $year - 1;
        $endYear   = $startYear + 1;
        return "{$startYear}{$endYear}";
    }
}