<?php

namespace App\Http\Controllers;

use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ShiftController extends Controller
{
    // ── Day Start ──────────────────────────────────
    public function open(Request $request): JsonResponse
    {
        $request->validate([
            'opening_amount' => 'required|numeric|min:0',
        ]);

        $terminal = DB::table('pos_terminals')
                    ->where('user_id', auth()->id())
                    ->where('active', 1)
                    ->first();

        if (!$terminal) {
            return response()->json([
                'message' => 'You are not assigned to any active terminal. Please contact admin.',
            ], 422);
        }

        $existing = Shift::where('user_id', auth()->id())
                        ->where('status', 'open')
                        ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Your shift is already open.',
                'shift'   => $this->formatShift($existing),
            ], 422);
        }

        $shift = Shift::create([
            'user_id'        => auth()->id(),
            'terminal_id'    => $terminal->id,
            'branch_code'    => $terminal->branch_code,
            'terminal_code'  => $terminal->terminal_code,
            'opening_amount' => $request->opening_amount,
            'status'         => 'open',
            'opened_at'      => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        return response()->json([
            'message' => 'Day start done!',
            'shift'   => $this->formatShift($shift),
        ], 201);
    }

    // ── Day End ────────────────────────────────────
    public function close(Request $request, Shift $shift): JsonResponse
    {
        $request->validate([
            'closing_amount' => 'required|numeric|min:0',
            'cash_amount'    => 'required|numeric|min:0',
            'card_amount'    => 'required|numeric|min:0',
            'upi_amount'     => 'required|numeric|min:0',
            'notes'          => 'nullable|string',
        ]);

        if ($shift->isClosed()) {
            return response()->json([
                'message' => 'This shift is already closed.',
            ], 422);
        }

        if ((int) $shift->user_id !== (int) auth()->id()) {
            return response()->json([
                'message' => 'You can only close your own shift.',
            ], 403);
        }

        // ── Overall expected & difference (existing logic) ──
        $expected   = $shift->calculateExpectedAmount();
        $difference = $request->closing_amount - $expected;

        // ── Tender-wise expected: same logic as SaleSummaryController ──
        $cashExpected = 0;
        $cardExpected = 0;
        $upiExpected  = 0;

        try {
            $session = DB::table('pos_user_sessions')
                ->where('user_id', auth()->id())
                ->where('active', 1)
                ->first();

            if ($session) {
                $fy        = $session->fy_code;
                $userId    = auth()->id();
                $headTable = "sl_head{$fy}";
                $mpmTable  = "sl_mpm{$fy}";
                $todayStart = Carbon::now()->startOfDay()->format('Y-m-d H:i:s');
                $todayEnd   = Carbon::now()->endOfDay()->format('Y-m-d H:i:s');

                $cashierSale = DB::table("$headTable as h")
                    ->join("$mpmTable as m", 'h.invoice_no', '=', 'm.invoice_no')
                    ->whereBetween('h.created_at', [$todayStart, $todayEnd])
                    ->where('h.user_id', $userId)
                    ->whereIn('h.doc_type', [1, 2])
                    ->selectRaw("
                        SUM(CASE WHEN m.mode = 'cash' THEN m.amount ELSE 0 END) as cash,
                        SUM(CASE WHEN m.mode = 'card' THEN m.amount ELSE 0 END) as card,
                        SUM(CASE WHEN m.mode = 'upi'  THEN m.amount ELSE 0 END) as upi
                    ")
                    ->first();

                $cashExpected = (float) ($cashierSale->cash ?? 0);
                $cardExpected = (float) ($cashierSale->card ?? 0);
                $upiExpected  = (float) ($cashierSale->upi  ?? 0);
            }
        } catch (\Throwable $e) {
            \Log::warning('ShiftController@close: tender expected fetch failed', [
                'error' => $e->getMessage(),
            ]);
        }

        $shift->update([
            // existing fields
            'closing_amount'  => $request->closing_amount,
            'expected_amount' => $expected,
            'difference'      => $difference,
            'status'          => 'closed',
            'closed_at'       => Carbon::now()->format('Y-m-d H:i:s'),
            'notes'           => $request->notes,

            // tender-wise entered by cashier
            'cash_amount'     => $request->cash_amount,
            'card_amount'     => $request->card_amount,
            'upi_amount'      => $request->upi_amount,

            // tender-wise expected (from DB)
            'cash_expected'   => $cashExpected,
            'card_expected'   => $cardExpected,
            'upi_expected'    => $upiExpected,

            // tender-wise difference
            'cash_difference' => $request->cash_amount - $cashExpected,
            'card_difference' => $request->card_amount - $cardExpected,
            'upi_difference'  => $request->upi_amount  - $upiExpected,
        ]);

        return response()->json([
            'message' => 'Day end done!',
            'shift'   => $this->formatShift($shift),
            'summary' => $shift->getSummary(),
        ]);
    }

    // ── Current Open Shift ─────────────────────────
    public function current(): JsonResponse
    {
        $shift = Shift::where('user_id', auth()->id())
                    ->where('status', 'open')
                    ->with(['user'])
                    ->first();

        return response()->json([
            'shift' => $shift ? $this->formatShift($shift) : null,
        ]);
    }

    // ── Shift History (self, current user) ─────────
    public function index(): JsonResponse
    {
        $shifts = Shift::where('user_id', auth()->id())
                    ->latest()
                    ->paginate(15);

        $shifts->getCollection()->transform(function ($shift) {
            return $this->formatShift($shift);
        });

        return response()->json($shifts);
    }

    // ── Single Shift Detail ────────────────────────
    public function show(Shift $shift): JsonResponse
    {
        return response()->json([
            'shift' => $this->formatShift($shift->load('user')),
        ]);
    }

    // ── UI Report: date + branch mandatory ─────────
    // GET /api/shifts/report?date=2026-08-04&branch_code=BR01
    public function report(Request $request): JsonResponse
    {
        $request->validate([
            'date'        => ['required', 'date_format:Y-m-d'],
            'branch_code' => ['required', 'string'],
        ], [
            'date.required'        => 'Date is required to fetch shift data.',
            'date.date_format'     => 'Date must be in YYYY-MM-DD format.',
            'branch_code.required' => 'Branch is required to fetch shift data.',
        ]);

        $shifts = Shift::with('user')
            ->where('branch_code', $request->branch_code)
            ->whereDate('opened_at', $request->date)
            ->orderBy('opened_at')
            ->get();

        $formatted = $shifts->map(function ($shift) {
            return $this->formatShift($shift);
        });

        $summary = [
            'total_shifts'    => $shifts->count(),
            'opening_amount'  => (float) $shifts->sum('opening_amount'),
            'closing_amount'  => (float) $shifts->sum('closing_amount'),
            'expected_amount' => (float) $shifts->sum('expected_amount'),
            'difference'      => (float) $shifts->sum('difference'),
            'cash_amount'     => (float) $shifts->sum('cash_amount'),
            'card_amount'     => (float) $shifts->sum('card_amount'),
            'upi_amount'      => (float) $shifts->sum('upi_amount'),
            'cash_difference' => (float) $shifts->sum('cash_difference'),
            'card_difference' => (float) $shifts->sum('card_difference'),
            'upi_difference'  => (float) $shifts->sum('upi_difference'),
        ];

        return response()->json([
            'date'        => $request->date,
            'branch_code' => $request->branch_code,
            'summary'     => $summary,
            'shifts'      => $formatted,
        ]);
    }

    // ── Branch dropdown for the report filter UI ───
    // GET /api/shifts/branches
    public function branchesDropdown(): JsonResponse
    {
        $branches = DB::table('pos_terminals as t')
            ->join('branches as b', 'b.branch_code', '=', 't.branch_code')
            ->select('t.branch_code', 'b.branch_name')
            ->whereNotNull('t.branch_code')
            ->distinct()
            ->orderBy('b.branch_name')
            ->get()
            ->map(function ($row) {
                return [
                    'value' => $row->branch_code,
                    'label' => $row->branch_name,
                ];
            })
            ->values();

        return response()->json(['status' => true, 'data' => $branches]);
    }

    // ── Format Shift ──────────────────────────────
    private function formatShift($shift): array
    {
        return [
            'id'               => $shift->id,
            'user_id'          => $shift->user_id,
            'terminal_id'      => $shift->terminal_id,
            'branch_code'      => $shift->branch_code,
            'terminal_code'    => $shift->terminal_code,
            'opening_amount'   => $shift->opening_amount,
            'closing_amount'   => $shift->closing_amount,
            'expected_amount'  => $shift->expected_amount,
            'difference'       => $shift->difference,

            // tender-wise
            'cash_amount'      => $shift->cash_amount,
            'card_amount'      => $shift->card_amount,
            'upi_amount'       => $shift->upi_amount,
            'cash_expected'    => $shift->cash_expected,
            'card_expected'    => $shift->card_expected,
            'upi_expected'     => $shift->upi_expected,
            'cash_difference'  => $shift->cash_difference,
            'card_difference'  => $shift->card_difference,
            'upi_difference'   => $shift->upi_difference,

            'status'           => $shift->status,
            'notes'            => $shift->notes,

            'opened_at' => $shift->opened_at
                ? Carbon::parse($shift->opened_at)->timezone('Asia/Kolkata')->format('d-m-Y h:i A')
                : null,

            'closed_at' => $shift->closed_at
                ? Carbon::parse($shift->closed_at)->timezone('Asia/Kolkata')->format('d-m-Y h:i A')
                : null,

            'created_at' => $shift->created_at
                ? Carbon::parse($shift->created_at)->timezone('Asia/Kolkata')->format('d-m-Y h:i A')
                : null,

            'updated_at' => $shift->updated_at
                ? Carbon::parse($shift->updated_at)->timezone('Asia/Kolkata')->format('d-m-Y h:i A')
                : null,

            'user' => $shift->relationLoaded('user') ? $shift->user : null,
        ];
    }
}