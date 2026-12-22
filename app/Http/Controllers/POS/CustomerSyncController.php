<?php

namespace App\Http\Controllers\POS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Customer;
use Carbon\Carbon;

class CustomerSyncController extends Controller
{
    public function index(Request $request)
    {
        $lastSync = $request->query('last_sync');

        $query = Customer::where('is_active', 1)
            ->with(['taxProfile:customer_id,gstin']);

        if ($lastSync) {
            $query->where('updated_at', '>', Carbon::parse($lastSync)->format('Y-m-d H:i:s'));
        }

        $customers = $query->select([
            'id',
            'customer_code',
            'customer_type',
            'name',
            'mobile',
            'is_active',
            'updated_at'
        ])->get()->map(function ($customer) {
            $customer->gstin = $customer->taxProfile->gstin ?? null;
            unset($customer->taxProfile); // response flat rakhne ke liye, POS terminal ke existing structure se match karega
            return $customer;
        });

        return response()->json([
            'data' => $customers,
            'server_time' => now()
        ]);
    }
}