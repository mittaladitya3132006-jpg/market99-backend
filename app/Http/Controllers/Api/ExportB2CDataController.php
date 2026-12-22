<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Exports Central_Sale_Sync_AR_Header + _AR_Line to a single XLSX
 * with two worksheets ("Header" and "Line").
 *
 * - date is required.
 * - branch_code is optional and accepts one or more comma-separated
 *   codes (e.g. branch_code=5003 or branch_code=5003,5004,5005).
 *   If omitted, ALL branches for that date are exported.
 */
class ExportB2CDataController extends Controller
{
    /**
     * GET /api/debug/export-b2c-data?date=2026-09-06&branch_code=5003,5004
     */
    public function export(Request $request)
    {
        set_time_limit(180);
        ini_set('memory_limit', '512M');

        $request->validate([
            'date'        => 'required|date_format:Y-m-d',
            'branch_code' => 'nullable|string',
        ]);

        $date = $request->query('date');

        $branchCodes = [];
        if ($request->filled('branch_code')) {
            $branchCodes = array_filter(array_map('trim', explode(',', $request->query('branch_code'))));
        }

        $headerQuery = DB::connection('sqlsrv')
            ->table('Central_Sale_Sync_AR_Header')
            ->whereDate('TRANSACTION_DATE', $date);

        if (!empty($branchCodes)) {
            $headerQuery->whereIn('Branch_Code', $branchCodes);
        }

        $headers = $headerQuery->get();

        if ($headers->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'No data found for the given date/branch(es).',
            ]);
        }

        $transactionNumbers = $headers->pluck('TRANSACTION_NUMBER')->toArray();

        $lines = DB::connection('sqlsrv')
            ->table('Central_Sale_Sync_AR_Line')
            ->whereIn('TRANSACTION_NUMBER', $transactionNumbers)
            ->get();

        // ── Build the XLSX (2 sheets) ───────────────────────────
        $spreadsheet = new Spreadsheet();

        $headerSheet = $spreadsheet->getActiveSheet();
        $headerSheet->setTitle('Header');
        $this->writeSheet($headerSheet, $headers);

        $lineSheet = $spreadsheet->createSheet();
        $lineSheet->setTitle('Line');
        $this->writeSheet($lineSheet, $lines);

        $branchLabel = !empty($branchCodes) ? implode('-', $branchCodes) : 'AllBranches';
        $fileName = "b2c_data_{$branchLabel}_{$date}.xlsx";
        $tempPath = storage_path('app/' . $fileName);

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return response()->download($tempPath, $fileName)->deleteFileAfterSend(true);
    }

    protected function writeSheet($sheet, $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $columns = array_keys((array) $rows->first());

        foreach ($columns as $i => $col) {
            $sheet->setCellValueByColumnAndRow($i + 1, 1, $col);
        }

        $rowNum = 2;
        foreach ($rows as $row) {
            $rowArray = (array) $row;
            foreach ($columns as $i => $col) {
                $value = $rowArray[$col] ?? null;
                $sheet->setCellValueByColumnAndRow($i + 1, $rowNum, is_object($value) || is_array($value) ? (string) json_encode($value) : (string) $value);
            }
            $rowNum++;
        }
    }
}