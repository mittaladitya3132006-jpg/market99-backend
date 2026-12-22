<?php
namespace App\Http\Controllers\Api; 

use Illuminate\Http\Request;
use App\Models\SalesHourlySummary;
use App\Http\Controllers\Controller; 

class HourlySummaryController extends Controller
{
    public function storeHourlySummary(Request $request)
    {
        $validated = $request->validate([
            '*.branch_code'    => 'required|string|max:20',
            '*.terminal_code'  => 'nullable|string|max:20',
            '*.summary_time'   => 'required|date',
            '*.bill_count'     => 'required|integer|min:0',
            '*.total_qty'      => 'nullable|numeric',
            '*.total_amount'   => 'required|numeric|min:0',
            '*.total_discount' => 'nullable|numeric',
            '*.total_tax'      => 'nullable|numeric',
            '*.total_sgst'     => 'nullable|numeric|min:0',
            '*.total_cgst'     => 'nullable|numeric|min:0',
            '*.total_igst'     => 'nullable|numeric|min:0',
        ]);

        $saved = [];

        foreach ($validated as $row) {
            $saved[] = SalesHourlySummary::updateOrCreate(
                [
                    'branch_code'   => $row['branch_code'],
                    'terminal_code' => $row['terminal_code'] ?? null,
                    'summary_hour'  => date('Y-m-d H:00:00', strtotime($row['summary_time'])),
                ],
                [
                    'bill_count'     => $row['bill_count'],
                    'total_qty'      => $row['total_qty'] ?? 0,
                    'total_amount'   => $row['total_amount'],
                    'total_discount' => $row['total_discount'] ?? 0,
                    'total_tax'      => $row['total_tax'] ?? 0,
                    'total_sgst'     => $row['total_sgst'] ?? 0,
                    'total_cgst'     => $row['total_cgst'] ?? 0,
                    'total_igst'     => $row['total_igst'] ?? 0,
                    'received_at'    => now(),
                ]
            );
        }

        return response()->json([
            'status' => 'ok',
            'data'   => $saved,
        ]);
    }
}
