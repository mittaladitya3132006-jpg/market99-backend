<?php

namespace App\Http\Controllers; 

use App\Models\GiftVoucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class GiftVoucherController extends Controller
{
    // ── 1. CREATE ──────────────────────────────────────────────────────────────
    public function store(Request $request)
    {
        $request->validate([
            'amount'      => 'required|numeric|min:1',
            'expiry_date' => 'nullable|date|after:today',
            'quantity'    => 'nullable|integer|min:1|max:50',
        ]);

        $quantity = $request->input('quantity', 1);
        $created  = [];

        DB::connection('sqlsrv')->transaction(function () use ($request, $quantity, &$created) {
            for ($i = 0; $i < $quantity; $i++) {
                $created[] = GiftVoucher::create([
                    'voucher_no'    => $this->generateVoucherNo(),
                    'amount'        => $request->amount,
                    'balance'       => $request->amount,
                    'issued_by'     => Auth::id(),
                    'issued_at'     => now(),
                    'issued_branch' => Auth::user()->branch->branch_code ?? null,
                    'status'        => 'active',
                    'expiry_date'   => $request->expiry_date ?? null,
                    'sync_status'   => 0,
                ]);
            }
        });

        return response()->json([
            'status'  => true,
            'message' => "$quantity Gift Voucher(s) created successfully",
            'data'    => $created,
        ]);
    }

    // ── 2. VALIDATE (cashier use karega — GET) ─────────────────────────────────
    public function validateVoucher(Request $request, $voucher_no)
    {
        $gv = GiftVoucher::where('voucher_no', strtoupper(trim($voucher_no)))->first();

        if (!$gv) {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid voucher number',
            ], 404);
        }

        if ($gv->status === 'used') {
            return response()->json([
                'status'  => false,
                'message' => 'Voucher already used',
                'data'    => [
                    'used_in_invoice' => $gv->used_in_invoice,
                    'used_at'         => $gv->used_at,
                    'used_branch'     => $gv->used_branch,
                ],
            ], 422);
        }

        if ($gv->status === 'cancelled') {
            return response()->json([
                'status'  => false,
                'message' => 'Voucher has been cancelled',
            ], 422);
        }

        // Auto-expire check
        if ($gv->expiry_date && Carbon::parse($gv->expiry_date)->lt(now()->startOfDay())) {
            $gv->update(['status' => 'expired']);
            return response()->json([
                'status'  => false,
                'message' => 'Voucher has expired',
                'data'    => ['expiry_date' => $gv->expiry_date],
            ], 422);
        }

        if ($gv->status === 'expired') {
            return response()->json([
                'status'  => false,
                'message' => 'Voucher has expired',
            ], 422);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Voucher is valid',
            'data'    => [
                'voucher_no'    => $gv->voucher_no,
                'amount'        => $gv->amount,
                'balance'       => $gv->balance,
                'expiry_date'   => $gv->expiry_date ? Carbon::parse($gv->expiry_date)->toDateString() : null,
                'issued_branch' => $gv->issued_branch,
            ],
        ]);
    }

    // ── 3. REDEEM (bill confirm pe call hoga — POST) ───────────────────────────
    public function redeem(Request $request, $voucher_no)
    {
        $request->validate([
            'invoice_no'  => 'required|string',
            'amount_used' => 'required|numeric|min:0.01',
            'used_branch' => 'nullable|string',
        ]);

        $result = DB::connection('sqlsrv')->transaction(function () use ($request, $voucher_no) {
            // Lock row to prevent concurrent redemption
            $gv = GiftVoucher::where('voucher_no', strtoupper(trim($voucher_no)))
                              ->lockForUpdate()
                              ->first();

            if (!$gv) {
                abort(404, 'Invalid voucher');
            }

            if ($gv->status !== 'active') {
                abort(422, 'Voucher not active: ' . $gv->status);
            }

            // Re-check expiry inside transaction
            if ($gv->expiry_date && Carbon::parse($gv->expiry_date)->lt(now()->startOfDay())) {
                $gv->update(['status' => 'expired']);
                abort(422, 'Voucher has expired');
            }

            if ($request->amount_used > $gv->balance) {
                abort(422, 'Amount exceeds voucher balance of ₹' . $gv->balance);
            }

            $newBalance = round($gv->balance - $request->amount_used, 2);

            $gv->update([
                'balance'         => $newBalance,
                'status'          => $newBalance <= 0 ? 'used' : 'active', // partial use future-proof
                'used_in_invoice' => $request->invoice_no,
                'used_at'         => now(),
                'used_branch'     => $request->used_branch ?? Auth::user()->branch->branch_code ?? null,
                'sync_status'     => 1,
            ]);

            return [
                'voucher_no'  => $gv->voucher_no,
                'amount_used' => $request->amount_used,
                'balance'     => $newBalance,
                'status'      => $gv->fresh()->status,
            ];
        });

        return response()->json([
            'status'  => true,
            'message' => 'Voucher redeemed successfully',
            'data'    => $result,
        ]);
    }

    // ── 4. LIST / REPORT ───────────────────────────────────────────────────────
    public function index(Request $request)
    {
        $query = GiftVoucher::query();

        if ($request->filled('status'))     $query->where('status', $request->status);
        if ($request->filled('branch'))     $query->where('issued_branch', $request->branch);
        if ($request->filled('voucher_no')) $query->where('voucher_no', 'like', '%' . $request->voucher_no . '%');
        if ($request->filled('date_from'))  $query->whereDate('issued_at', '>=', $request->date_from);
        if ($request->filled('date_to'))    $query->whereDate('issued_at', '<=', $request->date_to);
        if ($request->filled('amount'))     $query->where('amount', $request->amount);

        $data = $query->orderByDesc('created_at')->paginate(50);

        return response()->json([
            'status' => true,
            'data'   => $data,
        ]);
    }

    // ── 5. CANCEL ──────────────────────────────────────────────────────────────
    public function cancel($voucher_no)
    {
        $gv = GiftVoucher::where('voucher_no', strtoupper(trim($voucher_no)))->first();

        if (!$gv) {
            return response()->json([
                'status'  => false,
                'message' => 'Voucher not found',
            ], 404);
        }

        if ($gv->status === 'used') {
            return response()->json([
                'status'  => false,
                'message' => 'Cannot cancel an already used voucher',
            ], 422);
        }

        if ($gv->status === 'cancelled') {
            return response()->json([
                'status'  => false,
                'message' => 'Voucher is already cancelled',
            ], 422);
        }

        $gv->update(['status' => 'cancelled']);

        return response()->json([
            'status'  => true,
            'message' => 'Voucher cancelled successfully',
        ]);
    }

    // ── Helper: Auto-generate unique voucher number ────────────────────────────
    private function generateVoucherNo(): string
    {
        $prefix = 'GV-' . now()->format('Ymd') . '-';

        // lockForUpdate ensures no two concurrent requests get same sequence
        $last = GiftVoucher::where('voucher_no', 'like', $prefix . '%')
                           ->lockForUpdate()
                           ->orderByDesc('voucher_no')
                           ->value('voucher_no');

        $seq = $last ? (intval(substr($last, -4)) + 1) : 1;

        return $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT); // GV-20260625-0001
    }
}