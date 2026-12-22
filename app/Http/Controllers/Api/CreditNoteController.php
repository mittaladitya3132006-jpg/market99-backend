<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CreditNoteController extends Controller
{
    /* =====================================================
       🔍 SEARCH INVOICES
    ===================================================== */
    public function search(Request $request)
    {
        try {
            /* =====================================================
               🔐 AUTH + SESSION
            ===================================================== */
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized access'
                ], 401);
            }

            $session = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('active', 1)
                ->first();

            if (!$session) {
                return response()->json([
                    'status' => false,
                    'message' => 'Session expired. Please login again.'
                ], 401);
            }

            $fy = $session->fy_code;

            /* =====================================================
               🧠 DYNAMIC TABLES
            ===================================================== */
            $headTable = "sl_head{$fy}";
            $mpmTable  = "sl_mpm{$fy}";

            /* =====================================================
               📦 QUERY
            ===================================================== */
            $data = DB::table("$headTable as h")
                ->join("$mpmTable as m", 'h.invoice_no', '=', 'm.invoice_no')
                ->where('m.cn_adj_status', 0)
                ->where('h.doc_type', 3)
                ->select(
                    'm.invoice_no',
                    DB::raw('SUM(h.total_qty) as total_qty'),
                    DB::raw('SUM(h.total_amount) as total_amount')
                )
                ->groupBy('m.invoice_no')
                ->orderByDesc('m.invoice_no')
                ->limit(50)
                ->get();

            /* =====================================================
               🚀 RESPONSE
            ===================================================== */
            return response()->json([
                'status' => true,
                'message' => 'Invoices fetched successfully',

                'data' => $data,

                'meta' => [
                    'financial_year' => $fy,
                    'count' => $data->count()
                ]
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /* =====================================================
       ITEMS OF SELECTED INVOICE
    ===================================================== */
    public function items(Request $request, $invoice_no)
    {
        try {
            /* =====================================================
               🔐 AUTH + SESSION
            ===================================================== */
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized access'
                ], 401);
            }

            $session = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('active', 1)
                ->first();

            if (!$session) {
                return response()->json([
                    'status' => false,
                    'message' => 'Session expired. Please login again.'
                ], 401);
            }

            $fy = $session->fy_code;

            /* =====================================================
               🧠 DYNAMIC TABLES
            ===================================================== */
            $headTable = "sl_head{$fy}";
            $mpmTable  = "sl_mpm{$fy}";

            /* =====================================================
               📦 QUERY
            ===================================================== */
            $items = DB::table("$headTable as h")
                ->join("$mpmTable as m", 'h.invoice_no', '=', 'm.invoice_no')
                ->where('h.invoice_no', $invoice_no)
                ->where('h.cn_status', 0)
                ->where('h.doc_type', 3)
                ->select(
                    'm.*' // ya specific columns le sakte ho
                )
                ->get();

            /* =====================================================
               🚀 RESPONSE
            ===================================================== */
            return response()->json([
                'status' => true,
                'message' => 'Invoice items fetched successfully',

                'data' => $items,

                'meta' => [
                    'invoice_no' => $invoice_no,
                    'financial_year' => $fy,
                    'count' => $items->count()
                ]
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}