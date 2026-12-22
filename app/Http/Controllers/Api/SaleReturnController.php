<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Carbon\Carbon;

class SaleReturnController extends Controller
{
    // ─── Existing: fetch full invoice history by item_code ───────────────────
    public function getItemHistory(Request $request)
    {
        try {
            $itemCode   = $request->item_code;
            $branchCode = $request->branch_code;
            $fyCode     = $request->fy_code;

            if (!$itemCode || !$branchCode || !$fyCode) {
                return response()->json([
                    'status'  => false,
                    'message' => 'item_code, branch_code, fy_code required'
                ], 400);
            }

            $table     = "sl_transaction" . $fyCode;
            $headTable = "sl_head" . $fyCode;
            $fromDate  = Carbon::now()->subDays(30)->format('Y-m-d H:i:s');

            $rows = DB::table($table . ' as t')
                ->join($headTable . ' as h', 't.invoice_no', '=', 'h.invoice_no')
                ->select(
                    't.invoice_no',
                    't.item_code',
                    't.item_name',
                    't.print_desc',
                    't.scheme_code',
                    't.qty',
                    't.rate',
                    't.tax_percent as tax',
                    't.discount',
                    't.subtotal',
                    't.created_at'
                )
                ->where('t.item_code',   $itemCode)
                ->where('t.branch_code', $branchCode)
                ->where('t.created_at',  '>=', $fromDate)
                ->where('h.doc_type', '!=', 3)
                ->where('t.cn_status', '=', 0)
                ->orderByDesc('t.created_at')
                ->get();

            return response()->json([
                'status' => true,
                'rows'   => $rows
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error fetching history',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function searchItems(Request $request)
    {
        try {
            $term       = trim($request->term        ?? '');
            $branchCode = trim($request->branch_code ?? '');
            $fyCode     = trim($request->fy_code     ?? '');

            if (strlen($term) < 4 || !$branchCode || !$fyCode) {
                return response()->json([
                    'status'  => false,
                    'message' => 'term (min 4 chars), branch_code, fy_code required'
                ], 400);
            }

            $table    = "sl_transaction" . $fyCode;
            $fromDate = Carbon::now()->subDays(30)->format('Y-m-d H:i:s');
            $like     = '%' . $term . '%';

            // Return distinct items matching any of the 4 fields
            // Each unique item_code returned once — frontend will call
            // getItemHistory after user selects one
            $rows = DB::table($table)
                ->select(
                    'item_code',
                    'item_name',
                    'print_desc',
                    DB::raw('SUM(qty) as total_qty'),
                    DB::raw('MAX(created_at) as last_sale')
                )
                ->where('branch_code', $branchCode)
                ->where('created_at',  '>=', $fromDate)
                ->where(function ($q) use ($like) {
                    $q->where('item_code',   'LIKE', $like)
                      ->orWhere('item_name',  'LIKE', $like)
                      ->orWhere('print_desc', 'LIKE', $like)
                      ->orWhere('invoice_no', 'LIKE', $like);
                })
                ->groupBy('item_code', 'item_name', 'print_desc')
                ->orderByDesc(DB::raw('MAX(created_at)'))
                ->limit(20)
                ->get();

            return response()->json([
                'status' => true,
                'rows'   => $rows
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error searching items',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function getBranchInvoiceSummary(Request $request)
    {
        try {
            $branchCode = trim($request->branch_code ?? '');
            $fyCode     = trim($request->fy_code     ?? '');

            if (!$branchCode || !$fyCode) {
                return response()->json([
                    'status'  => false,
                    'message' => 'branch_code, fy_code required'
                ], 400);
            }

            $tTable   = "sl_transaction" . $fyCode; // items
            $hTable   = "sl_head" . $fyCode;        // header
            $fromDate = Carbon::now()->subDays(30)->format('Y-m-d H:i:s');

            $rows = DB::table("$tTable as t")
                ->join("$hTable as h", function ($join) {
                    $join->on('t.invoice_no', '=', 'h.invoice_no')
                         ->on('t.branch_code', '=', 'h.branch_code');
                })
                ->select(
                    't.invoice_no',
                    DB::raw('MAX(t.subtotal) as total_amount'),
                    DB::raw('MAX(h.created_at) as created_at'),
                    DB::raw('COUNT(DISTINCT t.item_code) as total_sku'),
                    DB::raw('SUM(t.qty) as total_qty')
                )
                ->where('t.branch_code', $branchCode)
                ->where('h.doc_type', 1)
                ->where('h.created_at', '>=', $fromDate)
                ->groupBy('t.invoice_no')
                ->orderByDesc(DB::raw('MAX(h.created_at)'))
                ->limit(200)
                ->get();

            return response()->json([
                'status' => true,
                'rows'   => $rows
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error fetching branch invoice summary',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    // ─── Fetch all invoices from sl_head ─────────────────────────────────────────
    public function getInvoiceList(Request $request)
    {
        try {
            $branchCode = trim($request->branch_code ?? '');
            $fyCode     = trim($request->fy_code     ?? '');

            if (!$branchCode || !$fyCode) {
                return response()->json([
                    'status'  => false,
                    'message' => 'branch_code, fy_code required'
                ], 400);
            }

            $hTable   = "sl_head" . $fyCode;
            $fromDate = Carbon::now()->subDays(30)->format('Y-m-d H:i:s');

            $invoices = DB::table($hTable)
                ->select(
                    'invoice_no',
                    'branch_code',
                    'doc_type',
                    'created_at'
                )
                ->where('branch_code', $branchCode)
                ->whereIn('doc_type', [1, 2])              // sirf sales invoices
                ->where('created_at', '>=', $fromDate)
                ->orderByDesc('created_at')
                ->limit(200)
                ->get();

            return response()->json([
                'status' => true,
                'rows'   => $invoices
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error fetching invoice list',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    // ─── Fetch full transaction detail for a selected invoice ────────────────────
    public function getInvoiceDetail(Request $request)
    {
        try {
            $invoiceNo  = trim($request->invoice_no  ?? '');
            $branchCode = trim($request->branch_code ?? '');
            $fyCode     = trim($request->fy_code     ?? '');

            if (!$invoiceNo || !$branchCode || !$fyCode) {
                return response()->json([
                    'status'  => false,
                    'message' => 'invoice_no, branch_code, fy_code required'
                ], 400);
            }

            $tTable = "sl_transaction" . $fyCode;
            $hTable = "sl_head" . $fyCode;

            // Invoice header
            $header = DB::table($hTable)
                ->where('invoice_no',  $invoiceNo)
                ->where('branch_code', $branchCode)
                ->first();

            if (!$header) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invoice not found'
                ], 404);
            }

            // Invoice line items from sl_transaction
            $items = DB::table($tTable)
                ->select(
                    'item_code',
                    'item_name',
                    'print_desc',
                    'scheme_code',
                    'qty',
                    'rate',
                    'tax_percent as tax',
                    'discount',
                    'subtotal',
                    'cn_status',
                    'created_at'
                )
                ->where('invoice_no',  $invoiceNo)
                ->where('branch_code', $branchCode)
                ->get();

            return response()->json([
                'status' => true,
                'header' => $header,
                'items'  => $items
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Error fetching invoice detail',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}