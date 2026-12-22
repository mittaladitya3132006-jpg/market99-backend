<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

class Shift extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'terminal_id',
        'branch_code',
        'terminal_code',
        'opening_amount',
        'closing_amount',
        'expected_amount',
        'difference',
        'status',
        'opened_at',
        'closed_at',
        'notes',

        // ── tender-wise ──
        'cash_amount',
        'card_amount',
        'upi_amount',
        'cash_expected',
        'card_expected',
        'upi_expected',
        'cash_difference',
        'card_difference',
        'upi_difference',
    ];

    protected $casts = [
        'opening_amount'  => 'decimal:2',
        'closing_amount'  => 'decimal:2',
        'expected_amount' => 'decimal:2',
        'difference'      => 'decimal:2',
        'cash_amount'     => 'decimal:2',
        'card_amount'     => 'decimal:2',
        'upi_amount'      => 'decimal:2',
        'cash_expected'   => 'decimal:2',
        'card_expected'   => 'decimal:2',
        'upi_expected'    => 'decimal:2',
        'cash_difference' => 'decimal:2',
        'card_difference' => 'decimal:2',
        'upi_difference'  => 'decimal:2',
        'opened_at'       => 'datetime',
        'closed_at'       => 'datetime',
    ];

    // ── Financial Year Helper ──────────────────────
    public function getFinancialYear(): string
    {
        $month = (int) $this->opened_at->format('m');
        $year  = (int) $this->opened_at->format('Y');

        if ($month >= 4) {
            return $year . ($year + 1);
        } else {
            return ($year - 1) . $year;
        }
    }

    // ── Dynamic Table Names ────────────────────────
    public function getHeadTable(): string
    {
        return 'sl_head' . $this->getFinancialYear();
    }

    public function getTransactionTable(): string
    {
        return 'sl_transaction' . $this->getFinancialYear();
    }

    public function getMpmTable(): string
    {
        return 'sl_mpm' . $this->getFinancialYear();
    }

    // ── Relationships ──────────────────────────────
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // ── Calculate Expected Cash ────────────────────
    public function calculateExpectedAmount(): float
    {
        $headTable = $this->getHeadTable();
        $mpmTable  = $this->getMpmTable();

        $totalCash = DB::table("$mpmTable as m")
            ->join("$headTable as h", 'h.invoice_no', '=', 'm.invoice_no')
            ->where('h.branch_code', $this->branch_code ?? auth()->user()->branch_code)
            ->where('h.user_id', $this->user_id)
            ->where('m.mode', 'CASH')
            ->where('m.status', 'success')
            ->whereBetween('h.pos_bill_saved_at', [
                $this->opened_at,
                $this->closed_at ?? now(),
            ])
            ->sum('m.amount');

        return (float) $this->opening_amount + (float) $totalCash;
    }
    // ── Shift Summary (Day End Report) ────────────
    public function getSummary(): array
    {
        $headTable = $this->getHeadTable();
        $mpmTable  = $this->getMpmTable();

        $from = $this->opened_at;
        $to   = $this->closed_at ?? now();

        $branchCode   = auth()->user()->branch_code;
        $terminalCode = $this->terminalCode();

        $totalInvoices = DB::table($headTable)
            ->where('branch_code', $branchCode)
            ->where('terminal_code', $terminalCode)
            ->whereBetween('pos_bill_saved_at', [$from, $to])
            ->count();

        $totalAmount = DB::table($headTable)
            ->where('branch_code', $branchCode)
            ->where('terminal_code', $terminalCode)
            ->whereBetween('pos_bill_saved_at', [$from, $to])
            ->sum('total_amount');

        $paymentModes = DB::table($mpmTable)
            ->where('branch_code', $branchCode)
            ->where('terminal_code', $terminalCode)
            ->where('status', 'success')
            ->whereBetween('pos_bill_saved_at', [$from, $to])
            ->groupBy('mode')
            ->select('mode', DB::raw('SUM(amount) as total'))
            ->get();

        return [
            'total_invoices' => $totalInvoices,
            'total_amount'   => $totalAmount,
            'payment_modes'  => $paymentModes,
            'opening_amount' => $this->opening_amount,
            'expected_cash'  => $this->calculateExpectedAmount(),
        ];
    }

    // ── Private Helpers ────────────────────────────
    private function terminalCode(): string
    {
        return DB::table('pos_terminals')
            ->where('id', $this->terminal_id)
            ->value('terminal_code') ?? '';
    }

    // ── Scopes ─────────────────────────────────────
    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeClosed($query)
    {
        return $query->where('status', 'closed');
    }

    // ── Helpers ────────────────────────────────────
    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }
}