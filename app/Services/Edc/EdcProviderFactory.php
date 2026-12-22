<?php

namespace App\Services\Edc;

use App\Models\MstEdc;
use App\Services\Edc\Contracts\EdcProviderInterface;
use App\Services\Edc\Providers\PaytmEdcProvider;

class EdcProviderFactory
{
    /**
     * MstEdc row ke 'provider' column ke basis pe sahi provider class return karta hai.
     */
    public static function make(MstEdc $edc): EdcProviderInterface
    {
        $provider = strtolower(trim((string) $edc->provider));

        return match ($provider) {
            'paytm' => new PaytmEdcProvider($edc),

            // Future: jab Pine Labs integrate karoge, bas ye line add karni hogi:
            // 'pinelabs' => new PineLabsEdcProvider($edc),

            default => throw new \Exception("Unsupported EDC provider: '{$edc->provider}'"),
        };
    }
}