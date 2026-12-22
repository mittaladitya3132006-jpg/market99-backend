<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class SaleSummaryController extends Controller
{
    public function summary(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json(['message' => 'Unauthorized access'], 401);
            }

            $session = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('active', 1)
                ->first();

            if (!$session) {
                return response()->json(['message' => 'Session expired. Please login again.'], 401);
            }

            $fy         = $session->fy_code;
            $branchCode = $session->branch_code;
            $userId     = $user->id;

            $headTable = "sl_head{$fy}";
            $mpmTable  = "sl_mpm{$fy}";

            $todayStart = Carbon::now()->startOfDay()->format('Y-m-d H:i:s');
            $todayEnd   = Carbon::now()->endOfDay()->format('Y-m-d H:i:s');
            $today      = Carbon::now()->toDateString();

            /* ─── FORMAT HELPER — Sales/Returns ─── */
            $formatSale = function ($data) {
                $cash = (float) ($data->cash ?? 0);
                $card = (float) ($data->card ?? 0);
                $upi  = (float) ($data->upi  ?? 0);
                return [
                    'bill_count' => (int) ($data->bill_count ?? 0),
                    'cash'  => $cash,
                    'card'  => $card,
                    'upi'   => $upi,
                    'total' => $cash + $card + $upi,
                ];
            };

            /* ─── QUERY HELPER — Sales/Returns ─── */
            $fetchSale = function ($column, $value, $doctypes) use (
                $headTable, $mpmTable, $todayStart, $todayEnd
            ) {
                return DB::table("$headTable as h")
                    ->join("$mpmTable as m", 'h.invoice_no', '=', 'm.invoice_no')
                    ->whereBetween('h.created_at', [$todayStart, $todayEnd])
                    ->where("h.$column", $value)
                    ->whereIn('h.doc_type', $doctypes)
                    ->selectRaw("
                        COUNT(DISTINCT h.invoice_no) as bill_count,
                        SUM(CASE WHEN m.mode = 'cash' THEN m.amount ELSE 0 END) as cash,
                        SUM(CASE WHEN m.mode = 'card' THEN m.amount ELSE 0 END) as card,
                        SUM(CASE WHEN m.mode = 'upi'  THEN m.amount ELSE 0 END) as upi
                    ")
                    ->first();
            };

            /* ─── QUERY HELPER — Stock Transfer ─── */
            $fetchTransfer = function ($column, $value) use ($todayStart, $todayEnd) {
                return DB::table('stock_trf_wh_head as h')
                    ->leftJoin('branches as b', 'b.branch_code', '=', 'h.to_branch_code')
                    ->whereBetween('h.created_at', [$todayStart, $todayEnd])
                    ->where($column, $value)        
                    ->where('h.doc_type', 4)
                    ->selectRaw("
                        COUNT(*)                as bill_count,
                        SUM(h.total_qty)        as total_qty,
                        SUM(h.total_amount)     as total_amount
                    ")
                    ->first();
            };

            /* ─── Stock Transfer — Branch wise destinations ─── */
            $transferDestinations = DB::table('stock_trf_wh_head as h')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'h.to_branch_code')
                ->whereBetween('h.created_at', [$todayStart, $todayEnd])
                ->where('h.from_branch_code', $branchCode)
                ->where('h.doc_type', 4)
                ->selectRaw("
                    h.to_branch_code,
                    MAX(b.branch_name)      as to_branch_name,
                    COUNT(*)                as bill_count,
                    SUM(h.total_qty)        as total_qty,
                    SUM(h.total_amount)     as total_amount
                ")
                ->groupBy('h.to_branch_code')
                ->get()
                ->map(fn($r) => [
                    'branch_code'  => $r->to_branch_code,
                    'branch_name'  => $r->to_branch_name ?? "Branch {$r->to_branch_code}",
                    'bill_count'   => (int)   $r->bill_count,
                    'total_qty'    => (float) $r->total_qty,
                    'total_amount' => (float) $r->total_amount,
                ])
                ->values();

            /* ─── Stock Transfer — Totals ─── */
            $todayTransfer   = $fetchTransfer('h.from_branch_code', $branchCode);
            $cashierTransfer = $fetchTransfer('h.user_id', $userId);

            $formatTransfer = fn($data) => [
                'bill_count'   => (int)   ($data->bill_count   ?? 0),
                'total_qty'    => (float) ($data->total_qty    ?? 0),
                'total_amount' => (float) ($data->total_amount ?? 0),
            ];

            return response()->json([
                'status'  => true,
                'message' => 'Sale summary fetched successfully',
                'data' => [
                    'today_sale'          => $formatSale($fetchSale('branch_code', $branchCode, [1, 2])),
                    'cashier_sale'        => $formatSale($fetchSale('user_id',     $userId,     [1, 2])),
                    'today_return'        => $formatSale($fetchSale('branch_code', $branchCode, [3])),
                    'cashier_return'      => $formatSale($fetchSale('user_id',     $userId,     [3])),
                    'today_transfer'      => $formatTransfer($todayTransfer),
                    'cashier_transfer'    => $formatTransfer($cashierTransfer),
                    'transfer_destinations' => $transferDestinations,
                ],
                'meta' => [
                    'branch_code'    => $branchCode,
                    'financial_year' => $fy,
                    'date'           => $today,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
                'trace'   => $e->getTraceAsString(),
            ], 500);
        }
    }
}