<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;

class InvoicePdfController extends Controller
{
    /**
     * Financial year suffix — change if needed or pass dynamically
     */
    private string $fy = '20262027';

    /**
     * POST /api/invoices/generate-pdf
     *
     * Body (JSON):
     *   { "invoice_no": "S080A27000022" }          ← single
     *   { "invoice_nos": ["S080A27000022", ...] }   ← bulk
     */
    public function generate(Request $request)
    {
        $request->validate([
            'invoice_no'  => 'nullable|string',
            'invoice_nos' => 'nullable|array',
            'invoice_nos.*' => 'string',
        ]);

        // Build list of invoice numbers to process
        $invoiceNos = [];

        if ($request->filled('invoice_no')) {
            $invoiceNos[] = $request->invoice_no;
        } elseif ($request->filled('invoice_nos')) {
            $invoiceNos = $request->invoice_nos;
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Provide invoice_no or invoice_nos'
            ], 422);
        }

        $results = [];

        foreach ($invoiceNos as $invoiceNo) {
            try {
                $result = $this->generateSingle($invoiceNo);
                $results[] = $result;
            } catch (\Exception $e) {
                $results[] = [
                    'invoice_no' => $invoiceNo,
                    'success'    => false,
                    'message'    => $e->getMessage(),
                ];
            }
        }

        $successCount = collect($results)->where('success', true)->count();

        return response()->json([
            'success' => $successCount > 0,
            'total'   => count($results),
            'generated' => $successCount,
            'results' => $results,
        ]);
    }

    /**
     * Generate PDF for a single invoice_no
     */
    private function generateSingle(string $invoiceNo): array
    {
        // 1. Fetch invoice header
        $invoice = DB::table("sl_head{$this->fy}")
            ->where('invoice_no', $invoiceNo)
            ->first();

        if (!$invoice) {
            throw new \Exception("Invoice not found: {$invoiceNo}");
        }

        // 2. Fetch branch details
        $branch = DB::table('branches')
            ->where('branch_code', $invoice->branch_code)
            ->first();

        if (!$branch) {
            throw new \Exception("Branch not found for branch_code: {$invoice->branch_code}");
        }

        // 3. Fetch line items
        $items = DB::table("sl_transaction{$this->fy}")
            ->where('invoice_no', $invoiceNo)
            ->get();

        if ($items->isEmpty()) {
            throw new \Exception("No items found for invoice: {$invoiceNo}");
        }

        // 4. Fetch payment modes (optional — for reference)
        $payments = DB::table("sl_mpm{$this->fy}")
            ->where('invoice_no', $invoiceNo)
            ->get();

        // 5. Generate PDF
        $pdf = Pdf::loadView('invoices.tax_invoice', [
            'invoice'  => $invoice,
            'branch'   => $branch,
            'items'    => $items,
            'payments' => $payments,
        ])
        ->setPaper([0, 0, 595.28, 841.89], 'portrait')
        ->setOptions([
            'defaultFont'          => 'sans-serif',
            'isHtml5ParserEnabled' => true,
            'isRemoteEnabled'      => false,
            'dpi'                  => 96,
            'margin_top'           => 8,
            'margin_bottom'        => 8,
            'margin_left'          => 8,
            'margin_right'         => 8,
            'isPhpEnabled'         => true,
        ]);

        // 6. Save to storage/app/private/invoices/{branch_code}/
        $folderPath = storage_path("app/private/invoices/{$invoice->branch_code}");

        if (!is_dir($folderPath)) {
            mkdir($folderPath, 0755, true);
        }

        $filename = "{$invoiceNo}.pdf";
        $fullPath = "{$folderPath}/{$filename}";

        file_put_contents($fullPath, $pdf->output());

        return [
            'invoice_no' => $invoiceNo,
            'success'    => true,
            'path'       => $fullPath,
            'message'    => 'PDF generated successfully',
        ];
    }

    /**
     * GET /api/invoices/generate-all
     * Generate PDFs for ALL invoices in sl_head table
     * Use carefully — can be slow for large datasets
     */
    public function generateAll(Request $request)
    {
        $invoiceNos = DB::table("sl_head{$this->fy}")
            ->pluck('invoice_no')
            ->toArray();

        if (empty($invoiceNos)) {
            return response()->json([
                'success' => false,
                'message' => 'No invoices found in database',
            ]);
        }

        $results = [];

        foreach ($invoiceNos as $invoiceNo) {
            try {
                $result = $this->generateSingle($invoiceNo);
                $results[] = $result;
            } catch (\Exception $e) {
                $results[] = [
                    'invoice_no' => $invoiceNo,
                    'success'    => false,
                    'message'    => $e->getMessage(),
                ];
            }
        }

        $successCount = collect($results)->where('success', true)->count();

        return response()->json([
            'success'   => true,
            'total'     => count($results),
            'generated' => $successCount,
            'failed'    => count($results) - $successCount,
            'results'   => $results,
        ]);
    }
}