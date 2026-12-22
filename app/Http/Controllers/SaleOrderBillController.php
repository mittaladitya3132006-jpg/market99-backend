<?php
// app/Http/Controllers/SaleOrderBillController.php

namespace App\Http\Controllers;

use App\Jobs\ProcessSaleOrderAndBill;
use Illuminate\Http\Request;

class SaleOrderBillController extends Controller
{
    public function createOrderAndBill(Request $request)
    {
        $request->validate([
            'Branch_Code'                  => 'required|integer',
            'Order_Prefix'                 => 'required|string',
            'Order_Date'                   => 'required|string',
            'Party_User_code'              => 'required|string',
            'Party_Order_No'               => 'required|string',
            'ListItems'                    => 'required|array|min:1',
            'ListItems.*.LogicUser_Code'   => 'required|string',
            'ListItems.*.Order_Qty'        => 'required|numeric|min:0.01',
            'ListItems.*.Rate'             => 'required|numeric|min:0',
            'AdvanceEntry'                 => 'sometimes|array',
            'AdvanceEntry.CashAmount'      => 'sometimes|numeric',
        ]);

        ProcessSaleOrderAndBill::dispatch(
            $request->all(),
            auth()->id() ?? 0
        )->onQueue('sale-sync');

        return response()->json([
            'success' => true,
            'message' => 'Sale order queue mein add ho gaya, background mein process hoga.',
        ], 202);
    }
}