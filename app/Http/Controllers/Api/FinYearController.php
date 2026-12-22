<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class FinYearController extends Controller
{
    /*
    ============================================
    GET ALL FIN YEARS
    ============================================
    */
    public function index()
    {
        $years = DB::table('mst_fin_year')
            ->orderByDesc('start_date')
            ->get([
                'id',
                'fy_code',
                'label',
                'start_date',
                'end_date',
                'is_active',
            ])
            ->map(function ($y) {
                $y->is_active = (int) $y->is_active;
                return $y;
            });

        return response()->json($years);
    }

    /*
    ============================================
    CLOSE BOOKS
    ============================================
    */
    public function closeBooks()
    {
        $executionStart = microtime(true);

        $activeFY = DB::table('mst_fin_year')
            ->where('is_active', 1)
            ->first();

        if (!$activeFY) {
            return response()->json([
                'ok'  => false,
                'msg' => 'No active financial year found.',
            ], 422);
        }

        $today   = Carbon::today();
        $endDate = Carbon::parse($activeFY->end_date);

        if ($today->lt($endDate)) {

            $daysRemaining = $today->diffInDays($endDate);

            return response()->json([
                'ok'  => false,
                'msg' => "Books can only be closed on or after {$activeFY->end_date}. {$daysRemaining} days remaining.",
            ], 422);
        }

        /*
        ============================================
        NEXT FY
        ============================================
        */

        $currentEnd = Carbon::parse($activeFY->end_date);

        $newStart = $currentEnd->copy()->addDay();
        $newEnd   = $newStart->copy()->addYear()->subDay();

        $startYear = $newStart->year;
        $endYear   = $newEnd->year;

        $newFyCode = "{$startYear}{$endYear}";
        $newLabel  = "FY {$startYear}-" . substr($endYear, 2);

        /*
        ============================================
        DUPLICATE FY CHECK
        ============================================
        */

        $exists = DB::table('mst_fin_year')
            ->where('fy_code', $newFyCode)
            ->exists();

        if ($exists) {
            return response()->json([
                'ok'  => false,
                'msg' => "Financial year already exists.",
            ], 422);
        }

        /*
        ============================================
        SOURCE TABLES (current active FY)
        ============================================
        */

        $currentFyCode = $activeFY->fy_code;

        $sourceHeadTable        = "sl_head{$currentFyCode}";
        $sourceMpmTable         = "sl_mpm{$currentFyCode}";
        $sourceTransactionTable = "sl_transaction{$currentFyCode}";

        /*
        ============================================
        TARGET TABLES (new FY)
        ============================================
        */

        $slHeadTable        = "sl_head{$newFyCode}";
        $slMpmTable         = "sl_mpm{$newFyCode}";
        $slTransactionTable = "sl_transaction{$newFyCode}";

        $tables = [
            $slHeadTable,
            $slMpmTable,
            $slTransactionTable,
        ];

        /*
        ============================================
        TARGET TABLE DUPLICATE CHECK
        ============================================
        */

        foreach ($tables as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                return response()->json([
                    'ok'  => false,
                    'msg' => "Table already exists : {$table}",
                ], 422);
            }
        }

        /*
        ============================================
        TRANSACTION
        ============================================
        */

        try {

            DB::beginTransaction();

            /*
            ============================================
            OLD FY DEACTIVATE
            ============================================
            */

            DB::table('mst_fin_year')
                ->where('id', $activeFY->id)
                ->update([
                    'is_active'  => 0,
                    'updated_at' => now(),
                ]);

            /*
            ============================================
            NEW FY INSERT
            ============================================
            */

            DB::table('mst_fin_year')->insert([
                'fy_code'    => $newFyCode,
                'label'      => $newLabel,
                'start_date' => $newStart->toDateString(),
                'end_date'   => $newEnd->toDateString(),
                'is_active'  => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            /*
            ============================================
            CREATE TABLES
            Clone from current FY tables so any column
            added during the year is automatically
            carried forward — no manual sync needed.
            Falls back to hardcoded schema only when
            source table does not exist (first ever FY).
            ============================================
            */

            $this->createOrCloneTable($sourceHeadTable,        $slHeadTable,        'head');
            $this->createOrCloneTable($sourceMpmTable,         $slMpmTable,         'mpm');
            $this->createOrCloneTable($sourceTransactionTable, $slTransactionTable, 'transaction');

            /*
            ============================================
            SCHEMA VERIFICATION
            Ensures cloned tables match source exactly.
            Throws exception (triggers rollback) if any
            column is missing.
            ============================================
            */

            if (DB::getSchemaBuilder()->hasTable($sourceHeadTable)) {
                $this->verifySchemaMatch($sourceHeadTable,        $slHeadTable);
                $this->verifySchemaMatch($sourceMpmTable,         $slMpmTable);
                $this->verifySchemaMatch($sourceTransactionTable, $slTransactionTable);
            }

            DB::commit();

            $totalTime = round(microtime(true) - $executionStart, 4);

            Log::info("[FinYear] CloseBooks Success — new FY: {$newFyCode} | time: {$totalTime}s");

            return response()->json([
                'ok'  => true,
                'msg' => "Books closed successfully.",

                'data' => [

                    'new_fy' => [
                        'fy_code' => $newFyCode,
                        'label'   => $newLabel,
                    ],

                    'tables_created' => $tables,
                ]
            ]);

        } catch (\Exception $e) {

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error("[FinYear] CloseBooks Failed — " . $e->getMessage(), [
                'exception' => $e,
            ]);

            return response()->json([
                'ok'    => false,
                'msg'   => $e->getMessage(),
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    ============================================
    ELIGIBILITY CHECK
    ============================================
    */

    public function checkClosingEligibility()
    {
        $activeFY = DB::table('mst_fin_year')
            ->where('is_active', 1)
            ->first();

        if (!$activeFY) {
            return response()->json([
                'can_close'      => false,
                'msg'            => 'No active financial year found.',
            ]);
        }

        $today   = Carbon::today();
        $endDate = Carbon::parse($activeFY->end_date);

        $canClose = $today->gte($endDate);

        return response()->json([
            'can_close'      => $canClose,
            'current_fy'     => $activeFY,
            'days_remaining' => $canClose ? 0 : $today->diffInDays($endDate),
        ]);
    }

    /*
    ============================================
    CREATE OR CLONE TABLE

    Strategy:
      1. Agar source table exist karta hai
         → SELECT TOP 0 * INTO se exact clone
           (columns, types, defaults, identity
            sab copy ho jaate hain)
      2. Agar source table nahi mila
         → hardcoded schema use karo
           (pehli FY ka case)
    ============================================
    */

    private function createOrCloneTable(
        string $sourceTable,
        string $targetTable,
        string $type
    ): void {

        if (DB::getSchemaBuilder()->hasTable($sourceTable)) {

            // Clone: sirf structure, data nahi
            DB::statement("
                SELECT TOP 0 *
                INTO dbo.{$targetTable}
                FROM dbo.{$sourceTable}
            ");

            Log::info("[FinYear] Cloned {$sourceTable} → {$targetTable}");

        } else {

            // Fallback: hardcoded schema (first-time FY creation)
            Log::warning("[FinYear] Source table {$sourceTable} not found. Using hardcoded schema for {$targetTable}.");

            match ($type) {
                'head'        => $this->createSlHeadTable($targetTable),
                'mpm'         => $this->createSlMpmTable($targetTable),
                'transaction' => $this->createSlTransactionTable($targetTable),
            };
        }
    }

    /*
    ============================================
    VERIFY SCHEMA MATCH

    Source aur target ke columns compare karta hai.
    Koi b column missing ho to exception throw karta
    hai jisse transaction rollback ho jaata hai.
    ============================================
    */

    private function verifySchemaMatch(string $sourceTable, string $targetTable): void
    {
        $sourceColumns = $this->getColumnNames($sourceTable);
        $targetColumns = $this->getColumnNames($targetTable);

        $missing = array_diff($sourceColumns, $targetColumns);

        if (!empty($missing)) {
            throw new \Exception(
                "Schema mismatch! '{$targetTable}' mein ye columns missing hain: "
                . implode(', ', $missing)
            );
        }

        Log::info("[FinYear] Schema verified: {$sourceTable} ↔ {$targetTable} ✓");
    }

    /*
    ============================================
    GET COLUMN NAMES
    ============================================
    */

    private function getColumnNames(string $table): array
    {
        return DB::table('information_schema.columns')
            ->where('table_name', $table)
            ->orderBy('ordinal_position')
            ->pluck('column_name')
            ->map(fn($col) => strtolower($col))
            ->toArray();
    }

    /*
    ============================================
    CREATE sl_head  (fallback — first FY only)
    ============================================
    */

    private function createSlHeadTable(string $table): void
    {
        DB::statement("

        CREATE TABLE dbo.{$table} (

            id BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,

            invoice_no NVARCHAR(255) NOT NULL,
            branch_code NVARCHAR(10) NOT NULL,
            terminal_code NVARCHAR(10) NOT NULL,

            financial_year NVARCHAR(4) NOT NULL,
            fin_year NVARCHAR(20) NOT NULL,
            fy_code NVARCHAR(10) NULL,

            month_range NVARCHAR(7) NOT NULL,
            hour_range NVARCHAR(5) NOT NULL,

            customer_id BIGINT NULL,

            total_qty DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_discount DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_tax DECIMAL(12,2) NOT NULL DEFAULT 0,

            pos_bill_saved_at DATETIME NULL,

            print_status NVARCHAR(20) NOT NULL DEFAULT 'pending',

            tax_region NVARCHAR(20) NULL,
            gst_number NVARCHAR(50) NULL,
            gst_address NVARCHAR(MAX) NULL,
            ref_invoice_no NVARCHAR(MAX) NULL,

            cn_status BIGINT NOT NULL DEFAULT 0,

            print_count INT NOT NULL DEFAULT 0,

            last_printed_at DATETIME NULL,

            synced BIT NOT NULL DEFAULT 0,

            doc_type BIGINT NOT NULL DEFAULT 1,

            mod NVARCHAR(MAX) NULL,

            created_at DATETIME NULL,
            updated_at DATETIME NULL,

            user_id INT NOT NULL DEFAULT 0,

            sync_status TINYINT NOT NULL DEFAULT 0,
            sync_retry INT NOT NULL DEFAULT 0,

            sync_error NVARCHAR(MAX) NULL,

            last_sync_at DATETIME NULL,

            erp_order_no NVARCHAR(100) NULL,
            erp_order_code BIGINT NULL,
            erp_order_message NVARCHAR(MAX) NULL,
            erp_order_status TINYINT NULL,
            erp_order_print_file NVARCHAR(MAX) NULL,

            erp_invoice_no NVARCHAR(100) NULL,
            erp_bill_code BIGINT NULL,
            erp_bill_message NVARCHAR(MAX) NULL,
            erp_bill_status TINYINT NULL,
            erp_bill_print_file NVARCHAR(MAX) NULL,

            sale_order_response NVARCHAR(MAX) NULL,
            sale_bill_response NVARCHAR(MAX) NULL,

            order_synced_at DATETIME NULL,
            bill_synced_at DATETIME NULL,

            sync_locked BIT NOT NULL DEFAULT 0,
            sync_locked_at DATETIME NULL
        )

        ");
    }

    /*
    ============================================
    CREATE sl_mpm  (fallback — first FY only)
    ============================================
    */

    private function createSlMpmTable(string $table): void
    {
        DB::statement("

        CREATE TABLE dbo.{$table} (

            id BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,

            invoice_no NVARCHAR(255) NOT NULL,

            customer_id BIGINT NULL,

            branch_code NVARCHAR(255) NOT NULL,
            terminal_code NVARCHAR(255) NOT NULL,

            financial_year NVARCHAR(10) NOT NULL,

            mode NVARCHAR(255) NOT NULL,

            amount DECIMAL(12,2) NOT NULL,

            cn_adj_amount DECIMAL(12,2) NOT NULL DEFAULT 0,

            edc_terminal_id NVARCHAR(255) NULL,
            edc_tid NVARCHAR(50) NULL,
            edc_mid NVARCHAR(50) NULL,

            upi_vpa NVARCHAR(150) NULL,

            paytm_merchant_txn_id NVARCHAR(256) NULL,
            paytm_order_id NVARCHAR(50) NULL,
            paytm_rrn NVARCHAR(256) NULL,

            paytm_response_code NVARCHAR(256) NULL,
            paytm_response_msg NVARCHAR(800) NULL,

            rrn NVARCHAR(255) NULL,
            auth_code NVARCHAR(255) NULL,
            card_last4 NVARCHAR(255) NULL,

            status NVARCHAR(255) NOT NULL DEFAULT 'success',

            synced INT NOT NULL DEFAULT 0,

            pos_created_at DATETIME NULL,
            pos_bill_saved_at DATETIME NULL,

            created_at DATETIME NULL,
            updated_at DATETIME NULL,

            ref_invoice_no NVARCHAR(MAX) NULL,

            cn_adj_status BIGINT NOT NULL DEFAULT 0
        )

        ");
    }

    /*
    ============================================
    CREATE sl_transaction  (fallback — first FY only)
    ============================================
    */

    private function createSlTransactionTable(string $table): void
    {
        DB::statement("

        CREATE TABLE dbo.{$table} (

            id BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,

            invoice_no NVARCHAR(255) NOT NULL,

            branch_code NVARCHAR(255) NOT NULL,
            terminal_code NVARCHAR(255) NOT NULL,

            customer_id BIGINT NULL,

            financial_year NVARCHAR(10) NOT NULL,

            item_code NVARCHAR(255) NOT NULL,
            item_name NVARCHAR(255) NULL,
            print_desc NVARCHAR(255) NULL,
            scheme_code NVARCHAR(255) NULL,

            qty DECIMAL(12,2) NOT NULL,
            rate DECIMAL(12,2) NOT NULL,

            tax_percent DECIMAL(6,2) NOT NULL DEFAULT 0,

            discount DECIMAL(12,2) NOT NULL DEFAULT 0,

            subtotal DECIMAL(12,2) NOT NULL,

            pos_scanned_at DATETIME NULL,
            pos_bill_saved_at DATETIME NULL,
            pos_created_at DATETIME NULL,

            created_at DATETIME NULL,
            updated_at DATETIME NULL,

            ref_invoice_no NVARCHAR(MAX) NULL,

            cn_status BIGINT NOT NULL DEFAULT 0
        )

        ");
    }
}