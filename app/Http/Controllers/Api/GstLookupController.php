<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApiConfigService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class GstLookupController extends Controller
{
    public function __construct(private ApiConfigService $apiConfigService) {}

    public function lookup(Request $request)
    {
        $gstin = strtoupper(trim($request->input('gstin')));

        if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $gstin)) {
            return response()->json([
                'status'  => 0,
                'message' => 'Invalid GSTIN format'
            ], 422);
        }

        try {
            Log::info('GST Lookup - API call ho rahi hai', ['gstin' => $gstin]);

            $result = $this->apiConfigService->call(
                'GSTZEN_VALIDATOR',
                ['gstin' => $gstin]
            );

            Log::info('GST API Response', [
                'status_code' => $result['status_code'],
                'success'     => $result['success'],
            ]);

            $apiResponse = $result['response'];

            // HTTP error + business error + valid field missing — teeno check
            $apiFailed = !$result['success']
                || (isset($apiResponse['status']) && $apiResponse['status'] === 0)
                || !isset($apiResponse['valid']);

            if ($apiFailed) {
                // ✅ DB se cached data return karo lekin UPDATE/INSERT mat karo
                $cached = DB::table('mst_gst_lookup')
                    ->where('gstin', $gstin)
                    ->first();

                if ($cached) {
                    $cachedData = json_decode($cached->response, true);

                    // ✅ Cached data valid hai tabhi return karo
                    if (!empty($cachedData['company_details']) && isset($cachedData['valid'])) {
                        Log::warning('GST API failed, returning cached DB data', ['gstin' => $gstin]);

                        return response()->json(array_merge($cachedData, [
                            '_source'     => 'cache',
                            '_cache_note' => 'Live API unavailable, showing last saved data'
                        ]));
                    }
                }

                Log::error('GST API failed and no valid cached data found', ['gstin' => $gstin]);

                return response()->json([
                    'status'  => 0,
                    'message' => $apiResponse['message'] ?? 'GST API error aur koi cached data bhi nahi mila',
                    'error'   => $apiResponse
                ], 500);
            }

            // ✅ Yahan tak sirf tab aayega jab API ne valid data diya ho
            $data        = $apiResponse;
            $details     = $data['company_details'] ?? [];
            $stateInfo   = $details['state_info']   ?? [];
            $newResponse = json_encode($data);

            // ✅ Extra safety — company_details empty hai to DB mat chhuo
            if (empty($details)) {
                Log::warning('GST API returned no company details, skipping DB save', ['gstin' => $gstin]);
                return response()->json($data);
            }

            $existing = DB::table('mst_gst_lookup')
                ->where('gstin', $gstin)
                ->first();

            if ($existing) {
                if ($existing->response !== $newResponse) {
                    Log::info('GST Lookup - Data changed, updating', ['gstin' => $gstin]);

                    DB::table('mst_gst_lookup')
                        ->where('id', $existing->id)
                        ->update([
                            'is_valid'          => $data['valid']                  ?? false,
                            'pan'               => $details['pan']                 ?? null,
                            'legal_name'        => $details['legal_name']          ?? null,
                            'trade_name'        => $details['trade_name']          ?? null,
                            'company_status'    => $details['company_status']      ?? null,
                            'gst_type'          => $details['gst_type']            ?? null,
                            'einvoice_status'   => $details['einvoice_status']     ?? null,
                            'state'             => $details['state']               ?? null,
                            'state_code'        => $stateInfo['code']              ?? null,
                            'state_name'        => $stateInfo['name']              ?? null,
                            'state_alpha_code'  => $stateInfo['alpha_code']        ?? null,
                            'registration_date' => !empty($details['registration_date']) ? $details['registration_date'] : null,
                            'cancellation_date' => !empty($details['cancellation_date']) ? $details['cancellation_date'] : null,
                            'response'          => $newResponse,
                            'updated_at'        => now(),
                        ]);

                    DB::table('mst_gst_lookup_addresses')
                        ->where('gst_lookup_id', $existing->id)
                        ->delete();

                    if (!empty($details['pradr'])) {
                        $this->saveAddress($existing->id, 'pradr', $details['pradr']);
                    }

                    if (!empty($details['adadr']) && is_array($details['adadr'])) {
                        foreach ($details['adadr'] as $addr) {
                            $this->saveAddress($existing->id, 'adadr', $addr);
                        }
                    }
                } else {
                    Log::info('GST Lookup - No change, skipping update', ['gstin' => $gstin]);
                }

                return response()->json($data);
            }

            // New record insert
            Log::info('GST Lookup - New record, inserting', ['gstin' => $gstin]);

            $logId = DB::table('mst_gst_lookup')->insertGetId([
                'gstin'             => $gstin,
                'is_valid'          => $data['valid']                  ?? false,
                'pan'               => $details['pan']                 ?? null,
                'legal_name'        => $details['legal_name']          ?? null,
                'trade_name'        => $details['trade_name']          ?? null,
                'company_status'    => $details['company_status']      ?? null,
                'gst_type'          => $details['gst_type']            ?? null,
                'einvoice_status'   => $details['einvoice_status']     ?? null,
                'state'             => $details['state']               ?? null,
                'state_code'        => $stateInfo['code']              ?? null,
                'state_name'        => $stateInfo['name']              ?? null,
                'state_alpha_code'  => $stateInfo['alpha_code']        ?? null,
                'registration_date' => !empty($details['registration_date']) ? $details['registration_date'] : null,
                'cancellation_date' => !empty($details['cancellation_date']) ? $details['cancellation_date'] : null,
                'response'          => $newResponse,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);

            if (!empty($details['pradr'])) {
                $this->saveAddress($logId, 'pradr', $details['pradr']);
            }

            if (!empty($details['adadr']) && is_array($details['adadr'])) {
                foreach ($details['adadr'] as $addr) {
                    $this->saveAddress($logId, 'adadr', $addr);
                }
            }

            return response()->json($data);

        } catch (\Exception $e) {
            Log::error('GST Lookup Failed', [
                'gstin' => $gstin,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'status'  => 0,
                'message' => 'Lookup failed: ' . $e->getMessage()
            ], 500);
        }
    }

    private function saveAddress(int $logId, string $type, array $addr): void
    {
        DB::table('mst_gst_lookup_addresses')->insert([
            'gst_lookup_id'    => $logId,
            'address_type'     => $type,
            'addr'             => $addr['addr']             ?? null,
            'addr1'            => $addr['addr1']            ?? null,
            'addr2'            => $addr['addr2']            ?? null,
            'loc'              => $addr['loc']              ?? null,
            'street'           => $addr['street']           ?? null,
            'city'             => $addr['city']             ?? null,
            'district'         => $addr['district']         ?? null,
            'pincode'          => $addr['pincode']          ?? null,
            'pinc'             => $addr['pinc']             ?? null,
            'building_number'  => $addr['building_number']  ?? null,
            'building_name'    => $addr['building_name']    ?? null,
            'floor_number'     => $addr['floor_number']     ?? null,
            'locality'         => $addr['locality']         ?? null,
            'landmark'         => $addr['landmark']         ?? null,
            'state_in_address' => $addr['state_in_address'] ?? null,
            'latitude'         => $addr['latitude']         ?? null,
            'longitude'        => $addr['longitude']        ?? null,
            'geocode_level'    => $addr['geocode_level']    ?? null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }
}