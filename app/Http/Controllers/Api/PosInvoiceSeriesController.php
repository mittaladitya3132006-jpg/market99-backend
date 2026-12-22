<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class PosInvoiceSeriesController extends Controller
{
    const CACHE_TTL = 10;

    /**
     * Cache key per terminal — user_id hataya, ab sirf
     * branch+terminal+fy+doc_type se track hota hai
     */
    private function cacheKey(int $branchCode, string $terminalCode, string $fyCode, string $docType = '1'): string
    {
        return "invoice_series:{$branchCode}:{$terminalCode}:{$fyCode}:{$docType}";
    }

    /**
     * GET
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'branch_code'   => 'required|integer',
            'terminal_code' => 'required|string',
            'fy_code'       => 'required|string',
            'doc_type'      => 'required|integer',
        ]);

        $docType = $validated['doc_type'] ?? '1';

        $key = $this->cacheKey(
            (int) $validated['branch_code'],
            $validated['terminal_code'],
            $validated['fy_code'],
            $docType
        );

        $rows = Cache::remember($key, self::CACHE_TTL, function () use ($validated, $docType) {
            $row = DB::table('invoice_series')
                ->where('branch_code',   $validated['branch_code'])
                ->where('terminal_code', $validated['terminal_code'])
                ->where('fy_code',       $validated['fy_code'])
                ->where('doc_type',      $docType)
                ->orderByDesc('current_number')
                ->first();

            if (!$row) {
                return [[
                    'branch_code'    => $validated['branch_code'],
                    'terminal_code'  => $validated['terminal_code'],
                    'fy_code'        => $validated['fy_code'],
                    'doc_type'       => $docType,
                    'current_number' => 0,
                ]];
            }

            return [(array) $row];
        });

        return response()->json([
            'status' => true,
            'rows'   => $rows,
        ]);
    }

    /**
     * POST: Generate
     */
    public function generate(Request $request)
    {
        $validated = $request->validate([
            'branch_code'   => 'required|integer',
            'terminal_code' => 'required|string',
            'fy_code'       => 'required|string',
            'doc_type'      => 'required|integer',
        ]);

        $docType = $request->input('doc_type', '1');

        DB::beginTransaction();

        try {
            $row = DB::table('invoice_series')
                ->where('branch_code',   $validated['branch_code'])
                ->where('terminal_code', $validated['terminal_code'])
                ->where('fy_code',       $validated['fy_code'])
                ->where('doc_type',      $docType)
                ->orderByDesc('current_number')
                ->lockForUpdate()
                ->first();

            if (!$row) {
                $next = 1;
                DB::table('invoice_series')->insert([
                    'branch_code'    => $validated['branch_code'],
                    'terminal_code'  => $validated['terminal_code'],
                    'fy_code'        => $validated['fy_code'],
                    'user_id'        => 0, // column abhi bhi NOT NULL hai — 0 hardcode
                    'current_number' => $next,
                    'doc_type'       => $docType,
                    'mod'            => $request->input('mod', 'Online'),
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
            } else {
                $next = $row->current_number + 1;
                DB::table('invoice_series')
                    ->where('id', $row->id)
                    ->update([
                        'current_number' => $next,
                        'doc_type'       => $docType,
                        'mod'            => $request->input('mod', 'Online'),
                        'updated_at'     => now(),
                    ]);
            }

            DB::commit();

            Cache::forget($this->cacheKey(
                (int) $validated['branch_code'],
                $validated['terminal_code'],
                $validated['fy_code'],
                $docType
            ));

            return response()->json([
                'status' => true,
                'number' => $next,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Generate failed',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * 📤 POST: Update
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'branch_code'    => 'required|integer',
            'terminal_code'  => 'required|string',
            'fy_code'        => 'required|string',
            'current_number' => 'required|integer|min:1',
            'doc_type'       => 'required|integer',
        ]);

        $docType = $request->input('doc_type', '1');

        DB::beginTransaction();

        try {
            $existing = DB::table('invoice_series')
                ->where('branch_code',   $validated['branch_code'])
                ->where('terminal_code', $validated['terminal_code'])
                ->where('fy_code',       $validated['fy_code'])
                ->where('doc_type',      $docType)
                ->orderByDesc('current_number')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                DB::table('invoice_series')
                    ->where('id', $existing->id)
                    ->update([
                        'current_number' => max($existing->current_number, $validated['current_number']),
                        'doc_type'       => $docType,
                        'mod'            => $request->input('mod', 'Online'),
                        'updated_at'     => now(),
                    ]);
            } else {
                DB::table('invoice_series')->insert([
                    'branch_code'    => $validated['branch_code'],
                    'terminal_code'  => $validated['terminal_code'],
                    'fy_code'        => $validated['fy_code'],
                    'user_id'        => 0, // column abhi bhi NOT NULL hai — 0 hardcode
                    'current_number' => $validated['current_number'],
                    'doc_type'       => $docType,
                    'mod'            => $request->input('mod', 'Online'),
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
            }

            DB::commit();

            Cache::forget($this->cacheKey(
                (int) $validated['branch_code'],
                $validated['terminal_code'],
                $validated['fy_code'],
                $docType
            ));

            return response()->json([
                'status'  => true,
                'message' => 'Invoice series updated successfully',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Update failed',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}