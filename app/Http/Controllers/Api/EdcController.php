<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MstEdc;
use App\Services\Edc\EdcProviderFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;

class EdcController extends Controller
{
    /**
     * mid + tid ke basis pe EDC row DB se laata hai (1 hour cache).
     * merchant_key yahan decrypt karke ek non-persisted attribute
     * (decrypted_merchant_key) mein daal di jaati hai, taaki provider
     * factory ko plain key mil sake.
     */
    private function resolveEdc(string $mid, string $tid): MstEdc
    {
        $cacheKey = "mst_edc_{$mid}_{$tid}";

        $edc = Cache::remember($cacheKey, 3600, function () use ($mid, $tid) {
            return MstEdc::where('mid', $mid)
                ->where('tid', $tid)
                ->where('is_active', 1)
                ->first();
        });

        if (!$edc) {
            throw new \Exception("EDC config not found for MID: {$mid}, TID: {$tid}");
        }

        // merchant_key DB/cache mein encrypted hi rehti hai (accessor ke wajah se).
        // Use karne se pehle yahin decrypt kar rahe hain.
        if ($edc->merchant_key) {
            try {
                $edc->decrypted_merchant_key = Crypt::decryptString($edc->merchant_key);
            } catch (DecryptException $e) {
                // cache mein purani/corrupt encrypted value ho sakti hai -> fresh DB se try karo
                Cache::forget($cacheKey);

                $fresh = MstEdc::where('mid', $mid)
                    ->where('tid', $tid)
                    ->where('is_active', 1)
                    ->first();

                if (!$fresh || !$fresh->merchant_key) {
                    throw new \Exception("Merchant key decrypt failed for MID: {$mid}, TID: {$tid}");
                }

                try {
                    $fresh->decrypted_merchant_key = Crypt::decryptString($fresh->merchant_key);
                } catch (DecryptException $e) {
                    throw new \Exception("Merchant key decrypt failed for MID: {$mid}, TID: {$tid}");
                }

                Cache::put($cacheKey, $fresh, 3600);
                $edc = $fresh;
            }
        }

        return $edc;
    }

    public function requestPayment(Request $request)
    {
        $request->validate([
            'mid'                   => 'required|string',
            'tid'                   => 'required|string',
            'merchantTransactionId' => 'required|string',
            'invoiceNo'             => 'required|string',
            'transactionAmount'     => 'required|string',
            'paymentMode'           => 'required|string|in:ALL,CARD,QR',
        ]);

        try {
            $edc = $this->resolveEdc($request->mid, $request->tid);
            $provider = EdcProviderFactory::make($edc);

            $result = $provider->requestPayment($request->all());

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function checkStatus(Request $request)
    {
        $request->validate([
            'mid'                   => 'required|string',
            'tid'                   => 'required|string',
            'merchantTransactionId' => 'required|string',
        ]);

        try {
            $edc = $this->resolveEdc($request->mid, $request->tid);
            $provider = EdcProviderFactory::make($edc);

            $result = $provider->checkStatus($request->all());

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function voidTransaction(Request $request)
    {
        $request->validate([
            'mid'                   => 'required|string',
            'tid'                   => 'required|string',
            'merchantTransactionId' => 'required|string',
        ]);

        try {
            $edc = $this->resolveEdc($request->mid, $request->tid);
            $provider = EdcProviderFactory::make($edc);

            $result = $provider->voidTransaction($request->all());

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}