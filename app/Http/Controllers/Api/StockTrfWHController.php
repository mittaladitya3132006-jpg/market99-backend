<?php

// app/Http/Controllers/Api/StockTrfWHController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StockTrfWHController extends Controller
{
    /* =============================================
       POST /api/pos/stock-trf-wh/push
    ============================================= */
    public function push(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            $user = (object)['id' => $request->input('user_id') ?? 0];
        }

        try {
            $request->validate([
                'invoice_no'         => 'required|string',
                'branch'             => 'required',
                'counter'            => 'required|string',
                'financial_year'     => 'required',
                'fin_year'           => 'required',
                'month_range'        => 'required',
                'hour_range'         => 'required',
                'user_id'            => 'nullable',
                'to_branch_code'     => 'required|string',
                'to_branch_name'     => 'nullable|string',
                'pos_bill_saved_at'  => 'required',
                'summary'            => 'required|array',
                'summary.qty'        => 'required',
                'summary.total'      => 'required',
                'cart'               => 'required|array|min:1',
                'cart.*.item_code'   => 'required|string',
                'cart.*.item_name'   => 'required|string',
                'cart.*.qty'         => 'required|numeric|min:1',
                'cart.*.rate'        => 'required|numeric',
                'cart.*.tax_percent' => 'nullable|numeric',
                'cart.*.subtotal'    => 'required|numeric',
                'cart.*.scanned_at'  => 'nullable',
            ]);

            $branch       = (string) $request->input('branch');
            $terminal     = (string) $request->input('counter');
            $invoiceNo    = (string) $request->input('invoice_no');
            $toBranchCode = (string) $request->input('to_branch_code');
            $userId       = $request->input('user_id') ?? ($user->id ?? 0);
            $savedAt      = $request->input('pos_bill_saved_at');
            $docType      = (int) $request->input('doc_type', 4);

            $exists = DB::table('stock_trf_wh_head')
                ->where('invoice_no', $invoiceNo)
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => true,
                    'message' => "Invoice {$invoiceNo} already synced.",
                    'invoice_no' => $invoiceNo,
                ], 200);
            }

            DB::beginTransaction();

            $headId = DB::table('stock_trf_wh_head')->insertGetId([
                'invoice_no'        => $invoiceNo,
                'from_branch_code'  => $branch,
                'to_branch_code'    => $toBranchCode,
                'to_branch_name'    => $request->input('to_branch_name'),
                'terminal_code'     => $terminal,
                'user_id'           => $userId,
                'financial_year'    => $request->input('financial_year'),
                'fin_year'          => $request->input('fin_year'),
                'fy_code'           => $request->input('fy_code'),
                'month_range'       => $request->input('month_range'),
                'hour_range'        => $request->input('hour_range'),
                'doc_type'          => $docType,
                'total_qty'         => $request->input('summary.qty'),
                'total_amount'      => $request->input('summary.total'),
                'total_tax'         => $request->input('summary.total_tax_amt', 0),
                'status'            => 'pending',
                'mod'               => $request->input('mod', 'Online'),
                'pos_bill_saved_at' => $savedAt,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);

            $cartItems = [];
            foreach ($request->input('cart') as $item) {
                $cartItems[] = [
                    'head_id'     => $headId,
                    'invoice_no'  => $invoiceNo,
                    'item_code'   => $item['item_code'],
                    'item_name'   => $item['item_name'],
                    'print_desc'  => $item['print_desc'] ?? '',
                    'qty'         => $item['qty'],
                    'rate'        => $item['rate'],
                    'tax_percent' => $item['tax_percent'] ?? 0,
                    'tax_amt'     => $item['tax_amt'] ?? 0,
                    'discount'    => $item['discount'] ?? 0,
                    'subtotal'    => $item['subtotal'],
                    'scanned_at'  => $item['scanned_at'] ?? $savedAt,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ];
            }

            if (!empty($cartItems)) {
                DB::table('stock_trf_wh_items')->insert($cartItems);
            }

            $currentSeq = (int) substr($invoiceNo, -6);

            DB::table('invoice_series')->updateOrInsert(
                [
                    'branch_code'   => $branch,
                    'terminal_code' => $terminal,
                    'fy_code'       => $request->input('fy_code'),
                    'user_id'       => $userId,
                    'doc_type'      => $docType,
                ],
                [
                    'mod'            => $request->input('mod', 'Online'),
                    'current_number' => $currentSeq,
                    'updated_at'     => now(),
                    'created_at'     => now(),
                ]
            );

            DB::commit();

            return response()->json([
                'success'    => true,
                'message'    => 'Stock transfer saved successfully.',
                'invoice_no' => $invoiceNo,
                'head_id'    => $headId,
                'next_seq'   => $currentSeq + 1,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Save failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /* =============================================
       GET /api/pos/branch/find?code=5080
    ============================================= */
    public function findBranch(Request $request)
    {
        $code = strtoupper(trim($request->query('code', '')));

        if (!$code) {
            return response()->json([
                'success' => false,
                'message' => 'Branch code is required.',
            ], 422);
        }

        $branch = DB::table('branches')
            ->where('branch_code', $code)
            ->where('is_active', 1)
            ->select(
                'branch_code',
                'branch_name',
                'address',
                'city',
                'state',
                'pin_code',
                'mobile_no as contact',
                'gst_number'
            )
            ->first();

        if (!$branch) {
            return response()->json([
                'success' => false,
                'branch'  => null,
                'message' => "Branch '{$code}' not found or inactive.",
            ], 404);
        }

        return response()->json(['success' => true, 'branch' => $branch]);
    }

    /* =============================================
       GET /api/pos/branch/search?q=...&filter=...&state=...&type=...
    ============================================= */
    public function searchBranch(Request $request)
    {
        $q      = strtoupper(trim($request->query('q', '')));
        $type   = $request->query('type', '');
        $state  = strtoupper(trim($request->query('state', '')));
        $filter = $request->query('filter', '');

        $query = DB::table('branches')
            ->where('is_active', 1)
            ->where(function ($q2) use ($q) {
                if ($q) {
                    $q2->where('branch_code', 'LIKE', "%{$q}%")
                        ->orWhere('branch_name', 'LIKE', "%{$q}%")
                        ->orWhere('state',       'LIKE', "%{$q}%")
                        ->orWhere('city',        'LIKE', "%{$q}%");
                }
            });

        if ($type === 'warehouse') {
            $query->where('branch_name', 'LIKE', 'WAREHOUSE%');
        }

        if ($filter === 'same_state' && $state) {
            $query->where(function ($q) use ($state) {
                $normalized = ($state === 'DELHI') ? ['DELHI', 'NEW DELHI'] : [$state];
                $q->whereRaw(
                    'UPPER(state) IN (' . implode(',', array_fill(0, count($normalized), '?')) . ')',
                    $normalized
                );
            });
        }

        if ($filter === 'out_of_state' && $state) {
            $query->where(function ($q) use ($state) {
                $normalized = ($state === 'DELHI') ? ['DELHI', 'NEW DELHI'] : [$state];
                $q->whereRaw(
                    'UPPER(state) NOT IN (' . implode(',', array_fill(0, count($normalized), '?')) . ')',
                    $normalized
                );
            });
        }

        $branches = $query
            ->orderBy('branch_name')
            ->limit(20)
            ->get(['branch_code', 'branch_name', 'address', 'state', 'city', 'pin_code']);

        return response()->json(['branches' => $branches]);
    }

    /* =============================================
       GET /api/pos/invoice-series
    ============================================= */
    public function getInvoiceSeries(Request $request)
    {
        $branch   = (string) $request->query('branch_code');
        $terminal = (string) $request->query('terminal_code');
        $fy       = (string) $request->query('fy_code');
        $docType  = (int)    $request->query('doc_type');
        $userId   = $request->query('user_id') ?? 0;

        $record = DB::table('invoice_series')
            ->where('branch_code',   $branch)
            ->where('terminal_code', $terminal)
            ->where('fy_code',       $fy)
            ->where('doc_type',      $docType)
            ->first();

        if (!$record) {
            DB::table('invoice_series')->insert([
                'branch_code'    => $branch,
                'terminal_code'  => $terminal,
                'fy_code'        => $fy,
                'user_id'        => $userId,
                'doc_type'       => $docType,
                'mod'            => 'Online',
                'current_number' => 0,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            $record = DB::table('invoice_series')
                ->where('branch_code',   $branch)
                ->where('terminal_code', $terminal)
                ->where('fy_code',       $fy)
                ->where('doc_type',      $docType)
                ->first();
        }

        return response()->json(['status' => true, 'rows' => [$record]]);
    }

    /* =============================================
       GET /api/invoice/{invoiceNo}  — PUBLIC
    ============================================= */
    public function getInvoiceByNo($invoiceNo)
    {
        $head = DB::table('stock_trf_wh_head')
            ->where('invoice_no', $invoiceNo)
            ->first();

        if (!$head) {
            return response()->json([
                'status'  => false,
                'message' => 'Invoice not found',
            ], 404);
        }

        $cart       = DB::table('stock_trf_wh_items')
                        ->where('invoice_no', $invoiceNo)
                        ->get()
                        ->toArray();

        $fromBranch = DB::table('branches')
                        ->where('branch_code', $head->from_branch_code)
                        ->first();

        $toBranch   = DB::table('branches')
                        ->where('branch_code', $head->to_branch_code)
                        ->first();

        $user       = DB::table('users')
                        ->where('id', $head->user_id)
                        ->select('id', 'name')
                        ->first();

        return response()->json([
            'status' => true,
            'data'   => [
                'invoice_no' => $head->invoice_no,
                'saved_at'   => $head->pos_bill_saved_at,
                'fromBranch' => $fromBranch,
                'toBranch'   => $toBranch,
                'cart'       => $cart,
                'summary'    => [
                    'qty'       => $head->total_qty,
                    'total'     => $head->total_amount,
                    'total_tax' => $head->total_tax,
                ],
                'user' => $user,
            ],
        ]);
    }
}