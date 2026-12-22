<?php

namespace App\Http\Controllers\POS;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerTaxProfile;
use Carbon\Carbon;

class CustomerController extends Controller
{
    /* =====================================================
        🔎 SEARCH CUSTOMER
    ===================================================== */
    public function search(Request $request)
    {
        $query = $request->q;

        if (!$query) {
            return response()->json([]);
        }

        // Sirf 10 digit phone number exact match
        if (strlen($query) !== 10 || !ctype_digit($query)) {
            return response()->json([]);
        }

        $customers = Customer::with(['address', 'taxProfile'])
            ->where('mobile', '=', $query)
            ->where('is_active', 1)
            ->limit(10)
            ->get();

        return response()->json($customers);
    }

    /* =====================================================
        👁 GET SINGLE CUSTOMER (DEFAULT LOAD)
    ===================================================== */
    public function show($id)
    {
        $customer = Customer::with(['address', 'taxProfile'])
            ->where('id', $id)
            ->where('is_active', 1)
            ->first();

        if (!$customer) {
            return response()->json([
                'message' => 'Customer not found'
            ], 404);
        }

        return response()->json($customer);
    }

    /* =====================================================
        ➕ CREATE CUSTOMER
    ===================================================== */
    public function store(Request $request)
    {
        $request->validate([
            'name'   => 'required|string|max:255',
            'mobile' => 'nullable|string|max:15',
            'customer_type' => 'required|in:walkin,retail,business'
        ]);

        DB::beginTransaction();

        try {

            // ---------------- DUPLICATE MOBILE CHECK ----------------
            // Same mobile pe naya row banane ke bajaye existing active
            // customer hi return kar do — POS ka search() flow already
            // "pehle mobile se dhoondo" pattern follow karta hai, isliye
            // yahan bhi wahi customer reuse hona chahiye, duplicate nahi.
            // lockForUpdate() taaki do parallel POS terminals same mobile
            // pe ek saath create na maar de (race condition guard).
            if ($request->mobile) {
                $existing = Customer::where('mobile', $request->mobile)
                    ->where('is_active', 1)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    DB::commit();

                    return response()->json([
                        'message'  => 'Customer already exists with this mobile number',
                        'data'     => $existing->fresh(['address', 'taxProfile']),
                        'existing' => true
                    ], 200);
                }
            }

            // ---------------- MAIN CUSTOMER RECORD ----------------
            // email, gstin, pan, company_name customers table se hata diye
            // gaye hain — ab ye address / tax-profile tables me jaate hain.
            $customer = Customer::create([
                'customer_code' => 'CUST' . time(),
                'customer_type' => $request->customer_type,
                'name'          => $request->name,
                'mobile'        => $request->mobile,
                'at_branch'     => $request->at_branch,
                'is_active'     => 1
            ]);

            /* ---------------- ADDRESS ---------------- */
            // email bhi is table me store hota hai, isliye sirf address_line1
            // pe condition rakhna galat tha — agar user sirf email bhare aur
            // address chhod de, to record hi na banta aur email save nahi hota.
            if ($request->address_line1 || $request->email) {
                CustomerAddress::create([
                    'customer_id'   => $customer->id,
                    'address_type'  => 'billing',
                    'address_line1' => $request->address_line1,
                    'address_line2' => $request->address_line2,
                    'city'          => $request->city,
                    'state'         => $request->state,
                    'pincode'       => $request->pincode,
                    'country'       => 'India',
                    'email'         => $request->email,
                    'is_default'    => 1
                ]);
            }

            /* ---------------- TAX PROFILE ---------------- */
            if ($request->gstin) {
                CustomerTaxProfile::create([
                    'customer_id'       => $customer->id,
                    'gstin'             => $request->gstin,
                    'pan'               => $request->pan,
                    'company_name'      => $request->company_name,
                    'place_of_supply'   => $request->place_of_supply,
                    'registration_type' => $request->registration_type,
                    'effective_from'    => Carbon::now()->format('Y-m-d H:i:s'),
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Customer created successfully',
                'data'    => $customer->fresh(['address', 'taxProfile'])
            ], 201);

        } catch (\Illuminate\Database\QueryException $e) {

            DB::rollBack();

            // 23000 = unique constraint violation. Agar DB level pe bhi
            // mobile pe unique index laga diya (recommended, migration
            // note neeche dekho), to ye fallback safety net ban jaata hai
            // us race-condition ke liye jo lockForUpdate() ke bawajood
            // bahut tight timing me theoretically ho sakta hai.
            if ($e->getCode() === '23000') {
                $existing = Customer::where('mobile', $request->mobile)
                    ->where('is_active', 1)
                    ->first();

                return response()->json([
                    'message'  => 'Customer already exists with this mobile number',
                    'data'     => $existing?->fresh(['address', 'taxProfile']),
                    'existing' => true
                ], 200);
            }

            return response()->json([
                'message' => $e->getMessage()
            ], 500);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /* =====================================================
        ✏ UPDATE CUSTOMER
    ===================================================== */
    public function update(Request $request, $id)
    {
        $request->validate([
            'name'   => 'required|string|max:255',
            'mobile' => 'nullable|string|max:15',
            'customer_type' => 'required|in:walkin,retail,business'
        ]);

        DB::beginTransaction();

        try {

            $customer = Customer::find($id);

            if (!$customer) {
                return response()->json([
                    'message' => 'Customer not found'
                ], 404);
            }

            /* ---------------- UPDATE MAIN TABLE ---------------- */

            $customer->update([
                'customer_type' => $request->customer_type,
                'name'          => $request->name,
                'mobile'        => $request->mobile,
                'at_branch'     => $request->at_branch,
            ]);

            /* ---------------- UPDATE OR CREATE ADDRESS ---------------- */

            if ($request->address_line1) {

                CustomerAddress::updateOrCreate(
                    [
                        'customer_id'  => $id,
                        'address_type' => 'billing'
                    ],
                    [
                        'address_line1' => $request->address_line1,
                        'address_line2' => $request->address_line2,
                        'city'          => $request->city,
                        'state'         => $request->state,
                        'pincode'       => $request->pincode,
                        'country'       => 'India',
                        'email'         => $request->email,
                        'is_default'    => 1
                    ]
                );
            }

            /* ---------------- UPDATE OR CREATE TAX PROFILE ---------------- */

            if ($request->gstin) {

                CustomerTaxProfile::updateOrCreate(
                    [
                        'customer_id' => $id
                    ],
                    [
                        'gstin'             => $request->gstin,
                        'pan'               => $request->pan,
                        'company_name'      => $request->company_name,
                        'place_of_supply'   => $request->place_of_supply,
                        'registration_type' => $request->registration_type,
                        'effective_from'    => Carbon::now()->format('Y-m-d H:i:s'),
                    ]
                );
            }

            DB::commit();

            return response()->json([
                'message' => 'Customer updated successfully',
                'data'    => $customer->fresh(['address', 'taxProfile'])
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }
}