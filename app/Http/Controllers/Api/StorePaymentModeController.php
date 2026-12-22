<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StorePaymentModeController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-payment-mode?from_date=&to_date=&branch_code=
     */
    public function paymentMode(Request $request)
    {
        try {
            [$ctx, $error] = $this->resolveReportContext($request);
            if ($error) return $error;
            extract($ctx);

            $request->validate([
                'from_date'   => ['nullable', 'date'],
                'to_date'     => ['nullable', 'date', 'after_or_equal:from_date'],
                'branch_code' => ['nullable', 'string', 'max:255'],
            ]);

            $fromDate = $request->input('from_date', Carbon::now()->toDateString());
            $toDate   = $request->input('to_date', Carbon::now()->toDateString());
            $fromDateTime = Carbon::parse($fromDate)->startOfDay()->format('Y-m-d H:i:s');
            $toDateTime   = Carbon::parse($toDate)->endOfDay()->format('Y-m-d H:i:s');
            $branchCodes  = $this->parseBranchCodes($request);

            $query = DB::table("$mpm as m")
                ->join("$head as h", 'h.invoice_no', '=', 'm.invoice_no')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'm.branch_code')
                ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
                ->whereIn('h.doc_type', [1, 2]);
            $this->applyBranchFilter($query, $branchCodes, 'm.branch_code');

            $result = $query->selectRaw("
                    m.branch_code, MAX(b.branch_name) as branch_name, m.mode,
                    COUNT(*) as txn_count, COALESCE(SUM(m.amount), 0) as amount
                ")
                ->groupBy('m.branch_code', 'm.mode')
                ->orderByRaw('m.branch_code, SUM(m.amount) DESC')
                ->get()
                ->map(fn ($row) => [
                    'branch_code' => $row->branch_code,
                    'branch_name' => $row->branch_name ?? "Branch {$row->branch_code}",
                    'mode'        => $row->mode,
                    'txn_count'   => (int) $row->txn_count,
                    'amount'      => round((float) $row->amount, 2),
                ]);

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise payment mode split fetched successfully',
                'data'    => $result,
                'meta'    => [
                    'from_date' => $fromDate, 'to_date' => $toDate,
                    'financial_year' => $fy, 'branch_code' => $branchCodes,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false, 'message' => 'Something went wrong',
                'error' => $e->getMessage(), 'line' => $e->getLine(), 'file' => $e->getFile(),
            ], 500);
        }
    }
}